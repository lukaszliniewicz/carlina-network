# Testing

The Network has PHP tests for the server, frontend tests for the React application, and tests for the calendar and the
socket relay. This page says where each kind lives, how to run one, and what a new test must do to count.

## Where the tests are

| Kind | Location | Name | Runs with |
|---|---|---|---|
| PHP | `tests/` at the repository root | `tests/<topic>_test.php` | `php tests/<topic>_test.php` |
| Frontend | `frontend/tests/` | `<topic>.test.mjs` or `<topic>.test.ts` | `node --test tests/<topic>.test.mjs` from `frontend/`. A `.ts` file runs with `node --experimental-strip-types --test` |
| Frontend browser | `frontend/tests/` | `<topic>-browser.test.mjs` | the same; they start Chromium through Playwright |
| Calendar | `wp-content/plugins/iarf-network/inc/modules/events/calendar/tests/` | `<topic>.test.mjs` | `npm test` in the calendar folder |
| Socket relay | `socket-server/test/` | `<topic>.test.js` | `npm test` in `socket-server/` |

Helper files such as `tests/*_fixture.php` are not tests. They are listed in `NOT_RUN` in `scripts/check-test-coverage.mjs`,
with the test that loads them.

## Running tests

Run a PHP test with `php` from the repository root. Some tests load WordPress's own source. CI fetches that source with
`scripts/fetch-wordpress-core.mjs` and passes its folder in the `WP_CORE_PATH` variable. Locally, point `WP_CORE_PATH` at a
copy of the same WordPress version to run those.

Frontend tests run from `frontend/`. The `test:` scripts in `frontend/package.json` group them by area, and `npm test` runs
the groups in turn. Run one file while you work on it. Browser tests start Chromium through Playwright.

For a full check of the change, `python3 scripts/local-quality.py` runs the GitHub quality workflow on this machine, against
a clean worktree of one commit. It reads `.github/workflows/quality.yml`, so that file stays the only list of checks. It takes
about half an hour and needs the tools the workflow installs: Node at the version the workflow pins, PHP 8.5 with the listed
extensions and Composer, and Docker for the fresh-site check.

## What makes a test count

A test runs only when a step of the workflow reaches it. The coverage check, `node scripts/check-test-coverage.mjs`, follows
the `npm run`, `npm test` and `npm --prefix <dir> run` commands in the workflow. A test file that none of them reaches fails
the check, unless `NOT_RUN` in that script lists it with a reason.

A test that skips itself must be on the skip list in the same script, with its number of skip sites and a reason. A skip in
any other file fails the check.

## Adding a test

1. Name the file for what it proves: `tests/<area>_<behaviour>_test.php`, or `frontend/tests/<area>-<behaviour>.test.mjs`.
2. Make it run in CI.
   - A PHP test gets its own `run:` step in the `php` job of `.github/workflows/quality.yml`, next to a test on the same
     subject. Its step name says what the test checks.
   - The frontend job runs `npm test`, which runs the `test:` scripts in its chain. Add a frontend test to the `test:` script
     of its area in `frontend/package.json`, and check that the area is in that chain.
3. Run it on its own, from the directory the workflow runs it in.
4. Run `node scripts/check-test-coverage.mjs`. It must pass.

A test that checks a fix must fail on the code before the fix. Run it against the old code once, to see that it fails there.

## Writing the test

- Run the real class or component over small stand-ins for what it depends on, and check what it does. A test that only
  searches the source for a word shows that the word is there, not that the behaviour is right.
- Use data in the shape the code really stores or sends. Read the code that writes the data first. A test built on invented
  data can pass while the real data fails.
- Keep the test's own temporary files in a folder of its own, not in the repository.

## When a test fails

A failing PHP test exits with a non-zero status. The local gate keeps the record of each run in
`~/.cache/iarf-network-quality/logs/`, or under `XDG_CACHE_HOME` when that is set.
