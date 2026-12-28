import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';

import {
    checkManifests,
    DOCUMENT_PAGES,
    findBrokenMarkdownLinks,
    findMissingScriptPaths,
    findMissingWorkflowPaths,
    isKnownLarge,
    makeExcludePredicate,
    NO_EXEMPTION,
    parseAllowlist,
    parseExcludeRules,
    rewriteCoverageList,
    rewritePackageJson,
    rewriteWorkflow,
    scanText,
    sourcePathOf,
} from '../scripts/public-tree/export.mjs';

// Detection fixtures for the public-tree checker. This file names the forbidden
// patterns on purpose; scripts/public-tree/allowlist.txt exempts it from the checks.
const HEX_LITERAL = '0123456789abcdef'.repeat(3);
const exclude = (text) => makeExcludePredicate(parseExcludeRules(text));

test('a later exclude rule wins, and a ! rule puts a path back', () => {
    const isExcluded = exclude('docs/**\n!docs/INSTALL.md\nops/tool.php\nops/**\n!ops/tool.php\n');
    assert.equal(isExcluded('docs/audit-evidence/run.json'), true);
    assert.equal(isExcluded('docs/INSTALL.md'), false);
    assert.equal(isExcluded('frontend/docs/notes.md'), false, 'a root pattern does not match a nested folder');
    assert.equal(isExcluded('ops/tool.php'), false);
    assert.equal(isExcluded('ops/deploy.ps1'), true);
});

test('a script path resolves from the directory its command runs in', () => {
    assert.equal(sourcePathOf('frontend', '../tests/a_test.php'), 'tests/a_test.php');
    assert.equal(sourcePathOf('frontend', 'scripts/run-suite.mjs'), 'frontend/scripts/run-suite.mjs');
    assert.equal(sourcePathOf('.', '--configuration=tools/php-quality/phpstan.neon'), 'tools/php-quality/phpstan.neon');
    assert.equal(sourcePathOf('.', '../outside.php'), null, 'a path that leaves the tree is not a tree path');
    assert.equal(sourcePathOf('.', 'frontend/node_modules/.bin/eslint'), null, 'installed tools are not committed');
    assert.equal(sourcePathOf('.', 'tools/php-quality/vendor/bin/phpstan'), null, 'installed tools are not committed');
    assert.equal(sourcePathOf('.', 'actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1'), null);
    assert.equal(sourcePathOf('.', 'https://example.org/archive.phar'), null);
    assert.equal(sourcePathOf('.', '$RUNNER_TEMP/tool.phar'), null);
});

test('a package script loses excluded paths, and the scripts left with nothing', () => {
    const pkg = {
        scripts: {
            test: 'npm run test:a && npm run test:b',
            'test:a': 'node --test ../tests/kept.test.mjs && php ../tests/excluded_test.php',
            'test:b': 'php ../tests/excluded_only_test.php',
        },
    };
    const rewritten = rewritePackageJson(pkg, 'frontend', exclude('tests/excluded_*\n'));
    assert.equal(rewritten.scripts['test:a'], 'node --test ../tests/kept.test.mjs');
    assert.equal('test:b' in rewritten.scripts, false);
    assert.equal(rewritten.scripts.test, 'npm run test:a', 'a call to a removed script goes too');
});

test('a package script that changes directory is checked from that directory', () => {
    const scripts = { lint: 'cd .. && node scripts/i18n.mjs' };
    const present = (rel) => rel === 'scripts/i18n.mjs';
    assert.deepEqual(findMissingScriptPaths({ scripts }, 'frontend', present, 'frontend/package.json'), []);
    const missing = findMissingScriptPaths({ scripts }, 'frontend', () => false, 'frontend/package.json');
    assert.equal(missing.length, 1);
    assert.match(missing[0].kind, /names missing path scripts\/i18n\.mjs/);
});

