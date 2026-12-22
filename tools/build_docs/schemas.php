<?php declare(strict_types=1);

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use danog\MadelineProto\TL\TL;

/**
 * Load schema file names.
 * @internal
 */
function loadSchemas(): array
{
    $stored = trim(@file_get_contents(getcwd().'/schemas/last'));
    // The newest layer of the previous run.
    $previous = max(json_decode(file_get_contents(getcwd().'/schemas/list.json'), true, flags: JSON_THROW_ON_ERROR));
    $page = 1;
    $had = [];
    // The layer of the newest schema: layer numbers aren't monotonic (tdesktop went from layer 230 to 231 and back).
    $current = null;
    $client = HttpClientBuilder::buildDefault();
    do {
        $request = new Request("https://api.github.com/repos/telegramdesktop/tdesktop/commits?path=Telegram/SourceFiles/mtproto/scheme/api.tl&per_page=100&page=$page");
        // Unauthenticated, the API allows 60 requests per hour per IP, shared by all of the jobs of a CI provider.
        if ($token = getenv('GITHUB_TOKEN')) {
            $request->setHeader('Authorization', "Bearer $token");
        }
        $res = $client->request($request)->getBody()->buffer();
        foreach (json_decode($res, true) as $idx => $commit) {
            $hash = $commit['sha'];
            if ($page === 1 && $idx === 0) {
                file_put_contents(getcwd().'/schemas/last', $hash);
            }
            $last = $hash === $stored && $current !== null
                ? ''
                : file_get_contents("https://raw.githubusercontent.com/telegramdesktop/tdesktop/$hash/Telegram/SourceFiles/mtproto/scheme/api.tl");
            if (preg_match("|// Layer (\d+)|i", $last, $matches)) {
                $current ??= (int) $matches[1];
            }
            if ($hash === $stored) {
                break 2;
            }
            if (!$matches) {
                continue;
            }
            $layer = (int) $matches[1];
            if (isset($had[$layer])) {
                continue;
            }
            $had[$layer] = true;
            file_put_contents(getcwd()."/schemas/TL_telegram_v{$layer}.tl", $last);
            echo "Stored layer $layer".PHP_EOL;
        }
        $page++;
    } while (true);

    if ($current === null) {
        throw new RuntimeException('Could not find the current layer of tdesktop');
    }
    // The documentation can have layers that tdesktop doesn't have yet, or skipped. Once tdesktop has a layer, its own schema is stored instead.
    $first = min($previous, $current) + 1;
    $newest = $current;
    foreach (loadCoreforkLayers($client) as $layer) {
        $file = getcwd()."/schemas/TL_telegram_v{$layer}.tl";
        if ($layer < $first || ($layer <= $current && file_exists($file))) {
            continue;
        }
        file_put_contents($file, loadCoreforkSchema($client, $layer));
        echo "Stored layer $layer from corefork.telegram.org".PHP_EOL;
        $newest = max($newest, $layer);
    }
    $current = $newest;

    // The schemas of the layers above the current one were abandoned, never served by Telegram.
    foreach (glob(getcwd().'/schemas/TL_telegram_v*') as $file) {
        if ($current !== null
            && preg_match("/telegram_v(\d+)/", $file, $matches)
            && (int) $matches[1] > $current
        ) {
            echo "Removing $file, above the current layer $current".PHP_EOL;
            unlink($file);
        }
    }

    $res = [];
    foreach (glob(getcwd().'/schemas/TL_telegram_*') as $file) {
        if (str_ends_with($file, '.tl')) {
            $tl = new TL(null);
            file_put_contents(str_replace('.tl', '.json', $file), json_encode($tl->toJson(file_get_contents($file)), JSON_PRETTY_PRINT));
        }
        preg_match("/telegram_v(\d+)/", $file, $matches);
        $res[$matches[1]] = $file;
    }
    ksort($res);
    file_put_contents(getcwd().'/schemas/list.json', json_encode(array_keys($res)));
    return $res;
}

/**
 * Send a request to corefork.telegram.org.
 *
 * @internal
 */
function requestCorefork(HttpClient $client, string $path): string
{
    $response = $client->request(new Request("https://corefork.telegram.org/$path"));
    if ($response->getStatus() !== 200) {
        throw new RuntimeException("Got HTTP {$response->getStatus()} for https://corefork.telegram.org/$path");
    }
    return $response->getBody()->buffer();
}

/**
 * Load the numbers of the layers of corefork.telegram.org, from the layer selector.
 *
 * @internal
 *
 * @return non-empty-list<int> In ascending order
 */
function loadCoreforkLayers(HttpClient $client): array
{
    if (!preg_match_all('/\?layer=(\d+)/', requestCorefork($client, 'constructor/message'), $matches)) {
        throw new RuntimeException('Could not find the layer list of corefork.telegram.org');
    }
    $layers = array_values(array_unique(array_map(intval(...), $matches[1])));
    sort($layers);
    return $layers;
}

/**
 * Load the schema of a layer from corefork.telegram.org, in TL format.
 *
 * @internal
 */
function loadCoreforkSchema(HttpClient $client, int $layer): string
{
    $schema = json_decode(requestCorefork($client, "schema/json?layer=$layer"), true, flags: JSON_THROW_ON_ERROR);

    $lines = [];
    foreach (['constructors' => 'predicate', 'methods' => 'method'] as $kind => $nameKey) {
        if ($kind === 'methods') {
            $lines []= '---functions---';
            $lines []= '';
        }
        foreach ($schema[$kind] as $entry) {
            if ($entry[$nameKey] === 'vector') {
                $lines []= 'vector#1cb5c415 {t:Type} # [ t ] = Vector t;';
                continue;
            }
            $line = $entry[$nameKey].'#'.dechex((int) $entry['id'] & 0xffffffff);
            if (in_array('!X', array_column($entry['params'], 'type'), true)) {
                $line .= ' {X:Type}';
            }
            foreach ($entry['params'] as ['name' => $name, 'type' => $type]) {
                $line .= " $name:$type";
            }
            $lines []= "$line = {$entry['type']};";
        }
        $lines []= '';
    }
    $lines []= "// LAYER $layer";
    return implode("\n", $lines)."\n";
}

/**
 * Return max available layer number.
 *
 * @param array $schemas Scheme array
 * @internal
 *
 * @return integer
 */
function maxLayer(array $schemas): int
{
    $schemas = array_keys($schemas);
    return end($schemas);
}
