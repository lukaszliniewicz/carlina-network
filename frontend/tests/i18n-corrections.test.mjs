import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
    existsSync,
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    symlinkSync,
    writeFileSync,
} from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const fixtures = fileURLToPath(new URL('./fixtures/i18n-corrections/', import.meta.url));
const script = fileURLToPath(new URL('../../scripts/i18n.mjs', import.meta.url));
const frontendRoot = fileURLToPath(new URL('..', import.meta.url));
const wpCli = join(
    process.env.XDG_DATA_HOME || join(homedir(), '.local', 'share'),
    'iarf-tools',
    'wp-cli-2.12.0.phar',
);

function runI18n(args, folder) {
    const { INIT_CWD, ...environment } = process.env;
    return spawnSync(
        process.execPath,
        [script, ...args, '--config', join(folder, 'i18n.config.json'), '--wp-cli', wpCli],
        { cwd: folder, encoding: 'utf8', env: environment },
    );
}

// The fixture catalogue holds a fuzzy entry so that the refusal tests have one to aim
// at. msgcmp refuses fuzzy entries, so the run that must go on to compile uses the same
// catalogue without that entry (and without its call in the source below).
const withoutEntry = (text, msgid) =>
    `${text
        .replace(/\n+$/, '')
        .split(/\n[ \t]*\n/)
        .filter((block) => !block.includes(`msgid "${msgid}"`))
        .join('\n\n')}\n`;
const withoutFuzzyEntry = (text) => withoutEntry(text, '%d change');

const fixtureSource = `const access = __('Access until', 'iarf-network');
/* translators: %s: a name. */
const hello = __('Hello %s', 'iarf-network');
const save = __('Save', 'iarf-network');
const cancel = __('Cancel', 'iarf-network');
const fresh = __('New', 'iarf-network');
const comments = _nx('%d comment', '%d comments', count, 'comments', 'iarf-network');
const members = _n('%d member', '%d members', count, 'iarf-network');
export { access, hello, save, cancel, fresh, comments, members };
`;

function catalogueFolder({ fuzzyEntry = true, source = null } = {}) {
    const folder = mkdtempSync(join(tmpdir(), 'iarf-i18n-corrections-'));
    mkdirSync(join(folder, 'languages'));
    mkdirSync(join(folder, 'src'));
    // Compile also writes the catalogue index, whose version comes from
    // the plugin header.
    mkdirSync(join(folder, 'wp-content', 'plugins', 'iarf-network'), { recursive: true });
    writeFileSync(
        join(folder, 'wp-content', 'plugins', 'iarf-network', 'iarf-network.php'),
        '<?php\n/**\n * Version: 0.0.0-test\n */\n',
    );
    writeFileSync(
        join(folder, 'i18n.config.json'),
        `${JSON.stringify(
            {
                version: 1,
                domain: 'iarf-network',
                sourceRoots: ['src'],
                exclude: [],
                languages: 'languages',
                handles: ['iarf-network-fixture'],
                typedProjection: true,
            },
            null,
            4,
        )}\n`,
    );
    for (const name of ['iarf-network.pot', 'iarf-network-pl_PL.po']) {
        const text = readFileSync(join(fixtures, 'catalogue', name), 'utf8');
        writeFileSync(join(folder, 'languages', name), fuzzyEntry ? text : withoutFuzzyEntry(text));
    }
    if (source !== null) {
        writeFileSync(join(folder, 'src', 'fixture.js'), source);
        writeFileSync(join(folder, 'package.json'), '{"name": "iarf-i18n-fixture"}\n');
        symlinkSync(join(frontendRoot, 'node_modules'), join(folder, 'node_modules'), 'dir');
    }
    return folder;
}

const fixtureJson = (path) => JSON.parse(readFileSync(join(fixtures, path), 'utf8'));

// A second locale beside the Polish fixture, holding the same wording with a German
// plural header and two plural forms, so multi-file runs can be exercised.
function addGermanCatalogue(folder) {
    const polish = readFileSync(join(fixtures, 'catalogue', 'iarf-network-pl_PL.po'), 'utf8');
    const german = polish
        .replace('"Language: pl_PL\\n"', '"Language: de_DE\\n"')
        .replace(
            'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<12 || n%100>14) ? 1 : 2)',
            'nplurals=2; plural=(n != 1)',
        )
        .split('\n')
        .filter((line) => !line.startsWith('msgstr[2]'))
        .join('\n');
    writeFileSync(join(folder, 'languages', 'iarf-network-de_DE.po'), german);
}

function jsonFolder(files) {
    const folder = mkdtempSync(join(tmpdir(), 'iarf-i18n-input-'));
    for (const [name, data] of Object.entries(files))
        writeFileSync(
            join(folder, name),
            typeof data === 'string' ? data : `${JSON.stringify(data, null, 4)}\n`,
        );
    return folder;
}

