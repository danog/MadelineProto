<?php

declare(strict_types=1);

/**
 * MTProto module.
 *
 * This file is part of MadelineProto.
 * MadelineProto is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.
 * MadelineProto is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * See the GNU Affero General Public License for more details.
 * You should have received a copy of the GNU General Public License along with MadelineProto.
 * If not, see <http://www.gnu.org/licenses/>.
 *
 * @author    Daniil Gentili <daniil@daniil.it>
 * @copyright 2016-2025 Daniil Gentili <daniil@daniil.it>
 * @license   https://opensource.org/licenses/AGPL-3.0 AGPLv3
 * @link https://docs.madelineproto.xyz MadelineProto documentation
 */

namespace danog\MadelineProto;

use Amp\ByteStream\ReadableBuffer;
use Amp\Cache\Cache;
use Amp\Cache\LocalCache;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Dns\DnsResolver;
use Amp\Future;
use Amp\Future\UnhandledFutureError;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request as ServerRequest;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response as ServerResponse;
use Amp\Http\Server\SocketHttpServer;
use Amp\SignalException;
use Amp\Sync\LocalKeyedMutex;
use Amp\Sync\LocalMutex;
use danog\AsyncOrm\Annotations\OrmMappedArray;
use danog\AsyncOrm\DbArray;
use danog\AsyncOrm\DbArrayBuilder;
use danog\AsyncOrm\KeyType;
use danog\AsyncOrm\Serializer;
use danog\AsyncOrm\Settings as OrmSettings;
use danog\AsyncOrm\Settings\DriverSettings;
use danog\AsyncOrm\Settings\MysqlSettings;
use danog\AsyncOrm\Settings\SqliteSettings;
use danog\AsyncOrm\ValueType;
use danog\BetterPrometheus\BetterCounter;
use danog\BetterPrometheus\BetterGauge;
use danog\BetterPrometheus\BetterHistogram;
use danog\BetterPrometheus\BetterSummary;
use danog\MadelineProto\Broadcast\Broadcast;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\Ipc\Server;
use danog\MadelineProto\Loop\Generic\PeriodicLoopInternal;
use danog\MadelineProto\Loop\Update\FeedLoop;
use danog\MadelineProto\Loop\Update\SeqLoop;
use danog\MadelineProto\Loop\Update\UpdateLoop;
use danog\MadelineProto\MTProto\LoginState;
use danog\MadelineProto\MTProto\SpecialMethodType;
use danog\MadelineProto\MTProtoTools\AuthKeyHandler;
use danog\MadelineProto\MTProtoTools\CallHandler;
use danog\MadelineProto\MTProtoTools\CombinedUpdatesState;
use danog\MadelineProto\MTProtoTools\Files;
use danog\MadelineProto\MTProtoTools\MinDatabase;
use danog\MadelineProto\MTProtoTools\PasswordCalculator;
use danog\MadelineProto\MTProtoTools\PeerDatabase;
use danog\MadelineProto\MTProtoTools\PeerHandler;
use danog\MadelineProto\MTProtoTools\ReferenceDatabase;
use danog\MadelineProto\MTProtoTools\ResponseInfo;
use danog\MadelineProto\MTProtoTools\ResumableCalls;
use danog\MadelineProto\MTProtoTools\UpdateHandler;
use danog\MadelineProto\Reactive\Publisher;
use danog\MadelineProto\Settings\Database\DriverDatabaseAbstract;
use danog\MadelineProto\Settings\TLSchema;
use danog\MadelineProto\TL\Conversion\BotAPI;
use danog\MadelineProto\TL\Conversion\BotAPIFiles;
use danog\MadelineProto\TL\Conversion\Rich\InputConverter;
use danog\MadelineProto\TL\Conversion\TD;
use danog\MadelineProto\TL\TL;
use danog\MadelineProto\TL\TLCallback;
use danog\MadelineProto\TL\TLInterface;
use danog\MadelineProto\TL\Types\LoginQrCode;
use danog\MadelineProto\VoIP\CallState;
use danog\MadelineProto\WebUI\Alert;
use danog\MadelineProto\WebUI\AlertLevel;
use danog\MadelineProto\WebUI\Page;
use danog\MadelineProto\WebUI\SafeHtml;
use danog\MadelineProto\WebUI\Step;
use danog\MadelineProto\WebUI\TemplateEngine;
use danog\MadelineProto\WebUI\WebUI;
use danog\MadelineProto\Wrappers\Ads;
use danog\MadelineProto\Wrappers\Button;
use danog\MadelineProto\Wrappers\DialogHandler;
use danog\MadelineProto\Wrappers\Events;
use danog\MadelineProto\Wrappers\Login;
use danog\MadelineProto\Wrappers\Loop;
use danog\MadelineProto\Wrappers\Start;
use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Prometheus\RendererInterface;
use Prometheus\RenderTextFormat;
use Prometheus\Summary;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Revolt\EventLoop\UncaughtThrowable;
use SplQueue;
use Throwable;
use Webmozart\Assert\Assert;

use function Amp\async;
use function Amp\ByteStream\pipe;
use function Amp\File\deleteFile;
use function Amp\File\getSize;
use function Amp\File\openFile;
use function Amp\Future\await;

use function time;

/**
 * Manages all of the mtproto stuff.
 *
 * @psalm-suppress PropertyNotSetInConstructor
 *
 * Dynamic properties are allowed only for unserialization: see __wakeup().
 *
 * @internal
 */
#[\AllowDynamicProperties]
final class MTProto implements TLCallback, LoggerGetter, SettingsGetter
{
    use AuthKeyHandler;
    use CallHandler;
    use PeerHandler;
    use UpdateHandler;
    use Files;
    use \danog\MadelineProto\SecretChats\AuthKeyHandler;
    use BotAPI;
    use BotAPIFiles;
    use TD;
    use \danog\MadelineProto\VoIP\AuthKeyHandler;
    use \danog\MadelineProto\GroupCall\Handler;
    use Ads;
    use Button;
    use DialogHandler;
    use Events;
    use Login;
    use Loop;
    use Start;
    use LegacyMigrator {
        LegacyMigrator::initDbProperties as private internalInitDbProperties;
        LegacyMigrator::saveDbProperties as private internalSaveDbProperties;
    }
    use Broadcast;
    use ResumableCalls;
    private const MAX_ENTITY_LENGTH = 100;
    private const MAX_ENTITY_SIZE = 8110;
    /** @internal */
    public const PFS_DURATION = 1*24*60*60;
    /**
     * Bad message error codes.
     *
     * @internal
     * @var array
     */
    public const BAD_MSG_ERROR_CODES = [
        16 => 'msg_id too low (most likely, client time is wrong; it would be worthwhile to synchronize it using msg_id notifications and re-send the original message with the correct msg_id or wrap it in a container with a new msg_id if the original message had waited too long on the client to be transmitted)',
        17 => 'msg_id too high (similar to the previous case, the client time has to be synchronized, and the message re-sent with the correct msg_id)',
        18 => 'incorrect two lower order msg_id bits (the server expects client message msg_id to be divisible by 4)',
        19 => 'container msg_id is the same as msg_id of a previously received message (this must never happen)',
        20 => 'message too old, and it cannot be verified whether the server has received a message with this msg_id or not',
        32 => 'msg_seqno too low (the server has already received a message with a lower msg_id but with either a higher or an equal and odd seqno)',
        33 => 'msg_seqno too high (similarly, there is a message with a higher msg_id but with either a lower or an equal and odd seqno)',
        34 => 'an even msg_seqno expected (irrelevant message), but odd received',
        35 => 'odd msg_seqno expected (relevant message), but even received',
        48 => 'incorrect server salt (in this case, the bad_server_salt response is received with the correct salt, and the message is to be re-sent with it)',
        64 => 'invalid container',
    ];
    /**
     * Localized message info flags.
     *
     * @internal
     * @var array
     */
    public const MSGS_INFO_FLAGS = [1 => 'nothing is known about the message (msg_id too low, the other party may have forgotten it)', 2 => 'message not received (msg_id falls within the range of stored identifiers; however, the other party has certainly not received a message like that)', 3 => 'message not received (msg_id too high; however, the other party has certainly not received it yet)', 4 => 'message received (note that this response is also at the same time a receipt acknowledgment)', 8 => ' and message already acknowledged', 16 => ' and message not requiring acknowledgment', 32 => ' and RPC query contained in message being processed or processing already complete', 64 => ' and content-related response to message already generated', 128 => ' and other party knows for a fact that message is already received'];
    /**
     * @internal
     */
    public const TD_PARAMS_CONVERSION = ['updateNewMessage' => ['_' => 'updateNewMessage', 'disable_notification' => ['message', 'silent'], 'message' => ['message']], 'message' => ['_' => 'message', 'id' => ['id'], 'sender_user_id' => ['from_id'], 'chat_id' => ['peer_id', 'choose_chat_id_from_botapi'], 'send_state' => ['choose_incoming_or_sent'], 'can_be_edited' => ['choose_can_edit'], 'can_be_deleted' => ['choose_can_delete'], 'is_post' => ['post'], 'date' => ['date'], 'edit_date' => ['edit_date'], 'forward_info' => ['fwd_info', 'choose_forward_info'], 'reply_to_message_id' => ['reply_to_msg_id'], 'ttl' => ['choose_ttl'], 'ttl_expires_in' => ['choose_ttl_expires_in'], 'via_bot_user_id' => ['via_bot_id'], 'views' => ['views'], 'content' => ['choose_message_content'], 'reply_markup' => ['reply_markup']], 'messages.sendMessage' => ['chat_id' => ['peer'], 'reply_to_message_id' => ['reply_to_msg_id'], 'disable_notification' => ['silent'], 'from_background' => ['background'], 'input_message_content' => ['choose_message_content'], 'reply_markup' => ['reply_markup']]];
    /**
     * @internal
     */
    public const TD_REVERSE = ['sendMessage' => 'messages.sendMessage'];
    /**
     * @internal
     */
    public const TD_IGNORE = ['updateMessageID'];
    /**
     * @internal
     */
    public const BOTAPI_PARAMS_CONVERSION = ['disable_web_page_preview' => 'no_webpage', 'disable_notification' => 'silent', 'reply_to_message_id' => 'reply_to_msg_id', 'chat_id' => 'peer', 'text' => 'message'];
    /**
     * Array of references to all instances of MTProto.
     *
     * This seems like a recipe for memory leaks, but this is actually required to allow saving the session on shutdown.
     * When using a network I/O-based database+the EvDriver of AMPHP, calling die(); causes premature garbage collection of the event loop.
     * This garbage collection happens always, even if a reference to the event handler is already present elsewhere (probably ev dark magic).
     *
     * Finally, this causes the process to hang on shutdown, since the database driver cannot receive a reply from the server, because the event loop is down.
     *
     * To avoid this, we store each MTProto instance in here (unreferencing on shutdown in unreference()), and call serialize() on all instances before calling die; in Magic.
     *
     * @var array<self>
     */
    public static array $references = [];
    /**
     * Instance of wrapper API.
     *
     */
    public APIWrapper $wrapper;
    /**
     * Settings object.
     *
     */
    public Settings $settings;
    /**
     * Config array.
     *
     */
    private array $config = ['expires' => -1];
    /**
     * Authorization info (User).
     *
     */
    public ?array $authorization = null;
    /**
     * Whether we're authorized.
     *
     * @var Publisher<LoginState>
     */
    public Publisher $loginState;
    /**
     * RSA keys.
     *
     * @var array<RSA>
     */
    private array $rsaKeys = [];
    /**
     * RSA keys.
     *
     * @var array<RSA>
     */
    private array $testRsaKeys = [];
    /**
     * CDN RSA keys.
     *
     * @var array<RSA>
     */
    private array $cdnRsaKeys = [];
    /**
     * The keys of the settings that rsaKeys and testRsaKeys were parsed from.
     *
     * @var ?array{list<string>, list<string>}
     */
    private ?array $rsaKeysSource = null;
    /**
     * Diffie-hellman config.
     *
     */
    /** @var array{version: int, p?: \phpseclib4\Math\BigInteger, g?: \phpseclib4\Math\BigInteger, ...} */
    private array $dh_config = ['version' => 0];
    /**
     * Cached parameters for fetching channel participants.
     *
     * @var DbArray<string, array>
     */
    #[OrmMappedArray(KeyType::STRING, ValueType::SCALAR)]
    public $channelParticipants;
    /**
     * When we last stored data in remote peer database (now doesn't exist anymore).
     *
     */
    public int $last_stored = 0;
    /**
     * Temporary array of data to be sent to remote peer database.
     *
     */
    public array $qres = [];
    /**
     * Sponsored message database.
     *
     * @var DbArray<int, array>
     */
    #[OrmMappedArray(KeyType::INT, ValueType::SCALAR)]
    public $sponsoredMessages;
    /**
     * Latest chat message ID map for update handling.
     *
     */
    private array $msg_ids = [];
    /**
     * Version value for upgrades.
     *
     */
    private string|int $v = 0;
    /**
     * Cached getdialogs params.
     *
     */
    private array $dialog_params = ['limit' => 0, 'offset_date' => 0, 'offset_id' => 0, 'offset_peer' => ['_' => 'inputPeerEmpty'], 'count' => 0];
    /**
     * Support user ID.
     *
     */
    private int $supportUser = 0;
    /**
     * File reference database.
     *
     */
    public ?ReferenceDatabase $referenceDatabase = null;
    /**
     * Min database.
     *
     */
    public MinDatabase $minDatabase;
    /**
     * Peer database.
     *
     */
    public PeerDatabase $peerDatabase;
    /**
     * Config loop.
     */
    public ?PeriodicLoopInternal $configLoop = null;
    /**
     * Autoserialization loop.
     */
    private ?PeriodicLoopInternal $serializeLoop = null;
    /**
     * SEQ update loop.
     */
    private ?SeqLoop $seqUpdater = null;
    /**
     * IPC server.
     */
    private ?Server $ipcServer = null;
    private ?LoginQrCode $loginQrCode = null;
    /**
     * Feeder loops.
     *
     * @var array<FeedLoop>
     */
    public array $feeders = [];
    /**
     * Updater loops.
     *
     * @var array<UpdateLoop>
     */
    public array $updaters = [];
    /**
     * DataCenter instance.
     *
     */
    public DataCenter $datacenter;
    /**
     * Logger instance.
     *
     */
    public Logger $logger;
    /**
     * TL serializer.
     */
    private TL $TL;

