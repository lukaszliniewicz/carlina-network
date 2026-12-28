#!/usr/bin/env node
// Fails the release check when a test file runs in no CI step, and when a test skips
// itself without a reason on the list below. A skip is a failure unless its file is
// listed, so a missing prerequisite cannot pass as a success.
//
// The check starts from the steps of .github/workflows/quality.yml. It follows each
// `npm run <script>`, `npm test` and `npm --prefix <dir> run <script>`, and each
// `node .../run-suite.mjs <script>`, through the package.json of the directory the
// command runs in, and records every test file that a reached command names. A
// Playwright configuration counts only when a reached command starts it, and then the
// specs it selects run. A file that no reached command runs fails unless NOT_RUN lists
// it with a reason. Naming a test in a script that no step reaches does not run it.

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const WORKFLOW = '.github/workflows/quality.yml';
const CALENDAR = 'wp-content/plugins/iarf-network/inc/modules/events/calendar';
const PRUNED = new Set(['node_modules', 'vendor', 'dist', 'build', 'assets', '.git']);
const NODE_TEST = /\.(?:test|spec)\.(?:mjs|js|cjs|ts|tsx)$/;
const TEST_PATH = /(?:\.(?:test|spec)\.[cm]?[jt]sx?|_test\.(?:php|py))$/;
const PATH_WORD = /\/|\.(?:php|py|[cm]?[jt]sx?)$/;

