# Contributing

This page covers a working copy, the checks to run before a pull request, and how a change is made. The design of the
code is in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), and the tests are described in [docs/TESTING.md](docs/TESTING.md).

## Set up

You need:

- PHP 8.5, with the extensions that the workflow lists (gd, mysqli, pdo_sqlite, zip, exif, intl, mbstring, xml, xsl, fileinfo
  and imagick), and Composer. The plugin declares PHP 8.3 as its lowest version. The continuous integration runs the tests on
  PHP 8.5 and a syntax check on PHP 8.3.
- Node 24. The frontend pins 24.18.0 in `frontend/.nvmrc`, and the workflow pins npm 11.16.0.
- GNU gettext (`msgfmt`) for the translation steps, and `unzip`, which the archive check (`npm run check:artifact`) uses.
- `cwebp` for the picture tests, and Python 3 with `lxml` and `PyYAML` for the Python tests.

Install the locked dependencies once. The folders `node_modules` and `vendor` are not part of the repository.

```sh
npm --prefix frontend ci
composer --working-dir=wp-content/plugins/iarf-network install --no-dev --no-interaction --prefer-dist
composer --working-dir=tools/php-quality install --no-interaction --prefer-dist
```

## Checks before a pull request

Run the checks that cover your change. The full gate comes last.

1. Syntax: `node scripts/check-php-syntax.mjs` checks every PHP file that git does not ignore, except those in `vendor`,
   `node_modules`, `build`, `dist` and `graphify-out` folders.
2. The tests you touched, one at a time:
   - PHP: `php tests/<name>_test.php`, from the repository root.
   - Frontend: `node --test tests/<name>.test.mjs`, from `frontend/`.
3. Frontend: `npm run quality` from `frontend/` checks the formatting, the lint rules, the type debt, the dependency cycles and
   the translation files. `npm run typecheck` runs the TypeScript checks.
4. A new test must be reached by the workflow. `node scripts/check-test-coverage.mjs` checks it. See
   [docs/TESTING.md](docs/TESTING.md).
5. A new setting or hook: `php ops/build-settings-doc.php` and `php ops/build-extending-doc.php` rebuild the pages in
   [docs/SETTINGS.md](docs/SETTINGS.md) and [docs/EXTENDING.md](docs/EXTENDING.md). Commit the rebuilt pages with the change.
   `php tests/settings_doc_contract_test.php` and `php tests/extension_contract_test.php` check them.
6. The full gate: `python3 scripts/local-quality.py` runs the GitHub quality workflow on this machine. It takes about half an
   hour. `--job php` or another job id runs one job (the job ids are the keys under `jobs:` in
   `.github/workflows/quality.yml`), and `--php` names the PHP version. The gate checks a commit: commit your change first, or
   name another commit with `--ref`.

## Static analysis and translations

The `php` job runs three checks on the PHP. Install the tools first with `composer --working-dir=tools/php-quality install`,
then run them from the repository root:

```sh
tools/php-quality/vendor/bin/phpstan analyse --configuration=tools/php-quality/phpstan.neon --memory-limit=1G --no-progress
tools/php-quality/vendor/bin/phpstan analyse --configuration=tools/php-quality/phpstan-names.neon --memory-limit=1G --no-progress
tools/php-quality/vendor/bin/phpcs --standard=tools/php-quality/security.xml
```

The first run analyses the whole plugin at PHPStan level 5, against the notes accepted in `phpstan-baseline.neon`. The names
run is at level 0 over the whole plugin, with no baseline. It reports calls to functions, classes and constants that do not
exist. `phpcs` applies the WordPress security rules: nonces, sanitising, escaping and prepared SQL.

Translations use these commands, run from `frontend/`:

- `npm run i18n:check` checks the source translation template and the language files without changing them.
- `npm run i18n:update` refreshes the template after message changes, and brings the language files into step with it.
- `npm run i18n:missing` lists untranslated strings. `npm run i18n:merge` writes checked translations.

[docs/INTERFACE_TRANSLATION.md](docs/INTERFACE_TRANSLATION.md) describes how the interface text is translated.

## Building the release archive

`iarf-network.zip` holds one folder, `iarf-network/`, which is the form that [INSTALL.md](docs/INSTALL.md) describes.

`npm run package` in `frontend/` runs the checks and the build, and then writes the archive. It also bumps the version in the
plugin header. To build an archive that keeps the version, run these from `frontend/`, in this order, as the workflow does:

```sh
npm run build
npm run check:appearance
npm run i18n:compile
IARF_SKIP_VERSION_BUMP=1 node build-zip.js
npm run check:artifact
```

The archive is written at the repository root. The translation steps need GNU gettext, and the last step needs `unzip`.

## Pull requests

- Keep a change to one purpose. Say in the description what changed and why, for a reader who has not seen the discussion.
- Include the test that proves the change. If the change fixes a fault, say that the test fails on the code before the fix.
- The quality workflow runs on every push and on every pull request. Merging is decided by the maintainer.

## Code and text

- Class, function, option, table, hook and route names keep their `iarf_` prefix.
- Comments say why the code does what it does, when the code cannot show it. Use British English.
- Put no personal data, host names or real group names in code, comments, tests or examples. Use `example.org`, "Example
  Network", or a made-up member name.
- New text that the people read goes through WordPress's translation functions with the text domain `iarf-network`.

## Security

Report a security problem as [SECURITY.md](SECURITY.md) describes. Do not open a public issue for it.