const languagePaths = (folder) => [
    join(folder, 'languages', 'iarf-network-de_DE.po'),
    join(folder, 'languages', 'iarf-network-pl_PL.po'),
];

test('i18n:merge --corrections applies the valid fixture, and check and compile pass', (t) => {
    if (!existsSync(wpCli) || !existsSync(join(frontendRoot, 'node_modules', 'typescript'))) {
        t.skip('the pinned WP-CLI or the frontend toolchain is not installed');
        return;
    }
    const folder = catalogueFolder({ fuzzyEntry: false, source: fixtureSource });
    try {
        const poPath = join(folder, 'languages', 'iarf-network-pl_PL.po');
        const before = readFileSync(poPath, 'utf8');
        const merged = runI18n(['merge', '--corrections', join(fixtures, 'valid')], folder);
        assert.equal(merged.status, 0, merged.stderr);
        assert.match(merged.stdout, /pl_PL: 2 corrected, 0 unchanged; 1 untranslated left/);
        const after = readFileSync(poPath, 'utf8');
        const beforeLines = before.split('\n');
        const afterLines = after.split('\n');
        assert.equal(afterLines.length, beforeLines.length, 'no entry was added or removed');
        const changed = beforeLines
            .map((line, index) => [line, afterLines[index]])
            .filter(([oldLine, newLine]) => oldLine !== newLine);
        assert.deepEqual(changed, [
            ['msgstr "Dostęp do"', 'msgstr "Dostęp ważny do"'],
            ['msgstr[2] "%d komentarzy"', 'msgstr[2] "%d komentarzy w wątku"'],
        ]);
        const checked = runI18n(['check'], folder);
        assert.equal(checked.status, 0, checked.stderr);
        const compiled = runI18n(['compile'], folder);
        assert.equal(compiled.status, 0, compiled.stderr);
        assert.ok(existsSync(join(folder, 'languages', 'iarf-network-pl_PL.mo')));
        const jed = JSON.parse(
            readFileSync(
                join(folder, 'languages', 'iarf-network-pl_PL-iarf-network-fixture.json'),
                'utf8',
            ),
        );
        const messages = jed.locale_data.messages;
        assert.deepEqual(messages['Access until'], ['Dostęp ważny do']);
        assert.equal(messages['comments\u0004%d comment'][2], '%d komentarzy w wątku');
        const index = JSON.parse(
            readFileSync(
                join(folder, 'languages', 'iarf-network-pl_PL.catalogue-index.json'),
                'utf8',
            ),
        );
        assert.equal(index.version, '0.0.0-test');
        assert.ok(index.entries.some((entry) => entry.msgstr === 'Dostęp ważny do'));
    } finally {
        rmSync(folder, { recursive: true, force: true });
    }
});

test('i18n:merge --corrections writes nothing when a corrections file is faulty', (t) => {
    if (!existsSync(wpCli)) {
        t.skip('the pinned WP-CLI is not installed');
        return;
    }
    const cases = [
        ['format', /format must be "iarf-catalogue-corrections\/1"/],
        ['product', /product must be "iarf-network"/],
        ['locale', /locale must be "pl_PL" \(from the file name\)/],
        ['entries', /expect differs from the current translation/],
    ];
    for (const [folderName, pattern] of cases) {
        const folder = catalogueFolder();
        try {
            const paths = [
                join(folder, 'languages', 'iarf-network.pot'),
                join(folder, 'languages', 'iarf-network-pl_PL.po'),
            ];
            const before = paths.map((path) => readFileSync(path));
            const run = runI18n(
                ['merge', '--corrections', join(fixtures, 'invalid', folderName)],
                folder,
            );
            assert.notEqual(run.status, 0, folderName);
            assert.match(run.stderr, /nothing written/, folderName);
            assert.match(run.stderr, pattern, folderName);
            paths.forEach((path, index) =>
                assert.ok(readFileSync(path).equals(before[index]), folderName),
            );
        } finally {
            rmSync(folder, { recursive: true, force: true });
        }
    }
});