// Test files that no step runs, each with the reason. Helpers that another test loads
// are listed too, so that they are not mistaken for tests.
export const NOT_RUN = new Map([
    ['tests/activity_translation_routes_fixture.php', 'Fixture loaded by tests/activity_translation_routes_test.php.'],
    ['tests/directory_runtime_fixture.php', 'Fixture loaded by the directory tests (tests/directory_runtime_test.php and others).'],
    ['tests/email_settings_store_fixture.php', 'Fixture loaded by tests/email_admin_config_test.php.'],
    ['tests/fixture-cli-case.php', 'Shared helper loaded by tests/directory_runtime_fixture.php and the member directory tests.'],
    ['tests/lms_course_plan_contract_cli.php', 'Command-line harness run by frontend/tests/lms-course-plan-contract.test.mjs and lms-course-duplicate-session.test.mjs.'],
    ['tests/lms_page_normalizer_cli.php', 'Command-line harness run by frontend/tests/lms-page-vocabulary.test.mjs.'],
    ['tests/lms_quiz_server_doubles.php', 'Stand-ins loaded by the tests of course activities, marks and certificates.'],
    ['tests/lms_course_work_list_doubles.php', 'Stand-ins loaded by the tests of open coursework, its calendar entries and its notices.'],
    ['tests/lms_page_wp_core.php', 'WordPress core pieces loaded by the LMS page tests, which fail without core.'],
    ['tests/translation_review_fixture.php', 'Fixture loaded by the translation review and Pandrator tests.'],
    ['tests/translation_run_readiness_fixture.php', 'Fixture loaded by tests/translation_run_service_test.php.'],
    ['tests/translation_work_hook_fixture.php', 'Fixture loaded by tests/translation_work_notifications_test.php.'],
    ['tests/messaging_request_native_validation_test.php', 'Needs a booted WordPress CLI (wp eval-file) with the Network active; the release check does not boot WordPress.'],
    ['frontend/tests/mermaid-links-browser.test.mjs', 'Checks a diagram in a post on a live server. It needs IARF_MERMAID_POST_FIXTURE, so it is run by hand against that server.'],
    ['frontend/e2e/tests/activity-reply.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/activity-share.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/admin-sidebar.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/course-authoring-ux.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/course-cover-position.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/library-activity-group.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/lms-youtube-metadata.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/local-time-dialog.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/localization-player.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/media-lightbox.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/member-meetings.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/member-profile.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/notifications.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/personal-calendar.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/responsive-navigation.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/route-loading-app.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/timezone-combobox.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/universal-actions.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
    ['frontend/e2e/tests/pwa-update.smoke.spec.ts', 'not yet in the release check: the e2e config imports Free Library components, so the build needs that checkout (IARF_FREE_LIBRARY_ROOT), which the workflow does not check out; Chromium and the e2e server on port 4187'],
]);

// Test files that may skip themselves, with how many skip sites they hold and why a
// skip is legitimate there. A skip in any other file is a failure.
export const SKIPS = new Map([
    ['frontend/tests/appearance-dist-contract.test.mjs', { sites: 1, reason: 'Needs the built appearance bundle. The frontend job builds before its tests, so the skip is reached only without a build.' }],
    ['frontend/tests/i18n-corrections.test.mjs', { sites: 6, reason: 'Needs the pinned WP-CLI and the frontend toolchain. The frontend job installs both; the skip covers a machine without them.' }],
    ['frontend/tests/group-contacts-admin-browser.test.mjs', { sites: 1, reason: 'Saves review screenshots when IARF_CONTACTS_SCREENS names a folder. A review tool run by hand; it skips otherwise.' }],
    ['frontend/tests/group-contacts-official-browser.test.mjs', { sites: 1, reason: 'Saves review screenshots when IARF_CONTACTS_SCREENS names a folder. A review tool run by hand; it skips otherwise.' }],
    ['frontend/tests/group-contacts-browser.test.mjs', { sites: 1, reason: 'Saves review screenshots when IARF_CONTACTS_SCREENS names a folder. A review tool run by hand; it skips otherwise.' }],
    ['frontend/tests/group-tasks-header-browser.test.mjs', { sites: 1, reason: 'Saves review screenshots when IARF_GROUP_TASKS_SCREENS names a folder. A review tool run by hand; it skips otherwise.' }],
    ['frontend/tests/mermaid-links-browser.test.mjs', { sites: 1, reason: 'Checks a diagram published through a live server. Needs IARF_MERMAID_POST_FIXTURE, so it is run by hand against that server.' }],
    ['frontend/e2e/tests/appearance-controls.spec.ts', { sites: 2, reason: 'The IARF-styles checks need the theme checkout (IARF_THEME_ROOT). Production PHP card rendering needs the Library checkout (IARF_FREE_LIBRARY_ROOT).' }],
    ['frontend/e2e/tests/course-cover-position.smoke.spec.ts', { sites: 1, reason: 'Native touch input uses Chromium\'s test protocol. The other browsers skip it by design.' }],
    ['tests/local_quality_test.py', { sites: 1, reason: 'Needs network namespaces (unshare). Skips on a machine that refuses them.' }],
    ['scripts/check-test-coverage.test.mjs', { sites: 2, reason: 'Its fixtures hold skip calls as text. Those strings are data, not skipped tests.' }],
]);

function readOr(root, file) {
    const full = path.join(root, file);
    return existsSync(full) ? readFileSync(full, 'utf8') : '';
}

// Files under a folder, skipping dependency and build trees.
function listFiles(root, folder, accept) {
    const found = [];
    const walk = (relative) => {
        if (!existsSync(path.join(root, relative))) return;
        for (const entry of readdirSync(path.join(root, relative), { withFileTypes: true })) {
            if (PRUNED.has(entry.name)) continue;
            const child = path.posix.join(relative, entry.name);
            if (entry.isDirectory()) walk(child);
            else if (accept(child)) found.push(child);
        }
    };
    walk(folder);
    return found.sort();
}

const topLevel = (folder) => (file) => path.posix.dirname(file) === folder;

// Calls and options that skip a test: t.skip(), test.skip(), and `skip:` in options.
function skipSites(file, text) {
    if (file.endsWith('.php')) return [...text.matchAll(/['"]SKIP /g)].length;
    if (file.endsWith('.py')) {
        return [...text.matchAll(/\bskipTest\(|@(?:unittest\.)?skip\w*\(/g)].length;
    }
    return (
        [...text.matchAll(/\.skip\(/g)].length +
        [...text.matchAll(/(?:^|[{,(])\s*skip:(?!\s*false\b)/gm)].length
    );
}

function unquote(value) {
    return value.replace(/^(['"])(.*)\1$/, '$2');
}

// The jobs of a workflow file: each job's default working directory, and each step's
// name, working directory and run text. It reads the layout of this repository's
// workflow (two-space job keys, four-space sections, block scalars), and the tests
// check it against the real file.
export function readWorkflowJobs(text) {
    const jobs = [];
    const lines = text.split('\n');
    let inJobs = false;
    let job;
    let section = '';
    let subsection = '';
    let step;
    let block;
    let plain;
    const finishBlock = () => {
        const { step: owner, key, lines: text, folded } = block;
        owner[key] = folded ? text.join(' ').trim() : text.join('\n').trim();
        block = undefined;
    };
    for (const raw of lines) {
        const body = raw.trim();
        const indent = raw.length - raw.trimStart().length;
        if (block) {
            if (body === '' || indent > 8) {
                block.lines.push(body);
                continue;
            }
            finishBlock();
        }
        // A plain value may continue on lines indented past its key; YAML folds them.
        if (plain) {
            if (body === '') continue;
            if (indent > 8) {
                plain.step[plain.key] = `${plain.step[plain.key]} ${body}`;
                continue;
            }
            plain = undefined;
        }
        if (body === '' || body.startsWith('#')) continue;
        if (indent === 0) {
            inJobs = body === 'jobs:';
            job = undefined;
            continue;
        }
        if (!inJobs) continue;
        if (indent === 2) {
            const match = /^([\w-]+):$/.exec(body);
            job = match ? { key: match[1], defaultsWorkingDirectory: undefined, steps: [] } : undefined;
            if (job) jobs.push(job);
            section = '';
            subsection = '';
            step = undefined;
            continue;
        }
        if (!job) continue;
        if (indent === 4) {
            section = body.replace(/:$/, '');
            subsection = '';
            step = undefined;
            continue;
        }
        if (section === 'defaults') {
            if (indent === 6 && body === 'run:') subsection = 'run';
            const directory = /^working-directory:\s*(.+)$/.exec(body);
            if (indent === 8 && subsection === 'run' && directory) {
                job.defaultsWorkingDirectory = unquote(directory[1].trim());
            }
            continue;
        }
        if (section !== 'steps') continue;
        let pair = body;
        if (indent === 6 && body.startsWith('- ')) {
            step = { name: '', run: '', workingDirectory: undefined };
            job.steps.push(step);
            pair = body.slice(2);
        } else if (indent !== 8 || !step) {
            continue;
        }
        const match = /^([\w-]+):\s*(.*)$/.exec(pair);
        if (!match) continue;
        const [, key, value] = match;
        if (/^[|>][+-]?$/.test(value)) {
            block = { step, key, lines: [], folded: value.startsWith('>') };
            continue;
        }
        if (key === 'name' || key === 'run') {
            step[key] = unquote(value);
            plain = { step, key };
        } else if (key === 'working-directory') {
            step.workingDirectory = unquote(value);
        }
    }
    if (block) finishBlock();
    return jobs.map(({ key, defaultsWorkingDirectory, steps }) => ({
        key,
        defaultsWorkingDirectory,
        steps,
    }));
}

// The specs a Playwright configuration selects: those under its testDir, narrowed to
// its testMatch names when it lists them.
function playwrightSpecs(root, configFile) {
    const text = readOr(root, configFile);
    if (!text) return [];
    // Without a testDir, Playwright looks in the folder of the configuration.
    const directory = /testDir:\s*['"]([^'"]+)['"]/.exec(text);
    const folder = directory
        ? path.posix.join(path.posix.dirname(configFile), directory[1])
        : path.posix.dirname(configFile);
    const specs = listFiles(root, folder, (file) => /\.spec\.ts$/.test(file));
    const selection = /testMatch:\s*\[([\s\S]*?)\]/.exec(text);
    if (!selection) return specs;
    const patterns = [...selection[1].matchAll(/['"]([^'"]+)['"]/g)].map((match) =>
        match[1].replace(/^\*\*\//, ''),
    );
    const matches = (pattern, name) =>
        pattern.includes('*')
            ? new RegExp(`^${pattern.split('*').map(escapeRegExp).join('.*')}$`).test(name)
            : pattern === name;
    return specs.filter((file) => {
        const name = path.posix.basename(file);
        return patterns.some((pattern) => matches(pattern, name));
    });
}

function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// The commands of a run text, split where a shell would start a new one.
function segmentsOf(text) {
    return text.split(/\n|&&|\|\||;|\|/).map((segment) => segment.trim()).filter(Boolean);
}

function withoutAssignments(words) {
    let rest = words;
    while (rest.length && /^[A-Za-z_][A-Za-z0-9_]*=/.test(rest[0])) rest = rest.slice(1);
    return rest;
}

export function listTests(root = repoRoot) {
    const phpAndPython = (file) => topLevel('tests')(file) && /\.php$|_test\.py$/.test(file);
    return [
        // Top-level PHP tests and the Python tests that end in _test.py.
        ...listFiles(root, 'tests', phpAndPython).map((file) => ({ file })),
        ...listFiles(root, 'frontend/tests', (file) => NODE_TEST.test(file)).map((file) => ({ file })),
        ...listFiles(root, 'frontend/scripts', (file) => NODE_TEST.test(file)).map((file) => ({ file })),
        ...listFiles(root, 'scripts', (file) => topLevel('scripts')(file) && NODE_TEST.test(file)).map((file) => ({ file })),
        ...listFiles(root, 'frontend/e2e/tests', (file) => NODE_TEST.test(file)).map((file) => ({ file })),
        ...listFiles(root, `${CALENDAR}/tests`, (file) => NODE_TEST.test(file)).map((file) => ({ file })),
        ...listFiles(root, 'socket-server/test', (file) => NODE_TEST.test(file)).map((file) => ({ file })),
    ];
}

export function checkTestCoverage({ root = repoRoot, notRun = NOT_RUN, skips = SKIPS } = {}) {
    const tests = listTests(root);
    const universe = new Set(tests.map((test) => test.file));
    const reached = new Set();
    const visited = new Set();
    const problems = [];
    const packages = new Map();

    const packageScripts = (dir) => {
        if (!packages.has(dir)) {
            const text = readOr(root, path.posix.join(dir, 'package.json'));
            packages.set(dir, text ? (JSON.parse(text).scripts ?? {}) : undefined);
        }
        return packages.get(dir);
    };

    const reach = (file, label) => {
        if (universe.has(file)) reached.add(file);
        else if (TEST_PATH.test(file) && !existsSync(path.join(root, file))) {
            problems.push(`${label} runs ${file}, which does not exist`);
        }
    };

    const visitCommand = (words, dir, label) => {
        const [command, ...rest] = words;
        for (const word of rest) {
            if (!word.startsWith('-') && PATH_WORD.test(word)) {
                reach(path.posix.normalize(path.posix.join(dir, word)), label);
            }
        }
        if (command === 'npm') {
            let packageDir = dir;
            let parts = rest;
            if (parts[0] === '--prefix' && parts[1]) {
                packageDir = path.posix.normalize(path.posix.join(dir, parts[1]));
                parts = parts.slice(2);
            }
            if (parts[0] === 'run' && parts[1]) visitScript(packageDir, parts[1], label);
            else if (parts[0] === 'test' || parts[0] === 't') visitScript(packageDir, 'test', label);
            return;
        }
        if (command === 'node') {
            const suite = rest.findIndex((word) => /(?:^|\/)run-suite\.mjs$/.test(word));
            if (suite >= 0) {
                const suitePath = path.posix.normalize(path.posix.join(dir, rest[suite]));
                const packageDir = path.posix.dirname(path.posix.dirname(suitePath));
                for (const name of rest.slice(suite + 1)) {
                    if (!name.startsWith('-')) visitScript(packageDir, name, label);
                }
            }
            return;
        }
        if (command === 'playwright' || (command === 'npx' && rest[0] === 'playwright')) {
            const parts = command === 'npx' ? rest.slice(1) : rest;
            if (parts[0] !== 'test') return;
            const at = parts.indexOf('--config');
            const config = at >= 0 ? parts[at + 1] : undefined;
            const configFile = path.posix.normalize(path.posix.join(dir, config ?? 'playwright.config.ts'));
            const named = parts.filter((word) => /\.spec\.ts$/.test(word));
            const specs = named.length
                ? named.map((word) => path.posix.normalize(path.posix.join(dir, word)))
                : playwrightSpecs(root, configFile);
            for (const spec of specs) reach(spec, label);
        }
    };

    const visitText = (text, dir, label) => {
        let current = dir;
        for (const segment of segmentsOf(text)) {
            const words = withoutAssignments(segment.split(/\s+/).map(unquote));
            if (words[0] === 'cd' && words[1]) {
                current = path.posix.normalize(path.posix.join(current, words[1]));
            } else if (words.length) {
                visitCommand(words, current, label);
            }
        }
    };

    const visitScript = (dir, name, label) => {
        const key = `${dir}\0${name}`;
        if (visited.has(key)) return;
        visited.add(key);
        const scripts = packageScripts(dir);
        if (scripts?.[name] === undefined) {
            problems.push(`${label} runs "${name}" in ${dir}, but that package has no such script`);
            return;
        }
        visitText(scripts[name], dir, `${dir}/package.json script "${name}"`);
    };

    for (const job of readWorkflowJobs(readOr(root, WORKFLOW))) {
        for (const step of job.steps) {
            if (!step.run) continue;
            const dir = step.workingDirectory ?? job.defaultsWorkingDirectory ?? '.';
            visitText(step.run, dir, `${WORKFLOW} job ${job.key} step "${step.name}"`);
        }
    }

    for (const { file } of tests) {
        const listed = notRun.has(file);
        if (reached.has(file)) {
            if (listed) problems.push(`${file}: a step runs it, so its not-run entry is stale`);
        } else if (!listed) {
            problems.push(`${file}: no step runs it, and it is not listed as not run`);
        }
        const sites = skipSites(file, readOr(root, file));
        const allowed = skips.get(file);
        if (sites > 0 && !allowed) {
            problems.push(`${file}: skips ${sites} time(s) without a listed reason`);
        } else if (allowed && allowed.sites !== sites) {
            problems.push(`${file}: has ${sites} skip site(s), the list says ${allowed.sites}`);
        }
    }
    for (const file of [...notRun.keys(), ...skips.keys()]) {
        if (!universe.has(file) && !existsSync(path.join(root, file))) {
            problems.push(`${file}: listed, but the file does not exist`);
        }
    }
    const scriptsReached = [...visited].map((key) => key.replace('\0', ':'));
    return { tests, problems, reached, scriptsReached };
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    const { tests, problems, reached } = checkTestCoverage();
    if (problems.length) {
        console.error(`Test coverage: ${problems.length} problem(s) in ${tests.length} test files:`);
        for (const problem of problems) console.error(`  ${problem}`);
        process.exitCode = 1;
    } else {
        console.log(
            `Test coverage: ${reached.size} of ${tests.length} test files run by a workflow step; the rest are listed with a reason.`,
        );
    }
}
