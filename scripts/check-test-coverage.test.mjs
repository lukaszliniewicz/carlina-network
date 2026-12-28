import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';

import { checkTestCoverage } from './check-test-coverage.mjs';

const CALENDAR = 'wp-content/plugins/iarf-network/inc/modules/events/calendar';
const WORKFLOW = '.github/workflows/quality.yml';
const none = new Map();

// Writes a small repository with the given files and returns its root.
function repository(t, files) {
    const root = mkdtempSync(path.join(os.tmpdir(), 'test-coverage-'));
    t.after(() => rmSync(root, { recursive: true, force: true }));
    for (const [file, text] of Object.entries(files)) {
        mkdirSync(path.join(root, path.dirname(file)), { recursive: true });
        writeFileSync(path.join(root, file), text);
    }
    return root;
}

// A workflow with one job per key. A job may name the folder its steps run in; each
// entry of `runs` is one step.
function workflow(jobs) {
    const body = Object.entries(jobs).map(([name, { dir, runs }]) => {
        const defaults = dir ? `    defaults:\n      run:\n        working-directory: ${dir}\n` : '';
        const steps = runs.map((run) => `      - run: ${run}\n`).join('');
        return `  ${name}:\n${defaults}    steps:\n${steps}`;
    });
    return `jobs:\n${body.join('')}`;
}

function problems(root, { notRun = none, skips = none } = {}) {
    return checkTestCoverage({ root, notRun, skips }).problems.sort();
}

test('a PHP test that no step runs is reported', (t) => {
    const root = repository(t, {
        'tests/orphan_test.php': '<?php\n',
        [WORKFLOW]: workflow({}),
    });
    assert.deepEqual(problems(root), [
        'tests/orphan_test.php: no step runs it, and it is not listed as not run',
    ]);
});

test('a PHP test and a Python test that steps run pass', (t) => {
    const root = repository(t, {
        'tests/named_test.php': '<?php\n',
        'tests/checked_test.py': 'print("ok")\n',
        [WORKFLOW]: workflow({
            php: { runs: ['php tests/named_test.php', 'python3 tests/checked_test.py'] },
        }),
    });
    assert.deepEqual(problems(root), []);
});