test('a workflow step that names an excluded path leaves the workflow, and only its own lines', () => {
    const workflow = [
        'jobs:',
        '  php:',
        '    steps:',
        '      - name: Keep',
        '        if: ${{ !cancelled() }}',
        '        run: php tests/kept_test.php',
        '      - name: Drop the only command',
        '        run: php tests/excluded_test.php',
        '      - name: Drop one line',
        '        run: |',
        '          php tests/kept_test.php',
        '          php tests/excluded_test.php',
        '      - name: Keep the step',
        '        run: |',
        '          php tests/excluded_test.php',
        '          php tests/kept_test.php',
        '',
    ].join('\n');
    const out = rewriteWorkflow(workflow, exclude('tests/excluded_*\n'));
    assert.match(out, /name: Keep\n/);
    assert.doesNotMatch(out, /Drop the only command/);
    assert.match(out, /name: Drop one line\n {8}run: \|\n {10}php tests\/kept_test\.php\n/);
    assert.match(out, /name: Keep the step\n {8}run: \|\n {10}php tests\/kept_test\.php/);
    assert.doesNotMatch(out, /excluded/);
});

test('a workflow step that names a missing file fails, and matrix or installed paths do not', () => {
    const workflow = [
        'jobs:',
        '  php:',
        '    defaults:',
        '      run:',
        '        working-directory: frontend',
        '    steps:',
        '      - name: Good',
        '        run: node ../scripts/present.mjs',
        '      - name: Bad',
        '        run: php tests/missing_test.php',
        '      - name: Matrix',
        '        run: echo ${{ matrix.php }}',
        '      - name: Installed',
        '        run: tools/php-quality/vendor/bin/phpstan analyse',
        '',
    ].join('\n');
    const failures = findMissingWorkflowPaths(workflow, '.github/workflows/quality.yml', (rel) => rel === 'scripts/present.mjs');
    assert.deepEqual(failures.map((failure) => failure.lines), [[10]]);
    assert.match(failures[0].kind, /tests\/missing_test\.php/);
});

test('a home path, a personal address or a long literal fails, and a reserved address passes', () => {
    assert.equal(scanText('README.txt', 'See /home/someone/site')[0].kind, '/home/ path');
    assert.equal(scanText('notes.txt', 'Write to someone@gmail.com')[0].kind, 'email address');
    assert.deepEqual(scanText('notes.txt', 'Write to someone@example.org'), []);
    assert.equal(scanText('src/x.js', `const key = '${ HEX_LITERAL }';`)[0].kind, 'long hexadecimal literal');
    assert.deepEqual(scanText('frontend/package-lock.json', `"integrity": "${ HEX_LITERAL }"`), [], 'lock files are exempt');
});

test('a very long line is scanned in linear time', () => {
    const line = `${ 'a'.repeat(1024 * 1024) }@${ 'b'.repeat(1024 * 1024) };${ 'Z9'.repeat(512 * 1024) }`;
    const started = Date.now();
    scanText('dist/minified.js', line);
    assert.ok(Date.now() - started < 5000, 'a long line must not make the checks quadratic');
});

test('an exemption applies to the check it names only', () => {
    const exempt = { all: false, ids: new Set(['secret']) };
    assert.deepEqual(scanText('tests/x.php', `$d = '${ HEX_LITERAL }';`, exempt), []);
    assert.equal(scanText('tests/x.php', 'See /home/someone', exempt)[0].kind, '/home/ path');
    assert.deepEqual(scanText('tests/x.php', 'anything', { all: true, ids: new Set() }), []);
    assert.deepEqual(scanText('tests/x.php', 'anything', NO_EXEMPTION), []);
});