    private Cache $reportCache;

    /**
     * Snitch.
     */
    private Snitch $snitch;

    /**
     * DC list.
     */
    public array $dcList = [
        'test' => [
            // Test datacenters
            'ipv4' => [
                // ipv4 addresses
                10002 => [
                    // The rest will be fetched using help.getConfig
                    'ip_address' => '149.154.167.40',
                    'port' => 443,
                    'media_only' => false,
                    'tcpo_only' => false,
                ],
            ],
            'ipv6' => [
                // ipv6 addresses
                10002 => [
                    // The rest will be fetched using help.getConfig
                    'ip_address' => '2001:067c:04e8:f002:0000:0000:0000:000e',
                    'port' => 443,
                    'media_only' => false,
                    'tcpo_only' => false,
                ],
            ],
        ],
        'main' => [
            // Main datacenters
            'ipv4' => [
                // ipv4 addresses
                2 => [
                    // The rest will be fetched using help.getConfig
                    'ip_address' => '149.154.167.51',
                    'port' => 443,
                    'media_only' => false,
                    'tcpo_only' => false,
                ],
            ],
            'ipv6' => [
                // ipv6 addresses
                2 => [
                    // The rest will be fetched using help.getConfig
                    'ip_address' => '2001:067c:04e8:f002:0000:0000:0000:000a',
                    'port' => 443,
                    'media_only' => false,
                    'tcpo_only' => false,
                ],
            ],
        ],
    ];

    /**
     * Where the session row is, if the session is saved to a database: the one the session file points to.
     *
     * Not an OrmMappedArray: initDb() would move it like the data arrays when the database settings or the table
     * prefix change, and moving a row to another database reads it, which would unserialize a second copy of this
     * instance (with its connections and calls, running without being woken up). Only serializeSession() writes
     * the session row, and sessionSaved() deletes the one the session file pointed to before.
     */
    private ?DbArrayBuilder $sessionLocation = null;

    /**
     * Cached session row array and the location it was built for (not serialized).
     *
     * @var ?DbArray<string, mixed>
     */
    private ?DbArray $sessionRow = null;
    private ?DbArrayBuilder $sessionRowLocation = null;

    /**
     * Returns an instance of a client by session name.
     *
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public static function giveInstanceBySession(string $session): MTProto
    {
        if (isset(self::$references[$session])) {
            return self::$references[$session];
        }
        // Created by a session that was moved (before the names it had were saved, see self::$sessionNames):
        // it's the only one, if only one is running.
        $instances = [];
        foreach (self::$references as $instance) {
            $instances[spl_object_id($instance)] = $instance;
        }
        if (\count($instances) === 1) {
            return reset($instances);
        }
        throw new Exception("The session $session is not running!");
    }

    /**
     * The names of the session, i.e. the paths it was loaded from: objects created by this instance (and
     * saved in the session) refer to it by the name it had when they were created, see {@see self::giveInstanceBySession()}.
     *
     * @var list<string>
     */
    private array $sessionNames = [];

    /**
     * Make this instance available by its session name, and by the names the session had before it was moved.
     */
    private function reference(): void
    {
        $name = $this->getSessionName();
        self::$references[$name] = $this;
        if (!\in_array($name, $this->sessionNames, true)) {
            $this->sessionNames[] = $name;
        }
        foreach ($this->sessionNames as $previous) {
            // Unless another session was loaded from there.
            self::$references[$previous] ??= $this;
        }
    }

    /** @internal */
    public function deleteSession(): void
    {
        $this->getDbAutoProperties();
        $location = $this->getSessionLocation();
        $previous = $this->sessionLocation;
        $cached = $this->sessionRowLocation == $location ? $this->sessionRow : null;
        $this->sessionLocation = $this->sessionRow = $this->sessionRowLocation = null;

        $db = [];
        if ($previous !== null && ($location === null || !self::isSameSessionTarget($previous, $location))) {
            $db []= async(function () use ($previous): void {
                try {
                    self::clearSessionRow($previous);
                } catch (Throwable $e) {
                    $this->logger->logger("Could not delete the session from where it was saved before: $e", Logger::ERROR);
                }
            });
        }
        if ($location === null) {
            if ($db) {
                await($db);
            }
            return;
        }

        $db []= async(static fn () => self::clearSessionRow($location, $cached));
        if ($this->referenceDatabase) {
            $db []= async($this->referenceDatabase->clear(...));
        }
        $db []= async($this->minDatabase->clear(...));
        $db []= async($this->peerDatabase->clearAll(...));
        foreach ($this->properties as $property) {
            $db []= async($property->clear(...));
        }
        if (isset($this->event_handler_instance)) {
            $db []= async($this->event_handler_instance->internalClearDbProperties(...));
        }
        await($db);
    }

    /**
     * Serialize session, returning object to serialize to db.
     *
     * @internal
     */
    public function serializeSession(object $data): object
    {
        // Force migration
        $this->getDbAutoProperties();
        $location = $this->getSessionLocation();
        if ($location === null) {
            $this->sessionRow = $this->sessionRowLocation = null;
            return $data;
        }
        $row = $this->getSessionRow($location);
        $row['data'] = $data;

        $db = [];
        $db []= async($this->referenceDatabase->saveDbProperties(...));
        $db []= async($this->minDatabase->saveDbProperties(...));
        $db []= async($this->peerDatabase->saveDbProperties(...));
        $db []= async($this->internalSaveDbProperties(...));
        if (isset($this->event_handler_instance)) {
            $db []= async($this->event_handler_instance->internalSaveDbProperties(...));
        }
        await($db);
        return $location;
    }

    /**
     * Called once the session file points to where serializeSession() saved the session: deletes the session row
     * it pointed to before, if the session was saved elsewhere (another database, another table prefix at login,
     * or only to the session file).
     *
     * Not before: until then, it's the only session row the session file can be loaded from.
     *
     * @internal
     */
    public function sessionSaved(?DbArrayBuilder $location): void
    {
        $previous = $this->sessionLocation;
        $this->sessionLocation = $location;
        if ($location === null) {
            $this->sessionRow = $this->sessionRowLocation = null;
        }
        if ($previous === null || $previous == $location) {
            return;
        }
        if ($location !== null && self::isSameSessionTarget($previous, $location)) {
            return;
        }
        try {
            $prevSettings = $previous->settings;
            $currSettings = $location?->settings;
            if ($location !== null
                && $prevSettings instanceof DriverSettings
                && $currSettings instanceof DriverSettings
                && $prevSettings::class === $currSettings::class
                && !$prevSettings instanceof SqliteSettings
                && $previous->table === $location->table
            ) {
                // Other settings may name the same server/database (e.g. TCP and a unix socket, or another
                // hostname): probe with the current serializer (uncached) so a simultaneous serializer change
                // can't misread the marker. Server backends commit writes immediately.
                $previousRow = self::buildUncachedRow($previous, $currSettings->serializer);
                $currentRow = $this->getSessionRow($location);
                $currentRow['moved'] = $marker = bin2hex(random_bytes(16));
                try {
                    $same = $previousRow->get('moved') === $marker;
                } finally {
                    unset($currentRow['moved']);
                }
                if ($same) {
                    return;
                }
                $previousRow->clear();
                return;
            }
            self::clearSessionRow($previous);
        } catch (Throwable $e) {
            // The session is saved: only a stale copy is left behind (e.g. the previous database is gone).
            $this->logger->logger("Could not delete the session from where it was saved before: $e", Logger::ERROR);
        }
    }

    /**
     * Build or reuse the DbArray for the given session location.
     *
     * @return DbArray<string, mixed>
     */
    private function getSessionRow(DbArrayBuilder $location): DbArray
    {
        if ($this->sessionRow === null || $this->sessionRowLocation != $location) {
            /** @var DbArray<string, mixed> */
            $this->sessionRow = $location->build();
            $this->sessionRowLocation = $location;
        }
        return $this->sessionRow;
    }

