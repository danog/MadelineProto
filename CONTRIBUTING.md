# Contributing

To contribute to this project simply fork it, make all improvements, commit changes (squashing is recommended for multiple commits) and submit a pull request. That's it!  

If you have an issue, please *always* upload MadelineProto logs from when the error occurred to hastebin or similar websites.

To bump the layer to the latest one, clone the repo (with all submodules) and run `composer build`.  

## Translations

The translations are the JSON files in [`langs/`](langs), one per language, named by its language code; `en.json` is the reference, the English text of every string.
To fix a translation, or add a missing string:

1. Edit the value in `langs/xx.json` (`xx` is your language's code); never change the key. To find the key, search `en.json` for the English text.
2. Keep the placeholders (`%s`, `%d`, `%%`) and the HTML tags of the English string. A string whose placeholders or tags don't match is ignored, and users see the English text instead.
3. Run `php tools/translator.php` from the repository root: it prints every string it ignores. The command also rewrites `src/Lang.php`, which is generated: don't commit that file (`git checkout src/Lang.php`).
4. Commit only the files in `langs/` and open a pull request against `v8`, naming the language in the title. You don't need to bump the version or pick a release label.

The automatic build regenerates `src/Lang.php` from `langs/`, and the next release ships the fix. More details in the [documentation](https://docs.madelineproto.xyz/docs/CONTRIB.html#translation).

## Optional native cryptography

The optional Rust extension shares one crypto worker between IGE and transport message decoding.
Factories retain IGEFFI (system libcrypto), ext-openssl and phpseclib fallbacks when the extension is unavailable.
The Docker image includes it; elsewhere, install it with [PIE](https://github.com/php/pie)
(`pie install danog/madelinecrypto`). Its sources, tests and documentation are in
[danog/MadelineCrypto](https://github.com/danog/MadelineCrypto).

Bye :)