test('a coverage list drops the entries that name excluded tests and keeps the rest', () => {
    const guard = [
        'const NOT_RUN = new Map([',
        "    ['tests/kept_manual_test.php', 'Run by hand.'],",
        "    ['tests/excluded_manual_test.php', 'Run by hand against a server.'],",
        ']);',
        '',
    ].join('\n');
    const out = rewriteCoverageList(guard, exclude('tests/excluded_*\n'));
    assert.doesNotMatch(out, /excluded_manual/);
    assert.match(out, /\['tests\/kept_manual_test\.php'/);
    assert.equal(out.endsWith(']);\n'), true, 'the array still closes');
});

test('large files pass only when they are known assets', () => {
    assert.equal(isKnownLarge('wp-content/plugins/iarf-network/languages/iarf-network-pl_PL.po'), true);
    assert.equal(isKnownLarge('frontend/package-lock.json'), true);
    assert.equal(isKnownLarge('tests/big-fixture.json'), false);
});

test('an allow-list line needs a check id and a path', () => {
    const allow = parseAllowlist('!scripts/public-tree/**  # the checker\nsecret tests/fixtures/**  # digests\n');
    assert.deepEqual(allow.fullyExempt, ['scripts/public-tree/**']);
    assert.deepEqual(allow.idExempt, [{ id: 'secret', pattern: 'tests/fixtures/**' }]);
    assert.throws(() => parseAllowlist('secret\n'), /needs a check id and a path pattern/);
});

test('each handbook page the export names is kept by exclude.txt', () => {
    const isExcluded = exclude(readFileSync(new URL('../scripts/public-tree/exclude.txt', import.meta.url), 'utf8'));
    for (const page of DOCUMENT_PAGES) {
        assert.equal(isExcluded(page), false, `${ page } is a handbook page, but exclude.txt leaves it out`);
    }
});

test('a relative link in a page must lead to the export, and a link to a heading must name one', () => {
    const tree = ['README.md', 'assets/p.png', 'assets/q.png', 'docs/INSTALL.md', 'docs/PAGE.md'];
    const exists = (rel) => tree.includes(rel) || tree.some((file) => file.startsWith(`${ rel }/`));
    const tick = '`';
    const page = [
        '# Title',
        '## What still names IARF',
        '## What still names IARF',
        '[install](INSTALL.md), [folder](../assets/), [root](/README.md) and [up](../README.md) lead to the export.',
        '[missing](MISSING.md) and [escape](../../outside.md) do not.',
        '[same](#what-still-names-iarf), [second](#what-still-names-iarf-1) and [third](#what-still-names-iarf-2).',
        '[case](#What-still-names-IARF) is a different anchor.',
        '![picture](../assets/p.png) <img src="../assets/q.png" alt=""> <img src="../assets/gone.png" alt="">',
        '[site](https://example.org/a), [mail](mailto:team@example.org) and [proto](//example.org/a) are not local.',
        `Code ${ tick }[inline](MISSING.md)${ tick } is text.`,
        tick.repeat(3),
        '[block](MISSING.md)',
        tick.repeat(3),
        '[ref]: REFERENCE.md',
        `## The ${ tick }wp iarf-network${ tick } command`,
        '[command](#the-wp-iarf-network-command)',
        '',
    ].join('\n');
    const failures = findBrokenMarkdownLinks(page, 'docs/PAGE.md', exists);
    assert.deepEqual(failures.map((failure) => [failure.lines, failure.kind]), [
        [[5], 'link to MISSING.md, which the export does not hold'],
        [[5], 'link to ../../outside.md, which the export does not hold'],
        [[6], 'link to #what-still-names-iarf-2, which is no heading of this page'],
        [[7], 'link to #What-still-names-IARF, which is no heading of this page'],
        [[8], 'link to ../assets/gone.png, which the export does not hold'],
        [[14], 'link to REFERENCE.md, which the export does not hold'],
    ]);
    assert.ok(failures.every((failure) => failure.path === 'docs/PAGE.md'));
});

test('the export check reads each Markdown page and reports its broken links', async () => {
    const dir = await mkdtemp(path.join(os.tmpdir(), 'public-tree-links-'));
    try {
        await mkdir(path.join(dir, 'docs'), { recursive: true });
        await writeFile(path.join(dir, 'docs', 'INSTALL.md'), '# Install\n');
        await writeFile(path.join(dir, 'README.md'), 'See [install](docs/INSTALL.md) and [gone](docs/GONE.md).\n');
        const failures = await checkManifests(dir, ['README.md', 'docs/INSTALL.md']);
        assert.deepEqual(failures.map((failure) => [failure.path, failure.lines]), [['README.md', [1]]]);
    } finally {
        await rm(dir, { recursive: true, force: true });
    }
});