    /**
     * Whether two session locations certainly refer to the same table in the same database.
     */
    private static function isSameSessionTarget(DbArrayBuilder $a, DbArrayBuilder $b): bool
    {
        $aSettings = $a->settings;
        $bSettings = $b->settings;
        if (!$aSettings instanceof DriverSettings
            || !$bSettings instanceof DriverSettings
            || $aSettings::class !== $bSettings::class
            || $a->table !== $b->table
        ) {
            return false;
        }
        if ($aSettings->getDbIdentifier() === $bSettings->getDbIdentifier()) {
            return true;
        }
        if ($aSettings instanceof SqliteSettings) {
            \assert($bSettings instanceof SqliteSettings);
            try {
                clearstatcache(true, $aSettings->path);
                clearstatcache(true, $bSettings->path);
                $aStat = stat($aSettings->path);
                $bStat = stat($bSettings->path);
            } catch (Throwable) {
                return false;
            }
            if ($aStat === false || $bStat === false) {
                return false;
            }
            if ($aStat['ino'] !== 0 || $bStat['ino'] !== 0) {
                return $aStat['dev'] === $bStat['dev'] && $aStat['ino'] === $bStat['ino'];
            }
            $aReal = realpath($aSettings->path);
            $bReal = realpath($bSettings->path);
            return $aReal !== false && $aReal === $bReal;
        }
        return false;
    }

    /**
     * Build a DbArray for a session location without caching or MySQL table optimization.
     *
     * @return DbArray<string, mixed>
     */
    private static function buildUncachedRow(DbArrayBuilder $location, ?Serializer $serializer = null): DbArray
    {
        $settings = $location->settings;
        if ($settings instanceof DriverSettings) {
            /** @psalm-suppress UnsafeInstantiation The constructor of each driver takes its (public) properties */
            $settings = new $settings(...array_merge(
                (array) $settings,
                ['cacheTtl' => 0],
                $serializer !== null ? ['serializer' => $serializer] : [],
                $settings instanceof MysqlSettings ? ['optimizeIfWastedMb' => null] : [],
            ));
            $location = new DbArrayBuilder($location->table, $settings, $location->keyType, $location->valueType);
        }
        /** @var DbArray<string, mixed> */
        return $location->build();
    }

    /**
     * Clear the session row at a location without creating a missing SQLite file.
     *
     * @param ?DbArray<string, mixed> $cached
     */
    private static function clearSessionRow(DbArrayBuilder $location, ?DbArray $cached = null): void
    {
        if ($location->settings instanceof SqliteSettings && !is_file($location->settings->path)) {
            return;
        }
        ($cached ?? self::buildUncachedRow($location))->clear();
    }

    /**
     * Set where the session row was loaded from.
     *
     * @internal
     */
    public function setSessionLocation(?DbArrayBuilder $location): void
    {
        $this->sessionLocation = $location;
    }

    /**
     * Where serializeSession() saves the session row, if the session is saved to a database.
     */
    private function getSessionLocation(): ?DbArrayBuilder
    {
        $settings = $this->getDbSettings();
        if (!$settings instanceof DriverSettings) {
            return null;
        }
        return self::sessionRow($this->getDbPrefix().'_MTProto_session', $settings);
    }

    /**
     * The session row in a table: uncached, as it's only read once, when the session is loaded.
     *
     * @internal
     */
    public static function sessionRow(string $table, OrmSettings $settings): DbArrayBuilder
    {
        if ($settings instanceof DriverSettings) {
            /** @psalm-suppress UnsafeInstantiation The constructor of each driver takes its (public) properties */
            $settings = new $settings(...array_merge(
                (array) $settings,
                ['cacheTtl' => 0],
                // Rewritten at every save.
                $settings instanceof MysqlSettings ? ['optimizeIfWastedMb' => 1] : [],
            ));
        }
        return new DbArrayBuilder($table, $settings, KeyType::STRING, ValueType::SCALAR);
    }

    /**
     * @internal
     *
     * @psalm-mutation-free
     */
    public function findRsaKey(array $fps, bool $test, bool $cdn): ?RSA
    {
        if ($cdn) {
            $list = $this->cdnRsaKeys;
        } elseif ($test) {
            $list = $this->testRsaKeys;
        } else {
            $list = $this->rsaKeys;
        }

        foreach ($list as $curkey) {
            if (\in_array($curkey->fp, $fps, true)) {
                return $curkey;
            }
        }

        return null;
    }
    /**
     * Parse the RSA keys of the settings, unless the ones of the session were parsed from them.
     *
     * Also on each wakeup: a session saved before rsa_keys was renamed to rsaKeys (8.6.2) woke up with none, and
     * they were only parsed again on a version or settings change.
     */
    private function loadRsaKeys(): void
    {
        $source = [
            $this->settings->getConnection()->getRSAKeys(),
            $this->settings->getConnection()->getTestRSAKeys(),
        ];
        if ($this->rsaKeysSource === $source
            && \count($this->rsaKeys) === \count($source[0])
            && \count($this->testRsaKeys) === \count($source[1])
        ) {
            return;
        }
        $this->rsaKeysSource = $source;
        $this->rsaKeys = [];
        foreach ($this->settings->getConnection()->getRSAKeys() as $key) {
            $key = RSA::load($this->TL, $key);
            $this->rsaKeys[$key->fp] = $key;
        }
        $this->testRsaKeys = [];
        foreach ($this->settings->getConnection()->getTestRSAKeys() as $key) {
            $key = RSA::load($this->TL, $key);
            $this->testRsaKeys[$key->fp] = $key;
        }
    }
    /**
     * Serialize all instances.
     *
     * CALLED ONLY ON SHUTDOWN.
     *
     * @internal
     */
    public static function serializeAll(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (self::$references) {
            Logger::log('Prompting final serialization (SHUTDOWN)...');
            foreach (self::$references as $instance) {
                $instance->wrapper->serialize();
            }
            Logger::log('Done final serialization (SHUTDOWN)!');
        }
    }

    private ?Future $initPromise = null;
    private ?Future $authFuture = null;

    /**
     * Constructor function.
     *
     * @param Settings|SettingsEmpty $settings Settings
     * @param null|APIWrapper        $wrapper  API wrapper
     */
    public function __construct(Settings|SettingsEmpty $settings, ?APIWrapper $wrapper = null)
    {
        if ($wrapper) {
            $this->wrapper = $wrapper;
            $this->reference();
        }
        $q = new SplQueue;
        $q->setIteratorMode(SplQueue::IT_MODE_DELETE);
        $this->updateQueue ??= $q;
        $this->loginState = new Publisher(new LoginState(API::NOT_LOGGED_IN, null));

        $initDeferred = new DeferredFuture;
        $this->initPromise = $initDeferred->getFuture();
        try {
            $this->initialize($settings);
        } catch (Throwable $e) {
            try {
                $this->report((string) $e);
            } catch (Throwable) {
            }
            throw $e;
        } finally {
            $initDeferred->complete();
        }
    }

    /**
     * Renders prometheus stats using the specified renderer.
     *
     * By default uses the text renderer.
     */
    public function renderPromStats(?RendererInterface $renderer = null): string
    {
        return ($renderer ?? new RenderTextFormat)->render(
            GarbageCollector::$prometheus->storageAdapter->collect()
        );
    }

    /**
     * The labels of a metric of this session.
     *
     * The registry returns the collector registered first for a name, whose labels win over the ones added: they're
     * added to a collector registered without any, or every connection and session counted into the labels of the
     * first one (all DCs reported as DC 2, connection 0).
     *
     * @param array<string, string> $labels
     * @return array<string, string>
     */
    private function getPromLabels(array $labels): array
    {
        return $labels + ['session' => $this->getSessionName(), 'session_id' => (string) ($this->getSelf()['id'] ?? '')];
    }

    /**
     * Creates and returns a prometheus gauge.
     *
     * Returns null if prometheus stats are disabled.
     *
     * @param array<string, string> $labels
     *
     * @psalm-external-mutation-free
     */
    public function getPromGauge(string $namespace, string $name, string $help, array $labels = []): ?BetterGauge
    {
        if (!$this->getSettings()->getMetrics()->getEnablePrometheusCollection()) {
            return null;
        }
        return GarbageCollector::$prometheus->getOrRegisterGauge(
            $namespace,
            $name,
            $help,
            [],
        )->addLabels($this->getPromLabels($labels));
    }

    /**
     * Creates and returns a prometheus counter.
     *
     * Returns null if prometheus stats are disabled.
     *
     * @param array<string, string> $labels
     *
     * @psalm-external-mutation-free
     */
    public function getPromCounter(string $namespace, string $name, string $help, array $labels = []): ?BetterCounter
    {
        if (!$this->getSettings()->getMetrics()->getEnablePrometheusCollection()) {
            return null;
        }
        return GarbageCollector::$prometheus->getOrRegisterCounter(
            $namespace,
            $name,
            $help,
            [],
        )->addLabels($this->getPromLabels($labels));
    }

    /**
     * Creates and returns a prometheus summary.
     *
     * Returns null if prometheus stats are disabled.
     *
     * @param array<string, string> $labels
     * @param ?non-empty-list<float> $quantiles
     *
     * @psalm-external-mutation-free
     */
    public function getPromSummary(string $namespace, string $name, string $help, array $labels = [], int $maxAgeSeconds = 600, ?array $quantiles = null): ?BetterSummary
    {
        if (!$this->getSettings()->getMetrics()->getEnablePrometheusCollection()) {
            return null;
        }
        return GarbageCollector::$prometheus->getOrRegisterSummary(
            $namespace,
            $name,
            $help,
            [],
            $maxAgeSeconds,
            $quantiles
        )->addLabels($this->getPromLabels($labels));
    }

    /**
     * Creates and returns a prometheus histogram.
     *
     * Returns null if prometheus stats are disabled.
     *
     * @param array<string, string> $labels
     * @param ?non-empty-list<float> $buckets
     *
     * @psalm-external-mutation-free
     */
    public function getPromHistogram(string $namespace, string $name, string $help, array $labels = [], ?array $buckets = null): ?BetterHistogram
    {
        if (!$this->getSettings()->getMetrics()->getEnablePrometheusCollection()) {
            return null;
        }
        return GarbageCollector::$prometheus->getOrRegisterHistogram(
            $namespace,
            $name,
            $help,
            [],
            $buckets
        )->addLabels($this->getPromLabels($labels));
    }