test('a frontend test is named by a script that a step reaches, and an unnamed one is reported', (t) => {
    const root = repository(t, {
        'frontend/tests/a.test.mjs': '',
        'frontend/tests/b.test.mjs': '',
        'frontend/package.json': JSON.stringify({
            scripts: { test: 'npm run test:a', 'test:a': 'node --test tests/a.test.mjs' },
        }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm test'] } }),
    });
    assert.deepEqual(problems(root), [
        'frontend/tests/b.test.mjs: no step runs it, and it is not listed as not run',
    ]);
});

test('a name followed by more of a path does not count as naming the file', (t) => {
    const root = repository(t, {
        'frontend/tests/a.test.mjs': '',
        'frontend/package.json': JSON.stringify({
            scripts: { test: 'node --test tests/a.test.mjs.bak' },
        }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm test'] } }),
    });
    assert.deepEqual(problems(root), [
        'frontend/tests/a.test.mjs: no step runs it, and it is not listed as not run',
    ]);
});

test('a file listed as not run needs no step, and a listed file that a step runs is stale', (t) => {
    const root = repository(t, {
        'tests/helper_fixture.php': '<?php\n',
        'tests/named_test.php': '<?php\n',
        [WORKFLOW]: workflow({ php: { runs: ['php tests/named_test.php'] } }),
    });
    const notRun = new Map([
        ['tests/helper_fixture.php', 'Fixture for another test.'],
        ['tests/named_test.php', 'An old reason.'],
    ]);
    assert.deepEqual(problems(root, { notRun }), [
        'tests/named_test.php: a step runs it, so its not-run entry is stale',
    ]);
});

test('a skip without a listed reason is reported, in PHP and Python', (t) => {
    const root = repository(t, {
        'tests/skipper_test.php': '<?php\necho "SKIP needs core\\n";\n',
        'tests/skipper_py_test.py': 'self.skipTest("no namespaces")\n',
        [WORKFLOW]: workflow({
            php: { runs: ['php tests/skipper_test.php', 'python3 tests/skipper_py_test.py'] },
        }),
    });
    assert.deepEqual(problems(root), [
        'tests/skipper_py_test.py: skips 1 time(s) without a listed reason',
        'tests/skipper_test.php: skips 1 time(s) without a listed reason',
    ]);
});

test('a listed skip passes when its count matches, and is reported when it does not', (t) => {
    const root = repository(t, {
        'tests/skipper_test.php': '<?php\necho "SKIP needs core\\n";\n',
        [WORKFLOW]: workflow({ php: { runs: ['php tests/skipper_test.php'] } }),
    });
    const matching = new Map([['tests/skipper_test.php', { sites: 1, reason: 'Needs core.' }]]);
    const changed = new Map([['tests/skipper_test.php', { sites: 2, reason: 'Needs core.' }]]);
    assert.deepEqual(problems(root, { skips: matching }), []);
    assert.deepEqual(problems(root, { skips: changed }), [
        'tests/skipper_test.php: has 1 skip site(s), the list says 2',
    ]);
});

test('Node skips count when they are calls or options, and a skip: string inside a value does not', (t) => {
    const root = repository(t, {
        'frontend/tests/option.test.mjs': "test('a', { skip: !process.env.X }, () => {});\n",
        'frontend/tests/call.test.mjs': "test('b', (t) => { t.skip('no dist'); });\n",
        'frontend/tests/literal.test.mjs': "const mode = 'skip:quiet';\n",
        'frontend/package.json': JSON.stringify({
            scripts: {
                'test:x': 'node --test tests/option.test.mjs tests/call.test.mjs tests/literal.test.mjs',
            },
        }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm run test:x'] } }),
    });
    assert.deepEqual(problems(root), [
        'frontend/tests/call.test.mjs: skips 1 time(s) without a listed reason',
        'frontend/tests/option.test.mjs: skips 1 time(s) without a listed reason',
    ]);
});

test('a listed skip in a file with no skip site is reported', (t) => {
    const root = repository(t, {
        'frontend/tests/literal.test.mjs': "const mode = 'skip:quiet';\n",
        'frontend/package.json': JSON.stringify({ scripts: { 'test:x': 'node --test tests/literal.test.mjs' } }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm run test:x'] } }),
    });
    const skips = new Map([['frontend/tests/literal.test.mjs', { sites: 1, reason: 'Stale.' }]]);
    assert.deepEqual(problems(root, { skips }), [
        'frontend/tests/literal.test.mjs: has 0 skip site(s), the list says 1',
    ]);
});

test('a listed file that does not exist is reported', (t) => {
    const root = repository(t, { [WORKFLOW]: workflow({}) });
    const notRun = new Map([['tests/gone_test.php', 'Removed.']]);
    assert.deepEqual(problems(root, { notRun }), ['tests/gone_test.php: listed, but the file does not exist']);
});

test('a Playwright spec is named only through a configuration that a step starts', (t) => {
    const files = {
        'frontend/e2e/playwright.config.ts': "export default { testDir: './tests' };\n",
        'frontend/e2e/tests/covered.spec.ts': "test('x', () => {});\n",
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm test'] } }),
    };
    const named = repository(t, {
        ...files,
        'frontend/package.json': JSON.stringify({
            scripts: { test: 'playwright test --config e2e/playwright.config.ts' },
        }),
    });
    assert.deepEqual(problems(named), []);

    const unnamed = repository(t, {
        ...files,
        'frontend/package.json': JSON.stringify({ scripts: { test: 'echo none' } }),
    });
    assert.deepEqual(problems(unnamed), [
        'frontend/e2e/tests/covered.spec.ts: no step runs it, and it is not listed as not run',
    ]);
});

test('socket and Calendar tests are named by their own package scripts that a step runs', (t) => {
    const root = repository(t, {
        'socket-server/package.json': JSON.stringify({ scripts: { test: 'node --test test/a.test.js' } }),
        'socket-server/test/a.test.js': '',
        'socket-server/test/b.test.js': '',
        [`${CALENDAR}/package.json`]: JSON.stringify({ scripts: { test: 'node --test tests/c.test.mjs' } }),
        [`${CALENDAR}/tests/c.test.mjs`]: '',
        [`${CALENDAR}/tests/d.test.mjs`]: '',
        [WORKFLOW]: workflow({
            socket: { dir: 'socket-server', runs: ['npm test'] },
            calendar: { dir: CALENDAR, runs: ['npm test'] },
        }),
    });
    assert.deepEqual(problems(root), [
        'socket-server/test/b.test.js: no step runs it, and it is not listed as not run',
        `${CALENDAR}/tests/d.test.mjs: no step runs it, and it is not listed as not run`,
    ]);
});

test('a script that names a test but that no step reaches fails', (t) => {
    const root = repository(t, {
        'frontend/tests/a.test.mjs': '',
        'frontend/tests/orphan.test.mjs': '',
        'frontend/package.json': JSON.stringify({
            scripts: {
                test: 'npm run test:a',
                'test:a': 'node --test tests/a.test.mjs',
                'test:orphan': 'node --test tests/orphan.test.mjs',
            },
        }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm test'] } }),
    });
    assert.deepEqual(problems(root), [
        'frontend/tests/orphan.test.mjs: no step runs it, and it is not listed as not run',
    ]);
});

test('a chain of three scripts that a step runs passes', (t) => {
    const root = repository(t, {
        'frontend/tests/deep.test.mjs': '',
        'frontend/package.json': JSON.stringify({
            scripts: {
                test: 'npm run test:outer',
                'test:outer': 'npm run test:inner',
                'test:inner': 'node --test tests/deep.test.mjs',
            },
        }),
        [WORKFLOW]: workflow({ frontend: { dir: 'frontend', runs: ['npm test'] } }),
    });
    assert.deepEqual(problems(root), []);
});

test('node scripts/run-suite.mjs reaches the scripts it names in its own package', (t) => {
    const root = repository(t, {
        'frontend/tests/a.test.mjs': '',
        'frontend/package.json': JSON.stringify({ scripts: { 'test:a': 'node --test tests/a.test.mjs' } }),
        [WORKFLOW]: workflow({
            frontend: { dir: 'frontend', runs: ['node scripts/run-suite.mjs test:a'] },
        }),
    });
    assert.deepEqual(problems(root), []);
});