test('i18n:merge --corrections refuses a language file out of step with the template', (t) => {
    if (!existsSync(wpCli)) {
        t.skip('the pinned WP-CLI is not installed');
        return;
    }
    const folder = catalogueFolder();
    try {
        const poPath = join(folder, 'languages', 'iarf-network-pl_PL.po');
        // The template still has the Save entry; the language file no longer does, so
        // syncing it would add an entry beside the corrections.
        writeFileSync(poPath, withoutEntry(readFileSync(poPath, 'utf8'), 'Save'));
        const paths = [join(folder, 'languages', 'iarf-network.pot'), poPath];
        const before = paths.map((path) => readFileSync(path));
        const run = runI18n(['merge', '--corrections', join(fixtures, 'valid')], folder);
        assert.notEqual(run.status, 0);
        assert.match(
            run.stderr,
            /language file out of step with the template; run npm run i18n:update first: pl_PL/,
        );
        paths.forEach((path, index) => assert.ok(readFileSync(path).equals(before[index])));
    } finally {
        rmSync(folder, { recursive: true, force: true });
    }
});

test('i18n:merge names a corrections file that is not valid JSON', (t) => {
    if (!existsSync(wpCli)) {
        t.skip('the pinned WP-CLI is not installed');
        return;
    }
    const folder = catalogueFolder();
    const input = jsonFolder({ 'pl_PL.json': '{ not json\n' });
    try {
        const paths = [
            join(folder, 'languages', 'iarf-network.pot'),
            join(folder, 'languages', 'iarf-network-pl_PL.po'),
        ];
        const before = paths.map((path) => readFileSync(path));
        const run = runI18n(['merge', '--corrections', input], folder);
        assert.notEqual(run.status, 0);
        assert.match(run.stderr, /pl_PL\.json: invalid JSON/);
        paths.forEach((path, index) => assert.ok(readFileSync(path).equals(before[index])));
    } finally {
        rmSync(folder, { recursive: true, force: true });
        rmSync(input, { recursive: true, force: true });
    }
});

// The write step stages every file beside its real one before renaming any of them
// over. Occupying the second locale's staged path with a directory makes its staging
// copy fail after the first locale has staged successfully; the first real file must
// still be untouched, and its staged copy must be cleaned up.
function stagingFailure(mode) {
    const folder = catalogueFolder();
    addGermanCatalogue(folder);
    const polish = fixtureJson('valid/pl_PL.json');
    let input;
    if (mode === 'corrections') {
        const german = JSON.parse(JSON.stringify(polish));
        german.locale = 'de_DE';
        german.corrections[1].expect = german.corrections[1].expect.slice(0, 2);
        german.corrections[1].replace = ['%d komentarz', '%d komentarze w wątku'];
        input = jsonFolder({ 'de_DE.json': german, 'pl_PL.json': polish });
    } else {
        input = jsonFolder({
            'de_DE.json': { locale: 'de_DE', translations: { '18fdd549b2': 'Neu' } },
            'pl_PL.json': { locale: 'pl_PL', translations: { '18fdd549b2': 'Nowy' } },
        });
    }
    try {
        mkdirSync(join(folder, 'languages', '.iarf-i18n-merge-iarf-network-pl_PL.po'));
        const paths = languagePaths(folder);
        const before = paths.map((path) => readFileSync(path));
        const run = runI18n(
            ['merge', mode === 'corrections' ? '--corrections' : '--translations', input],
            folder,
        );
        assert.notEqual(run.status, 0, mode);
        assert.match(run.stderr, /EISDIR/, mode);
        paths.forEach((path, index) =>
            assert.ok(readFileSync(path).equals(before[index]), `${mode}: ${path} unchanged`),
        );
        assert.equal(
            existsSync(join(folder, 'languages', '.iarf-i18n-merge-iarf-network-de_DE.po')),
            false,
            `${mode}: staged copy of the first locale is cleaned up`,
        );
    } finally {
        rmSync(folder, { recursive: true, force: true });
        rmSync(input, { recursive: true, force: true });
    }
}

test('i18n:merge --corrections writes nothing when staging a later file fails', (t) => {
    if (!existsSync(wpCli)) {
        t.skip('the pinned WP-CLI is not installed');
        return;
    }
    stagingFailure('corrections');
});

test('i18n:merge --translations writes nothing when staging a later file fails', (t) => {
    if (!existsSync(wpCli)) {
        t.skip('the pinned WP-CLI is not installed');
        return;
    }
    stagingFailure('translations');
});

test('i18n:merge requires exactly one of --translations and --corrections', () => {
    const { INIT_CWD, ...environment } = process.env;
    const run = (args) =>
        spawnSync(process.execPath, [script, 'merge', '--config', 'i18n.config.json', ...args], {
            cwd: frontendRoot,
            encoding: 'utf8',
            env: environment,
        });
    const both = run(['--translations', 'x', '--corrections', 'y']);
    assert.notEqual(both.status, 0);
    assert.match(
        both.stderr,
        /--translations and --corrections are mutually exclusive; pass only one of them/,
    );
    const neither = run([]);
    assert.notEqual(neither.status, 0);
    assert.match(neither.stderr, /one of --translations or --corrections is required/);
});