    /**
     * Initialization function.
     *
     * @internal
     */
    private function initialize(Settings|SettingsEmpty $settings): void
    {
        // Initialize needed stuffs
        Magic::start(light: false);
        MTProtoTools\Crypt\NativeExecutor::initialize();
        // Parse and store settings
        $this->updateSettingsInternal($settings, false);
        // Actually instantiate needed classes like a boss
        $this->cleanupProperties();
        $this->datacenter->applySettings();
        $this->loadRsaKeys();
        // (re)-initialize TL
        $callbacks = [$this, $this->peerDatabase];
        if ($this->settings->getDb()->getEnableFileReferenceDb()) {
            $callbacks []= $this->referenceDatabase;
        }
        if (!($this->authorization['user']['bot'] ?? false) && $this->settings->getDb()->getEnableMinDb()) {
            $callbacks[] = $this->minDatabase;
        }
        $this->TL->init($this->settings->getSchema(), $callbacks);
        $this->startLoops();
        $this->datacenter->currentDatacenter = $this->settings->getConnection()->getTestMode() ? 10002 : 2;
        $this->getConfig();
        $this->v = API::RELEASE;

        $this->settings->applyChanges();
    }
    /**
     * Get API wrapper.
     *
     * @internal
     */
    public function getWrapper(): APIWrapper
    {
        return $this->wrapper;
    }
    /**
     * Returns the session name.
     *
     * @psalm-mutation-free
     */
    public function getSessionName(): string
    {
        return $this->wrapper->getSession()->getSessionDirectoryPath();
    }

    private ?string $tmpDbPrefix = null;

    /**
     * Called by IPC clients loaded with madeline.php when they connect, see GarbageCollector::syncIpcClientPhar.
     *
     * @internal
     */
    public function syncIpcClientPhar(string $release, string $phar, string $versionFile, string $loader): void
    {
        // Queued: a worker shuts down to update by throwing out of the event loop
        EventLoop::queue(function () use ($release, $phar, $versionFile, $loader): void {
            try {
                GarbageCollector::syncIpcClientPhar(
                    $release,
                    $phar,
                    $versionFile,
                    $loader,
                    \defined('MADELINE_PHAR') ? \MADELINE_PHAR : null,
                    \defined('MADELINE_PHAR_VERSION') ? \MADELINE_PHAR_VERSION : null,
                    \defined('MADELINE_PHP') ? \MADELINE_PHP : null,
                );
            } catch (SignalException $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->logger->logger("Could not sync the phar of an IPC client: $e", Logger::ERROR);
            }
        });
    }

    /**
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public function getDbPrefix(): string
    {
        $prefix = null;
        if ($this->settings->getDb() instanceof DriverDatabaseAbstract) {
            $prefix = $this->settings->getDb()->getEphemeralFilesystemPrefix();
        }
        $prefix ??= $this->getSelf()['id'] ?? null;
        if ($prefix === null) {
            $this->tmpDbPrefix ??= 'tmp_'.hash('xxh3', $this->getSessionName());
            $prefix = $this->tmpDbPrefix;
        }
        return (string) $prefix;
    }
    /** @internal */
    public function getDbSettings(): OrmSettings
    {
        return $this->settings->getDb()->getOrmSettings();
    }

    /**
     * Sleep function.
     *
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public function __sleep(): array
    {
        return [
            // Databases
            'referenceDatabase',
            'minDatabase',
            'peerDatabase',
            'channelParticipants',
            'sponsoredMessages',

            'tmpDbPrefix',
            'sessionNames',

            // Misc caching
            'searchingRightPts',
            'bottomPts',
            'topPts',
            'botDialogsUpdatesState',
            'cachedAllBotUsers',
            'dialog_params',
            'last_stored',
            'qres',
            'supportUser',
            'broadcasts',
            'broadcastId',
            'loginQrCode',
            'fetchedFullDialogs',

            // Event handler
            'event_handler',
            'event_handler_instance',
            'pluginInstances',
            'updateQueue',
            'getUpdatesQueue',
            'getUpdatesQueueKey',
            'webhookUrl',

            'updateHandlerType',

            // Settings
            'settings',
            'config',
            'dcList',

            // Authorization keys
            'datacenter',

            // Authorization state
            'authorization',
            'loginState',

            // Authorization cache
            'rsaKeys',
            'testRsaKeys',
            'rsaKeysSource',
            'cdnRsaKeys',
            'dh_config',

            // Update state
            'got_state',
            'updateState',
            'msg_ids',

            // Version
            'v',

            // TL
            'TL',

            // Secret chats
            'secretChats',
            'temp_requested_secret_chats',

            // Report URI
            'reportDest',

            // Interrupted uploads, and the calls that made them
            'resumableUploads',
            'inlineFileIdKey',
            'resumableCalls',

            'calls',
            'callsByPeer',
            'groupCalls',
            'seenGroupCalls',
            'rtmpStreams',
            'conferenceCalls',
            'snitch',

            'seqUpdater',
            'updaters',
            'feeders',
        ];
    }

    /**
     * Drop the properties removed since the session was saved (e.g. rsa_keys and test_rsa_keys, renamed to
     * rsaKeys and testRsaKeys, which loadRsaKeys() parses again on wakeup).
     *
     * Not with __unserialize(): PHP calls it once the whole session is unserialized, after the __wakeup() of the
     * objects in it, which read the MTProto instance (DataCenter its settings, the databases its database settings,
     * the secret chat loops its logger...): its properties must be assigned as they are unserialized, by the default
     * unserialization, which recreates the removed ones as dynamic properties (allowed, see the class: else a
     * deprecation). __sleep() lists the declared ones, so they're never saved again.
     *
     * The removed properties whose state is migrated are read first, here: once dropped, they're gone.
     *
     * @internal
     */
    public function __wakeup(): void
    {
        // Sessions saved before the reactive login state (8.4.7): the defaults are those of the removed properties.
        if (!isset($this->loginState)) {
            /** @psalm-suppress UndefinedThisPropertyFetch */
            $this->loginState = new Publisher(new LoginState(
                $this->authorized ?? API::NOT_LOGGED_IN,
                $this->authorized_dc ?? null,
            ));
        }
        foreach (get_object_vars($this) as $name => $_) {
            // A private property of a class that is no longer an ancestor keeps its mangled name ("\0Class\0name"),
            // which can't be unset: unreachable by any code, it's dropped by the next save
            if (!property_exists(self::class, (string) $name) && !str_starts_with((string) $name, "\0")) {
                unset($this->{$name});
            }
        }
    }

    /**
     * Logger.
     *
     * @param mixed  $param Parameter
     * @param int    $level Logging level
     * @param string $file  File where the message originated
     *
     * @psalm-external-mutation-free
     */
    public function logger(mixed $param, int $level = Logger::NOTICE, string $file = ''): void
    {
        if (empty($file)) {
            $file = basename(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'], '.php');
        }
        ($this->logger ?? Logger::$default)?->logger($param, $level, $file);
    }
    /**
     * Get TL namespaces.
     *
     * @psalm-mutation-free
     */
    public function getMethodNamespaces(): array
    {
        return $this->TL->getMethodNamespaces();
    }
    /**
     * Get namespaced methods (method => namespace).
     *
     * @psalm-mutation-free
     */
    public function getMethodsNamespaced(): array
    {
        return $this->TL->getMethodsNamespaced();
    }
    /**
     * Get TL serializer.
     *
     * @internal
     */
    public function getTL(): TLInterface
    {
        return $this->TL;
    }
    /**
     * Get logger.
     */
    #[\Override]
    public function getLogger(): Logger
    {
        return $this->logger;
    }
    /**
     * Get PSR logger.
     *
     * @psalm-mutation-free
     */
    public function getPsrLogger(): LoggerInterface
    {
        return $this->logger->getPsrLogger();
    }
    /**
     * Get async HTTP client.
     *
     * @psalm-mutation-free
     */
    public function getHTTPClient(): HttpClient
    {
        return $this->datacenter->getHTTPClient();
    }

    /**
     * Get async DNS client.
     *
     * @psalm-mutation-free
     */
    public function getDNSClient(): DnsResolver
    {
        return $this->datacenter->getDNSClient();
    }
    /**
     * Get contents of remote file asynchronously.
     *
     * @param string $url URL
     */
    public function fileGetContents(string $url, ?Cancellation $cancellation = null): string
    {
        return $this->getHTTPClient()->request(new Request($url), $cancellation)->getBody()->buffer($cancellation);
    }
    /**
     * Get main DC ID.
     *
     * @internal
     *
     * @psalm-mutation-free
     */
    public function getDataCenterId(): int|string
    {
        return $this->datacenter->currentDatacenter;
    }
    /**
     * Prompt serialization of instance.
     *
     * @internal
     */
    public function serialize(): void
    {
        if (isset($this->wrapper) && $this->isInited()) {
            $this->wrapper->serialize();
        }
    }
    /**
     * Start all internal loops.
     */
    private function startLoops(): void
    {
        $this->serializeLoop ??= new PeriodicLoopInternal($this, $this->serialize(...), 'serialize', $this->settings->getSerialization()->getInterval());
        $this->configLoop ??= new PeriodicLoopInternal($this, $this->getConfig(...), 'config', 3600);

        $this->serializeLoop->start();
        $this->configLoop->start();
        try {
            $this->ipcServer->start();
        } catch (Throwable $e) {
            if (Magic::$isIpcWorker) {
                throw $e;
            }
            $this->logger->logger("Error while starting IPC server: $e", Logger::FATAL_ERROR);
        }
    }
    /**
     * Stop all internal loops.
     */
    private function stopLoops(): void
    {
        if ($this->serializeLoop) {
            $this->serializeLoop->stop();
            $this->serializeLoop = null;
        }
        if ($this->configLoop) {
            $this->configLoop->stop();
            $this->configLoop = null;
        }
        if ($this->ipcServer) {
            $this->ipcServer->stop();
            $this->ipcServer = null;
        }
    }

    private ?SocketHttpServer $promServer = null;
    /**
     * Clean up properties from previous versions of MadelineProto.
     *
     * @internal
     */
    private function cleanupProperties(): void
    {
        if ($this->getSettings()->getMetrics()->getEnableMemprofCollection()) {
            if (!\extension_loaded('memprof')) {
                throw Exception::extension('memprof');
            }
            if (!memprof_enabled()) {
                throw new Exception("Memory profiling is not enabled, set the MEMPROF_PROFILE=1 environment variable or GET parameter to enable it.");
            }
        }
        $info = $this->getPromGauge("MadelineProto", "version", "Info about the MadelineProto instance");
        $info?->set(1, [
            'php_version' => PHP_VERSION,
            'madeline_version' => API::RELEASE,
        ]);
        $endpoint = $this->getSettings()->getMetrics()->getMetricsBindTo();
        $enablePrometheus = $this->getSettings()->getMetrics()->getEnablePrometheusCollection();
        $enableMemprof = $this->getSettings()->getMetrics()->getEnableMemprofCollection();
        $this->promServer?->stop();
        if ($endpoint === null || (!$enablePrometheus && !$enableMemprof)) {
            $this->promServer = null;
        } else {
            /** @psalm-suppress ImpureMethodCall */
            $this->promServer = SocketHttpServer::createForDirectAccess(
                $this->getPsrLogger()
            );
            $this->promServer->expose($endpoint);
            $this->promServer->start(new class($this) implements RequestHandler {
                /**
                 * @psalm-mutation-free
                 */
                public function __construct(
                    private readonly MTProto $API
                ) {
                }
                #[\Override]
                public function handleRequest(ServerRequest $request): ServerResponse
                {
                    if ($request->getUri()->getPath() === '/metrics') {
                        return new ServerResponse(
                            status: HttpStatus::OK,
                            headers: ['Content-Type' => 'text/plain'],
                            body: $this->API->renderPromStats(),
                        );
                    }
                    if ($request->getUri()->getPath() === '/debug/pprof'
                        && $this->API->getSettings()->getMetrics()->getEnableMemprofCollection()
                    ) {
                        return new ServerResponse(
                            status: HttpStatus::OK,
                            headers: ['Content-Type' => 'text/plain'],
                            body: $this->API->getMemoryProfile(),
                        );
                    }
                    $result = ResponseInfo::error(HttpStatus::NOT_FOUND);
                    return new ServerResponse(
                        $result->getCode(),
                        $result->getHeaders(),
                        $result->getCodeExplanation()
                    );
                }
            }, new DefaultErrorHandler);
        }
        $this->updateCtr = $this->getPromCounter("MadelineProto", "update_count", "Number of received updates since the session was created");
        // Start IPC server
        if (!$this->ipcServer) {
            $this->ipcServer = new Server($this);
            $this->ipcServer->setIpcPath($this->wrapper->getSession());
        }
        $this->ipcServer->start();
        if (!isset($this->updateQueue)) {
            $q = new SplQueue;
            $q->setIteratorMode(SplQueue::IT_MODE_DELETE);
            $this->updateQueue = $q;
        }
        if (isset($this->datacenter)) {
            $legacy = $this->datacenter->getLegacy();
            if ($legacy) {
                $currentDatacenter = $this->datacenter->currentDatacenter;
                $this->datacenter = new DataCenter($this);
                $this->datacenter->currentDatacenter = $currentDatacenter;
                foreach ($legacy as $dc => $socket) {
                    if ($dc > 0) {
                        $this->datacenter->getDataCenterConnection($dc, $socket);
                    }
                }
            }
        } else {
            $this->datacenter = new DataCenter($this);
        }

        if (isset($this->channels_state)) {
            $this->updateState = new CombinedUpdatesState;
            foreach ($this->channels_state->get() as $channelId => $state) {
                if ($channelId !== 0) {
                    $channelId = \danog\DialogId\DialogId::fromSupergroupOrChannelId($channelId);
                }
                $this->updateState->get($channelId)->update(
                    $channelId ? [
                        'pts' => $state->pts(),
                        'qts' => $state->qts(),
                        'seq' => $state->seq(),
                        'date' => $state->date(),
                    ] : [
                        'pts' => $state->pts(),
                    ]
                );
            }
            unset($this->channels_state, $this->feeders, $this->updaters);

        }

        $this->acceptChatMutex ??= new LocalKeyedMutex;
        $this->confirmChatMutex ??= new LocalKeyedMutex;
        $this->updateState ??= new CombinedUpdatesState;
        $this->snitch ??= new Snitch;

        $this->referenceDatabase ??= new ReferenceDatabase($this);
        $this->minDatabase ??= new MinDatabase($this);
        $this->peerDatabase ??= new PeerDatabase($this);

        $this->initDb();

        if (!isset($this->TL)) {
            $this->TL = new TL($this);
            $callbacks = [$this, $this->referenceDatabase, $this->peerDatabase];
            if (!($this->authorization['user']['bot'] ?? false)) {
                $callbacks[] = $this->minDatabase;
            }
            $this->TL->init($this->settings->getSchema(), $callbacks);
        }

        $this->updateState->get(FeedLoop::GENERIC);
        foreach ($this->updateState->get() as $state) {
            $channelId = $state->channelId;
            $feeder = $this->feeders[$channelId] ??= new FeedLoop($this, $channelId);
            $updater = $this->updaters[$channelId] ??= new UpdateLoop($this, $channelId);

            $this->loginState->subscribe($feeder);
            $this->loginState->subscribe($updater);
        }
        $this->seqUpdater ??= new SeqLoop($this);
        $this->loginState->subscribe($this->seqUpdater);

        foreach ($this->secretChats as $chat) {
            $chat->wakeupFeedLoop();
        }
    }

    /** @internal */
    public function initDb(): void
    {
        $db = [];
        $db []= async($this->referenceDatabase->init(...));
        $db []= async($this->minDatabase->init(...));
        $db []= async($this->peerDatabase->init(...));
        $db []= async($this->internalInitDbProperties(...), $this->getDbSettings(), $this->getDbPrefix().'_MTProto_');
        foreach ($this->secretChats as $chat) {
            $db []= async($chat->init(...));
        }
        await($db);
    }
    /**
     * Upgrade MadelineProto instance.
     */
    private function upgradeMadelineProto(): void
    {
        $this->logger->logger(Lang::$current_lang['serialization_ofd'], Logger::WARNING);
        $this->settings->setSchema(new TLSchema);

        $this->cleanupProperties();
        $this->resetMTProtoSession("upgrading madelineproto", true, true);
        $this->config = ['expires' => -1];
        $this->dh_config = ['version' => 0];
        $this->initialize($this->settings);
        foreach ($this->secretChats as $chat) {
            try {
                $chat->notifyLayer();
            } catch (RPCErrorException) {
            }
        }
    }
    /**
     * Post-deserialization initialization function.
     *
     * @param Settings|SettingsEmpty $settings New settings
     * @param APIWrapper             $wrapper  API wrapper
     *
     * @psalm-suppress UnsupportedPropertyReferenceUsage
     *
     * @internal
     */
    public function wakeup(SettingsAbstract $settings, APIWrapper $wrapper): void
    {
        // Setup one-time stuffs
        Magic::start(light: false);
        MTProtoTools\Crypt\NativeExecutor::initialize();

        // Set API wrapper
        $this->wrapper = $wrapper;
        // Set reference to itself
        $this->reference();

        $deferred = new DeferredFuture;
        $this->initPromise = $deferred->getFuture();

        try {
            // Setup logger
            $this->setupLogger();

            // Before cleanupProperties(), whose database setup may already generate auth keys
            $this->loadRsaKeys();

            // Cleanup old properties, init new stuffs
            $this->cleanupProperties();

            // Re-set TL closures
            $callbacks = [$this, $this->peerDatabase];
            if ($this->settings->getDb()->getEnableFileReferenceDb()) {
                $callbacks []= $this->referenceDatabase;
            }
            if (!($this->authorization['user']['bot'] ?? false) && $this->settings->getDb()->getEnableMinDb()) {
                $callbacks[] = $this->minDatabase;
            }

            $this->TL->updateCallbacks($callbacks);

            $this->settings->getConnection()->init();
            // Setup language
            Lang::$current_lang =& Lang::$lang['en'];
            Lang::$currentPercentage = 100;
            if (Lang::$lang[$this->settings->getAppInfo()->getLangCode()] ?? false) {
                Lang::$current_lang =& Lang::$lang[$this->settings->getAppInfo()->getLangCode()];
                Lang::$currentPercentage = Lang::PERCENTAGES[$this->settings->getAppInfo()->getLangCode()];
            } else {
                Lang::$currentPercentage = 0;
            }
            // Apply the connection settings changed before the session was saved
            $this->datacenter->applySettings();
            // Reset MTProto session (not related to user session)
            $this->resetMTProtoSession("wakeup");
            // Update settings from constructor
            $this->updateSettings($settings);
            // Update TL callbacks
            $callbacks = [$this, $this->peerDatabase];
            if ($this->settings->getDb()->getEnableFileReferenceDb()) {
                $callbacks[] = $this->referenceDatabase;
            }
            if ($this->settings->getDb()->getEnableMinDb() && !($this->authorization['user']['bot'] ?? false)) {
                $callbacks[] = $this->minDatabase;
            }

            $this->loginState->wakeup();

            // Before anything can use the restored calls (the updates the loops started below fetch, the
            // onStart of the event handler), drop the ones this session is not in, without requests: the
            // incoming calls it never answered (they may have been answered by another session of the
            // account) and the group calls it did not join (older versions tracked every group call it
            // got updates about). The private calls whose end we may have missed expire later.
            $ringTimeout = intdiv((int) ($this->config['call_ring_timeout_ms'] ?? 90000), 1000);
            $receiveTimeout = intdiv((int) ($this->config['call_receive_timeout_ms'] ?? 20000), 1000);
            foreach ($this->calls as $call) {
                $call->expireAfterRestart($ringTimeout, $receiveTimeout);
            }
            $this->dropUnjoinedGroupCalls();

            // Connect to all DCs, start internal loops
            $loggedIn = false;
            if ($this->fullGetSelf()) {
                $loggedIn = true;
                $this->setupLogger();
                $this->startLoops();
                $this->getCdnConfig();
            } else {
                $this->startLoops();
            }
            // onStart event handler
            if ($this->event_handler && class_exists($this->event_handler) && is_subclass_of($this->event_handler, EventHandler::class)) {
                $this->setEventHandler($this->event_handler);
            }

            if ($this->event_handler_instance instanceof EventHandler
                && $f = $this->event_handler_instance->waitForInternalStart()
            ) {
                $this->handlePostponedUpdates($f);
            }
            $this->cacheFullDialogs();

            foreach ($this->broadcasts as $broadcast) {
                $broadcast->resume();
            }
            if ($loggedIn) {
                $this->resumeCalls();
                // Resume the calls restored from the session only now that the MTProto session was reset
                // and connected: resuming makes requests, and those sent before the reset are never answered.
                foreach ([...$this->calls, ...$this->groupCalls, ...$this->conferenceCalls] as $call) {
                    EventLoop::queue($call->resumeAfterRestart(...));
                }
            }
            // Publishing to an RTMP server doesn't need to be logged in.
            foreach ($this->rtmpStreams as $stream) {
                EventLoop::queue($stream->resumeAfterRestart(...));
            }

            foreach ($this->calls as $id => $call) {
                if ($call->getCallState() === CallState::ENDED) {
                    $this->cleanupCall($id);
                } elseif ($call->getCallState() === CallState::REQUESTED && time() - $call->public->date > 5*60) {
                    EventLoop::queue($call->discard(...));
                }
            }

        } catch (Throwable $e) {
            try {
                $this->report((string) $e);
            } catch (Throwable) {
            }
            // The session lock is released when the exception leaves the API constructor: stop the IPC server
            // and drop the instance from the references (serialized at shutdown), so nothing touches the session
            // without holding the lock (a client changing the database settings deleted the session from the
            // database while the next worker was loading it).
            try {
                $this->unreference();
            } catch (Throwable) {
            }
            throw $e;
        } finally {
            $deferred->complete();
        }
    }
    /**
     * Unreference instance, allowing destruction.
     *
     * @internal
     */
    public function unreference(): void
    {
        if (!isset($this->logger)) {
            $this->logger = new Logger(new \danog\MadelineProto\Settings\Logger);
        }
        $this->logger->logger('Will unreference instance');
        foreach (self::$references as $name => $instance) {
            if ($instance === $this) {
                unset(self::$references[$name]);
            }
        }
        $this->stopLoops();
        // Free the metrics port: when a new session is handed over to its IPC worker, the worker binds it.
        if ($this->promServer) {
            $promServer = $this->promServer;
            $this->promServer = null;
            try {
                $promServer->stop();
            } catch (Throwable $e) {
                $this->logger->logger("Error while stopping the metrics server: $e", Logger::ERROR);
            }
        }
        if (isset($this->seqUpdater)) {
            $this->seqUpdater->stop();
        }
        if (isset($this->updateState)) {
            foreach ($this->updateState->get() as $channelId => $_) {
                if (isset($this->feeders[$channelId])) {
                    $this->feeders[$channelId]->stop();
                }
                if (isset($this->updaters[$channelId])) {
                    $this->updaters[$channelId]->stop();
                }
            }
        }
        if (isset($this->datacenter)) {
            foreach ($this->datacenter->getDataCenterConnections() as $datacenter) {
                $datacenter->disconnect();
            }
        }
        $this->logger->logger('Unreferenced instance');
    }
    /** @internal */
    public function isCdn(int $dc): bool
    {
        $test = $this->settings->getConnection()->getTestMode() ? 'test' : 'main';
        $ipv6 = $this->settings->getConnection()->getIpv6() ? 'ipv6' : 'ipv4';
        return $this->dcList[$test][$ipv6][$dc]['cdn'] ?? false;
    }
    /**
     * Destructor.
     */
    public function __destruct()
    {
        $this->logger('Shutting down MadelineProto (MTProto)');
        $this->unreference();
        $this->logger('Successfully destroyed MadelineProto');
    }
    /**
     * @internal
     * @param API::NOT_LOGGED_IN|API::WAITING_*|API::LOGGED_IN|API::LOGGED_OUT $state
     */
    public function setLoginState(int $state): void
    {
        $this->loginState->publish($this->loginState->getState()->setState($state));
    }
    /**
     * @internal
     */
    public function isInited(): bool
    {
        return $this->initPromise?->isComplete() ?? false;
    }
    /**
     * @internal
     */
    public function waitForInit(): void
    {
        $this->initPromise?->await();
    }
    /**
     * Whether we're an IPC client instance.
     *
     * @psalm-pure
     */
    public function isIpc(): bool
    {
        return false;
    }
    /**
     * Whether we're an IPC server process (as opposed to an event handler).
     *
     * @psalm-external-mutation-free
     */
    public function isIpcWorker(): bool
    {
        return Magic::$isIpcWorker;
    }
    /**
     * Parse, update and store settings.
     *
     * @param SettingsAbstract $settings Settings
     */
    public function updateSettings(SettingsAbstract $settings): void
    {
        $this->updateSettingsInternal($settings);
    }
    /**
     * Parse, update and store settings.
     *
     * @param SettingsAbstract $settings Settings
     */
    private function updateSettingsInternal(SettingsAbstract $settings, bool $recurse = true): void
    {
        if ($settings instanceof SettingsEmpty) {
            if (!isset($this->settings)) {
                $this->settings = new Settings;
            } else {
                if ($this->v !== API::RELEASE || $this->settings->getSchema()->needsUpgrade()) {
                    $this->setupLogger();
                    $this->logger->logger("Generic settings have changed!", Logger::WARNING);
                    $this->upgradeMadelineProto();
                }
                return;
            }
        } else {
            if (!isset($this->settings)) {
                if ($settings instanceof Settings) {
                    $this->settings = $settings;
                } else {
                    $this->settings = new Settings;
                    $this->settings->merge($settings);
                }
            } else {
                $this->settings->merge($settings);
            }
        }
        if (!$this->settings->getAppInfo()->hasApiInfo()) {
            throw new Exception(Lang::$current_lang['api_not_set'], 0, null, 'MadelineProto', 1);
        }
        /** @var Settings $this->settings */

        // Setup logger
        if ($this->settings->getLogger()->hasChanged() || !isset($this->logger)) {
            $this->setupLogger();
        }

        if ($this->settings->getSchema()->getFuzzMode()) {
            RPCErrorException::$errorMethodMap = [];
            RPCErrorException::$descriptions = [];
        }

        if ($this->settings->getDb()->hasChanged()) {
            $this->logger->logger("The database settings have changed!", Logger::WARNING);
            $this->cleanupProperties();
            $this->settings->getDb()->applyChanges();
        }
        if ($this->settings->getMetrics()->hasChanged()) {
            $this->logger->logger("The prometheus settings have changed!", Logger::WARNING);
            $this->cleanupProperties();
            $this->settings->getMetrics()->applyChanges();
        }
        if ($this->settings->getSerialization()->hasChanged()) {
            $this->logger->logger("The serialization settings have changed!", Logger::WARNING);
            if (isset($this->serializeLoop)) {
                $this->serializeLoop->stop();
            }
            $this->serializeLoop = new PeriodicLoopInternal($this, $this->serialize(...), 'serialize', $this->settings->getSerialization()->applyChanges()->getInterval());
            $this->serializeLoop->start();
        }
        if ($recurse && ($this->settings->getAuth()->hasChanged()
            || $this->settings->getConnection()->hasChanged()
            || $this->settings->getSchema()->hasChanged()
            || $this->settings->getSchema()->needsUpgrade()
            || $this->v !== API::RELEASE)) {
            $this->setupLogger();
            $this->logger->logger("Generic settings have changed!", Logger::WARNING);
            if ($this->v !== API::RELEASE || $this->settings->getSchema()->needsUpgrade()) {
                $this->upgradeMadelineProto();
            }
            $this->initialize($this->settings);
        }
    }
    /**
     * Return current settings.
     */
    #[\Override]
    public function getSettings(): Settings
    {
        return $this->settings;
    }
    /**
     * Setup logger.
     *
     * @internal
     */
    public function setupLogger(): void
    {
        $this->logger = new Logger(
            $this->settings->getLogger(),
            (string) ($this->authorization['user']['username'] ?? $this->authorization['user']['id'] ?? ''),
        );
    }
    /**
     * Set up the logger, if this instance doesn't have one yet: it may still be being unserialized.
     *
     * @internal
     */
    public function setupLoggerIfMissing(): void
    {
        if (!isset($this->logger)) {
            $this->setupLogger();
        }
    }
    /**
     * Reset all MTProto sessions.
     *
     * @param boolean $de       Whether to reset the session ID
     * @param boolean $auth_key Whether to reset the auth key
     * @internal
     */
    public function resetMTProtoSession(string $why, bool $de = true, bool $auth_key = false): void
    {
        if (!\is_object($this->datacenter)) {
            throw new Exception(Lang::$current_lang['session_corrupted']);
        }
        foreach ($this->datacenter->getDataCenterConnections() as $id => $socket) {
            if ($de) {
                $socket->resetSession("resetMTProtoSession: $why");
            }
            if ($auth_key) {
                $socket->auth->setTempAuthKey(null, null);
            }
        }
    }
    /**
     * Reset the update state and fetch all updates from the beginning.
     */
    public function resetUpdateState(): void
    {
        if (isset($this->seqUpdater)) {
            $this->seqUpdater->stop();
        }
        $new = new CombinedUpdatesState;
        $channelIds = [];
        foreach ($this->updateState->get() as $state) {
            $channelIds[] = $state->channelId;
            $channelId = $state->channelId;
            $pts = $state->pts();
            $pts = $channelId ? max(1, $pts - 1000000) : ($pts > 4000000 ? $pts - 1000000 : max(1, $pts - 1000000));
            $new->get($channelId, ['pts' => $pts]);
        }
        sort($channelIds);
        foreach ($channelIds as $channelId) {
            if (isset($this->feeders[$channelId])) {
                $this->feeders[$channelId]->stop();
            }
            if (isset($this->updaters[$channelId])) {
                $this->updaters[$channelId]->stop();
            }
        }
        $this->updateState = $new;

        foreach ($channelIds as $channelId) {
            if (isset($this->feeders[$channelId])) {
                $this->feeders[$channelId]->start();
            }
            if (isset($this->updaters[$channelId])) {
                $this->updaters[$channelId]->start();
            }
        }
    }
    /**
     * Store RSA keys for CDN datacenters.
     */
    public function getCdnConfig(): void
    {
        try {
            foreach (($this->methodCallAsyncRead('help.getCdnConfig', [], $this->loginState->getState()->authorizedDc))['public_keys'] as $curkey) {
                $curkey = RSA::load($this->TL, $curkey['public_key']);
                $this->cdnRsaKeys[$curkey->fp] = $curkey;
            }
        } catch (\danog\MadelineProto\TL\Exception $e) {
            $this->logger->logger($e->getMessage(), Logger::FATAL_ERROR);
        } catch (RPCErrorException|CancelledException $e) {
            // Called by the update loops (and when starting): failing to refresh the keys of the CDN DCs (a timeout
            // while reconnecting, for example) must not end them. They're fetched again when connecting to a CDN DC
            // (AuthKeyHandler).
            $this->logger->logger("Could not get the CDN configuration: $e", Logger::ERROR);
        }
    }
    /**
     * Get cached server-side config.
     */
    public function getCachedConfig(): array
    {
        return $this->config;
    }
    /**
     * Get cached (or eventually re-fetch) server-side config.
     *
     * @param array $config Current config
     */
    public function getConfig(array $config = []): array
    {
        if ($this->config['expires'] > time()) {
            return $this->config;
        }
        $this->config = empty($config) ? $this->methodCallAsyncRead('help.getConfig', $config) : $config;
        $this->parseConfig();
        $this->logger->logger('Updated config!', Logger::NOTICE);
        return $this->config;
    }
    /**
     * Parse cached config.
     *
     * @psalm-external-mutation-free
     */
    private function parseConfig(): void
    {
        if (isset($this->config['dc_options'])) {
            $options = $this->config['dc_options'];
            unset($this->config['dc_options']);
            $this->parseDcOptions($options);
        }
    }
    /**
     * Whether we're currently connected to the test DCs.
     *
     * @return boolean
     *
     * @psalm-mutation-free
     */
    public function isTestMode(): bool
    {
        return $this->settings->getConnection()->getTestMode();
    }
    /**
     * Parse DC options from config.
     *
     * @param array $dc_options DC options
     *
     * @psalm-external-mutation-free
     */
    private function parseDcOptions(array $dc_options): void
    {
        $new = [];
        foreach ($dc_options as $dc) {
            if ($dc['static']) {
                continue;
            }

            $test = $this->config['test_mode'] ? 'test' : 'main';
            $id = $dc['id'];
            if ($this->config['test_mode']) {
                $id += 10000;
            }
            if ($dc['media_only']) {
                $id = -$id;
            }
            $ipv6 = $dc['ipv6'] ? 'ipv6' : 'ipv4';
            unset($dc['media_only'], $dc['id'], $dc['ipv6']);
            $new[$test][$ipv6][$id] = $dc;
        }
        $this->dcList = $new;
    }
    /**
     * Get info about the logged-in user, cached.
     *
     * Use fullGetSelf to bypass the cache.
     *
     * @psalm-mutation-free
     */
    public function getSelf(): array|false
    {
        return $this->authorization['user'] ?? false;
    }
    /**
     * Returns whether the current user is a bot.
     *
     * @psalm-mutation-free
     */
    public function isSelfBot(): bool
    {
        if ($this->loginState->getState()->state !== API::LOGGED_IN) {
            throw new Exception('Not logged in!');
        }
        return $this->authorization['user']['bot'];
    }
    /**
     * Returns whether the current user is a user.
     *
     * @psalm-mutation-free
     */
    public function isSelfUser(): bool
    {
        return !$this->authorization['user']['bot'];
    }
    /**
     * Returns whether the current user is a premium user, cached.
     *
     * @psalm-mutation-free
     */
    public function isPremium(): bool
    {
        return $this->getSelf()['premium'];
    }
    /**
     * Get info about the logged-in user, not cached.
     */
    public function fullGetSelf(): array|false
    {
        try {
            $this->authorization = ['user' => ($this->methodCallAsyncRead('users.getUsers', ['id' => [['_' => 'inputUserSelf']], 'specialMethodType' => SpecialMethodType::USER_RELATED]))[0]];
        } catch (RPCErrorException $e) {
            $this->logger->logger($e->getMessage());
            return false;
        }
        return $this->getSelf();
    }
    /**
     * Get authorization info.
     *
     * @return \danog\MadelineProto\API::NOT_LOGGED_IN|\danog\MadelineProto\API::WAITING_CODE|\danog\MadelineProto\API::WAITING_SIGNUP|\danog\MadelineProto\API::WAITING_PASSWORD|\danog\MadelineProto\API::LOGGED_IN|API::LOGGED_OUT
     *
     * @psalm-mutation-free
     */
    public function getAuthorization(): int
    {
        return $this->loginState->getState()->state;
    }
    /**
     * Get current password hint.
     *
     * @psalm-mutation-free
     */
    public function getHint(): string
    {
        if ($this->loginState->getState()->state !== API::WAITING_PASSWORD) {
            throw new Exception('Not waiting for the password!');
        }
        // Optional: an empty string if the account has none.
        $hint = $this->authorization['hint'] ?? '';
        Assert::string($hint);
        return $hint;
    }
    /**
     * Get what the web UI shows about the login in progress: the phone number, and the kind of code sent.
     *
     * Never the phone code hash, nor the code.
     *
     * @internal
     *
     * @return array{phoneNumber?: string, sentCode?: array{type: string, length: ?int, nextType: ?string, timeout: ?int}}
     */
    public function getWebLoginInfo(): array
    {
        $state = $this->loginState->getState()->state;
        $info = [];
        if (($state === API::WAITING_CODE || $state === API::WAITING_SIGNUP) && \is_string($this->authorization['phone_number'] ?? null)) {
            $info['phoneNumber'] = $this->authorization['phone_number'];
        }
        if ($state === API::WAITING_CODE && isset($this->authorization['type']['_'])) {
            $info['sentCode'] = [
                'type' => (string) $this->authorization['type']['_'],
                'length' => isset($this->authorization['type']['length']) ? (int) $this->authorization['type']['length'] : null,
                'nextType' => isset($this->authorization['next_type']['_']) ? (string) $this->authorization['next_type']['_'] : null,
                'timeout' => isset($this->authorization['timeout']) ? (int) $this->authorization['timeout'] : null,
            ];
        }
        return $info;
    }
    /**
     * IDs of peers where to report errors.
     *
     * @var list<int>
     */
    private array $reportDest = [];
    /**
     * Admin IDs.
     *
     * @var list<int>
     */
    private array $admins = [];
    /**
     * Check if has report peers.
     *
     * @psalm-mutation-free
     */
    public function hasReportPeers(): bool
    {
        return (bool) $this->reportDest;
    }
    /**
     * Check if has admins.
     *
     * @psalm-mutation-free
     */
    public function hasAdmins(): bool
    {
        return (bool) $this->admins;
    }
    /**
     * Get admin IDs (equal to all user report peers).
     */
    public function getAdminIds(): array
    {
        return $this->admins;
    }
    /**
     * Get a message to show to the user when starting the bot.
     */
    public function getWebMessage(string $message): string
    {
        Logger::log($message);

        $page = new Page(
            title: $message,
            view: 'status',
            step: Step::DONE,
            alerts: self::getWebAlerts(),
        );
        if ($this->hasEventHandler()) {
            $page->lead = Lang::$current_lang['webDoneLead'];
            if (!$this->hasReportPeers()) {
                Logger::log('!!! '.Lang::$current_lang['noReportPeers'].' !!!', Logger::FATAL_ERROR);
                Logger::log("!!! public function getReportPeers() { return '@yourtelegramusername'; } !!!", Logger::FATAL_ERROR);
                $page->addAlert(new Alert(
                    AlertLevel::ERROR,
                    Lang::$current_lang['noReportPeers'],
                    code: "public function getReportPeers() { return '@yourtelegramusername'; }",
                ));
            }
            $classes = [];
            if ($this->event_handler_instance instanceof EventHandler) {
                $classes[] = $this->event_handler_instance::class;
            }
            foreach ($this->pluginInstances as $class => $_) {
                $classes[] = $class;
            }
            foreach ($classes as $class) {
                foreach (Tools::validateEventHandlerClass($class) as $issue) {
                    $issue->log();
                    $page->addAlert($issue->getAlert());
                }
            }
        }

        return WebUI::render($this->settings->getTemplates(), $page);
    }
    /**
     * Get various warnings to show to the user in the web UI, as alerts.
     *
     * @internal
     *
     * @return list<Alert>
     */
    public static function getWebAlerts(): array
    {
        Magic::start(light: false);
        $alerts = [];
        if (API::RELEASE !== Magic::$latest_release) {
            $alerts[] = Alert::error(\sprintf(
                Lang::$current_lang['update_madelineproto'],
                API::RELEASE,
                Magic::$latest_release,
            ));
        }
        // danog/MadelineCrypto does the crypto of the hot paths natively (MTProto transport, AES, hashes, factorization).
        $nativeCrypto = \extension_loaded('madeline_crypto');
        if (!$nativeCrypto && !Magic::$hasOpenssl) {
            $alerts[] = Alert::warning(\sprintf(Lang::$current_lang['extensionRecommended'], 'openssl'));
        }
        if (!$nativeCrypto && !\extension_loaded('gmp')) {
            $alerts[] = Alert::warning(\sprintf(Lang::$current_lang['extensionRecommended'], 'gmp'));
        }
        // revolt-rs (the revolt extension, or compiled into danog/mongo-php-async-driver's mongodb extension)
        // registers Revolt's classes itself, with its own native driver: ext-uv would go unused.
        $nativeLoop = (new \ReflectionClass(EventLoop::class))->getExtensionName() !== false;
        if (!$nativeLoop && !\extension_loaded('uv')) {
            $alerts[] = Alert::info(\sprintf(Lang::$current_lang['extensionRecommended'], 'uv'));
        }
        if (Lang::$currentPercentage !== 100) {
            $alerts[] = Alert::info(new SafeHtml(\sprintf(Lang::$current_lang['translate_madelineproto_web'], Lang::$currentPercentage)));
        }
        return $alerts;
    }
    /**
     * Get various warnings to show to the user in the web UI.
     */
    public static function getWebWarnings(): string
    {
        return (new TemplateEngine)->render('partials/alerts', ['alerts' => self::getWebAlerts()]);
    }

    /** @internal */
    public function rethrowInner(\Throwable $e, bool $now = false): void
    {
        if ($e instanceof UnhandledFutureError) {
            $e = $e->getPrevious();
            \assert($e !== null);
        }
        // Thrown into a suspended fiber when no event loop error handler is set (e.g. a SIGTERM during an onStart
        // still running while the session is loaded, before startAndLoop sets one).
        if ($e instanceof UncaughtThrowable
            && ($e->getPrevious() instanceof SecurityException || $e->getPrevious() instanceof SignalException)
        ) {
            $e = $e->getPrevious();
        }
        if ($e instanceof SecurityException || $e instanceof SignalException) {
            if ($now) {
                throw $e;
            }
            AsyncTools::rethrow($e);
            return;
        }
        if (str_starts_with($e->getMessage(), 'Could not connect to DC ')) {
            if ($now) {
                throw $e;
            }
            AsyncTools::rethrow($e);
            return;
        }
        $eOrig = (string) $e;
        $e = Tools::taintEscape((string) $e);
        echo $e;
        $this->wrapper->logger($eOrig, Logger::FATAL_ERROR);
        $this->report("Surfaced: $eOrig");
    }

    /**
     * Sanitize peer(s) where to send errors occurred in the event loop.
     *
     * @internal
     * @param int|string|array<int|string> $userOrId Username(s) or peer ID(s)
     *
     * @return array<int>
     */
    public function sanitizeReportPeers(int|string|array $userOrId): array
    {
        if (!(\is_array($userOrId) && !isset($userOrId['_']) && !isset($userOrId['id']))) {
            $userOrId = [$userOrId];
        }
        $selfBot = $this->getSelf()['bot'];
        foreach ($userOrId as $k => &$peer) {
            try {
                $peer = $this->getInfo($peer);
                $type = $peer['type'];
                $peer = $peer['bot_api_id'];
                if ($type === 'bot' && $selfBot) {
                    unset($userOrId[$k]);
                    $this->logger("Can't use a bot as report peer: $peer", Logger::FATAL_ERROR);
                    continue;
                }
            } catch (Throwable $e) {
                unset($userOrId[$k]);
                $peer = json_encode($peer);
                $this->logger("Could not obtain info about report peer $peer: $e", Logger::FATAL_ERROR);
            }
        }
        /** @var array<int> $userOrId */
        return array_values($userOrId);
    }
    /**
     * Set peer(s) where to send errors occurred in the event loop.
     *
     * @param int|string|array<int|string> $userOrId Username(s) or peer ID(s)
     */
    public function setReportPeers(int|string|array $userOrId): void
    {
        $this->reportDest = $this->sanitizeReportPeers($userOrId);
        $this->admins = array_values(array_filter($this->reportDest, static fn (int $v) => $v > 0));
    }
    private ?LocalMutex $reportMutex = null;
    /**
     * Sends a message to all report peers (admins of the bot).
     *
     * @param string       $message      Message to send
     * @param ParseMode    $parseMode    Parse mode
     * @param array|null   $replyMarkup  Keyboard information.
     * @param integer|null $scheduleDate Schedule date.
     * @param boolean      $silent       Whether to send the message silently, without triggering notifications.
     * @param boolean      $background   Send this message as background message
     * @param boolean      $clearDraft   Clears the draft field
     * @param boolean      $noWebpage    Set this flag to disable generation of the webpage preview
     *
     * @return list<\danog\MadelineProto\EventHandler\Message>
     */
    public function sendMessageToAdmins(
        string $message,
        ParseMode $parseMode = ParseMode::TEXT,
        ?array $replyMarkup = null,
        ?int $scheduleDate = null,
        bool $silent = false,
        bool $noForwards = false,
        bool $background = false,
        bool $clearDraft = false,
        bool $noWebpage = false,
        ?Cancellation $cancellation = null
    ): array {
        $result = [];
        foreach ($this->admins as $report) {
            $result []= $this->sendMessage(
                peer: $report,
                message: $message,
                parseMode: $parseMode,
                replyMarkup: $replyMarkup,
                scheduleDate: $scheduleDate,
                silent: $silent,
                noForwards: $noForwards,
                background: $background,
                clearDraft: $clearDraft,
                noWebpage: $noWebpage,
                cancellation: $cancellation
            );
        }
        return $result;
    }
    /**
     * Sends a [rich message](https://core.telegram.org/bots/api#sendrichmessage) to all report peers (admins of the bot), see sendRichMessage.
     *
     * @param string|array|\danog\MadelineProto\EventHandler\Message\RichMessage $message Rich message: Markdown or HTML (depending on $parseMode), a list of blocks (Block objects or Bot API InputRichBlock arrays), a received RichMessage, or a Bot API InputRichMessage (see sendRichMessage)
     * @param RichParseMode $parseMode    How to parse a string $message: plain text (the default) is sent as a single paragraph, Markdown and HTML are parsed by Telegram.
     * @param array|null    $replyMarkup  Keyboard information.
     * @param integer|null  $scheduleDate Schedule date.
     * @param boolean       $silent       Whether to send the message silently, without triggering notifications.
     * @param boolean       $noForwards   Only for bots, disallows further re-forwarding and saving of the messages, even if the destination chat doesn’t have [content protection](https://telegram.org/blog/protected-content-delete-by-date-and-more) enabled
     * @param boolean       $background   Send this message as background message
     * @param boolean       $clearDraft   Clears the draft field
     * @param array         $media        Media referenced by Markdown or HTML messages, as a map from ID to file (see sendRichMessage); uploaded once for all admins.
     * @param boolean       $rtl          Whether the text is right-to-left
     * @param boolean       $noAutolink   Whether to skip the automatic detection of mentions, hashtags, URLs and so on
     * @param ?Cancellation $cancellation Cancellation
     *
     * @return list<\danog\MadelineProto\EventHandler\Message>
     */
    public function sendRichMessageToAdmins(
        string|array|\danog\MadelineProto\EventHandler\Message\RichMessage $message,
        RichParseMode $parseMode = RichParseMode::TEXT,
        ?array $replyMarkup = null,
        ?int $scheduleDate = null,
        bool $silent = false,
        bool $noForwards = false,
        bool $background = false,
        bool $clearDraft = false,
        array $media = [],
        bool $rtl = false,
        bool $noAutolink = false,
        ?Cancellation $cancellation = null
    ): array {
        if (!$this->admins) {
            return [];
        }
        // Convert (and upload) once: a ReadableStream can only be uploaded once. Files are uploaded for the first
        // admin (bots can't upload media without a chat), and the uploaded media can be sent to the others too.
        $message = $this->toInputRichMessage(
            InputConverter::fromParameters($message, $parseMode, $media, $rtl, $noAutolink),
            $this->admins[0],
            cancellation: $cancellation,
        );
        $result = [];
        foreach ($this->admins as $report) {
            $result []= $this->sendRichMessage(
                peer: $report,
                message: $message,
                replyMarkup: $replyMarkup,
                scheduleDate: $scheduleDate,
                silent: $silent,
                noForwards: $noForwards,
                background: $background,
                clearDraft: $clearDraft,
                cancellation: $cancellation
            );
        }
        return $result;
    }
    /**
     * Report an error to the previously set peer.
     *
     * @param string $message   Error to report
     * @param string $parseMode Parse mode
     */
    public function report(string $message, string $parseMode = ''): void
    {
        $this->logger->logger("Reporting: $message", Logger::FATAL_ERROR);
        if (!$this->reportDest) {
            return;
        }

        $this->reportCache ??= new LocalCache();
        $key = hash('xxh128', $message);
        if ($this->reportCache->get($key)) {
            return;
        }
        $this->reportCache->set($key, true, 60);

        $this->reportMutex ??= new LocalMutex;
        $lock = $this->reportMutex->acquire();
        try {
            $file = null;
            if ($this->settings->getLogger()->getType() === Logger::FILE_LOGGER
                && $path = $this->settings->getLogger()->getExtra()) {
                $temp = tempnam(sys_get_temp_dir(), 'madelinelog');
                pipe(openFile($path, 'r'), openFile($temp, 'w'));
                $path = $temp;
                try {
                    if (!getSize($path)) {
                        $message = "!!! WARNING !!!\nThe logfile is empty, please DO NOT delete the logfile to avoid errors in MadelineProto!\n\n$message";
                    } else {
                        $file = $this->methodCallAsyncRead(
                            'messages.uploadMedia',
                            [
                                'peer' => $this->reportDest[0],
                                'media' => [
                                    '_' => 'inputMediaUploadedDocument',
                                    'file' => $path,
                                    'attributes' => [
                                        ['_' => 'documentAttributeFilename', 'file_name' => 'MadelineProto.log'],
                                    ],
                                ],
                            ],
                        );
                    }
                } finally {
                    deleteFile($path);
                }
            }
            $sent = false;
            foreach ($this->reportDest as $id) {
                try {
                    $this->methodCallAsyncRead('messages.sendMessage', ['peer' => $id, 'message' => self::normalizeReportText($message), 'parse_mode' => $parseMode]);
                    if ($file) {
                        $this->methodCallAsyncRead('messages.sendMedia', ['peer' => $id, 'media' => $file]);
                    }
                    $sent = true;
                } catch (Throwable $e) {
                    $this->logger("While reporting to $id: $e", Logger::FATAL_ERROR);
                }
            }
            if ($sent && $file) {
                $this->logger->truncate();
                $this->logger->logger('Reported!');
            }
        } finally {
            EventLoop::queue($lock->release(...));
        }
    }
    /**
     * Normalize error-report text sent as a Telegram message via messages.sendMessage.
     *
     * Strictly plain message text (scrubbed to valid UTF-8), never a file path, URL, or callable.
     *
     * @psalm-pure
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape callable
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function normalizeReportText(string $message): string
    {
        return mb_scrub($message, 'UTF-8');
    }

    /**
     * Get memory profile with memprof.
     */
    public function getMemoryProfile(): string
    {
        if (!\extension_loaded('memprof')) {
            throw Exception::extension('memprof');
        }
        if (!memprof_enabled()) {
            throw new Exception("Memory profiling is not enabled, set the MEMPROF_PROFILE=1 environment variable or GET parameter to enable it.");
        }
        $file = fopen('php://memory', 'r+');
        memprof_dump_pprof($file);
        fseek($file, 0);

        return stream_get_contents($file);
    }

    /**
     * Report memory profile with memprof.
     */
    public function reportMemoryProfile(): void
    {
        $pprof = $this->getMemoryProfile();

        $current = "Current memory usage: ".round(memory_get_usage()/1024/1024, 1) . " MB";
        $file = [
            '_' => 'inputMediaUploadedDocument',
            'file' => new ReadableBuffer($pprof),
            'attributes' => [
                ['_' => 'documentAttributeFilename', 'file_name' => 'report.pprof'],
            ],
        ];
        foreach ($this->reportDest as $id) {
            try {
                $this->methodCallAsyncRead('messages.sendMedia', ['peer' => $id, 'message' => $current, 'media' => $file]);
            } catch (Throwable $e) {
                $this->logger("While reporting memory profile to $id: $e", Logger::FATAL_ERROR);
            }
        }
    }
    /**
     * Get full list of MTProto and API methods.
     */
    public function getAllMethods(): array
    {
        $methods = [];
        foreach ($this->getTL()->getMethods()->by_id as $method) {
            $methods[] = $method['method'];
        }
        return array_merge($methods, get_class_methods(InternalDoc::class));
    }
    /**
     * @internal
     *
     * @psalm-pure
     */
    #[\Override]
    public function getMethodAfterResponseDeserializationCallbacks(): array
    {
        return [];
    }
    /**
     * @internal
     *
     * @psalm-pure
     */
    #[\Override]
    public function getMethodBeforeResponseDeserializationCallbacks(): array
    {
        return [];
    }
    /**
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public function populateSupportUser(array $support): void
    {
        $this->supportUser = $support['user']['id'];
    }
    /**
     * @internal
     *
     * @psalm-external-mutation-free
     */
    public function populateConfig(array $config): void
    {
        $this->config = $config;
    }
    /** @internal */
    public function handleAuthorization(array $authorization, Connection $connection): void
    {
        $this->authFuture = $f = async($this->processAuthorization(...), $authorization, $connection->getDatacenter());
        $f->finally(function () use ($f): void {
            if ($f === $this->authFuture) {
                $this->authFuture = null;
            }
        });
    }
    /**
     * @internal
     *
     * @psalm-mutation-free
     */
    #[\Override]
    public function getConstructorAfterDeserializationCallbacks(): array
    {
        return [
            'help.support' => [$this->populateSupportUser(...)],
            'config' => [$this->populateConfig(...)],
            'auth.authorization' => [$this->handleAuthorization(...)],
        ];
    }
    /**
     * @internal
     *
     * @psalm-pure
     */
    #[\Override]
    public function getConstructorBeforeDeserializationCallbacks(): array
    {
        return [];
    }
    /**
     * @internal
     *
     * @psalm-pure
     */
    #[\Override]
    public function getConstructorBeforeSerializationCallbacks(): array
    {
        return [];
    }
    /**
     * @internal
     *
     * @psalm-mutation-free
     */
    #[\Override]
    public function getTypeMismatchCallbacks(): array
    {
        return array_merge(
            array_fill_keys(
                [
                    'InputUser',
                    'InputChannel',
                ],
                $this->getInputConstructor(...),
            ),
            array_fill_keys(
                [
                    'InputMedia',
                    'InputDocument',
                    'InputPhoto',
                ],
                $this->getFileInfo(...),
            ),
            [
                'InputFileLocation' => $this->getDownloadInfo(...),
                'InputPeer' => $this->getInputPeer(...),
                'InputDialogPeer' => $this->getInputDialogPeer(...),
                'InputCheckPasswordSRP' => $this->getPasswordSRP(...),
            ],
        );
    }
    /** @internal */
    public function getInputDialogPeer(mixed $id): array
    {
        return ['_' => 'inputDialogPeer', 'peer' => $this->getInputPeer($id)];
    }
    /**
     * @internal
     *
     * @return array{_: string, has_password: bool, new_algo: array{_: string, ...}, current_algo?: array{_: string, ...}, ...}
     */
    public function getPassword(): array
    {
        return $this->methodCallAsyncRead('account.getPassword', ['specialMethodType' => SpecialMethodType::USER_RELATED]);
    }
    /** @internal */
    public function getPasswordSRP(#[\SensitiveParameter] string $password): array
    {
        return (new PasswordCalculator($this->getPassword()))->getCheckPassword($password);
    }
    /**
     * Get debug information for var_dump.
     *
     * @psalm-mutation-free
     */
    public function __debugInfo(): array
    {
        $vars = get_object_vars($this);
        unset($vars['peerDatabase'], $vars['referenceDatabase'], $vars['minDatabase'], $vars['TL']);
        return $vars;
    }
}
