import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// A choice list is drawn as tiles, a search box or a dropdown, and never as the browser's
// multi-select box. Its question and help must show whichever control it gets.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement, useState } from 'react';
import { createRoot } from 'react-dom/client';
import SchemaField from './src/features/directory/fields/SchemaField';
const options = (count, prefix) =>
    Array.from({ length: count }, (_, index) => ({ value: prefix + index, label: prefix + ' ' + index }));
const field = (overrides) => ({
    kind: 'profile',
    value_kind: 'multi_choice',
    help: '',
    required: false,
    native_required: false,
    when: null,
    required_when: null,
    widget: 'auto',
    choices: [],
    constraints: {},
    ...overrides,
    key: overrides.id,
});
const fields = [
    field({ id: 'interests', label: 'Interests', help: 'Pick everything that applies to you.', choices: options(30, 'Topic') }),
    field({ id: 'regions', label: 'Regions', help: 'Where you work.', widget: 'tiles', choices: options(41, 'Region') }),
    field({ id: 'languages', label: 'Languages', help: 'The ones you speak.', choices: options(6, 'Language') }),
];
function Harness() {
    const [values, setValues] = useState({});
    window.fixture = values;
    return createElement(
        'div',
        null,
        fields.map((item) =>
            createElement(SchemaField, {
                key: item.id,
                field: item,
                value: values[item.id],
                onChange: (value) => setValues((current) => ({ ...current, [item.id]: value })),
            }),
        ),
    );
}
createRoot(document.getElementById('root')).render(createElement(Harness));
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-schema-choices-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'schema-choices-entry.ts',
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open() {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    await page.goto(origin);
    await page.locator('[data-field-id="languages"]').waitFor();
    return { context, page };
}

test('a long multiple choice list is searchable, and keeps its question and help', async () => {
    const { context, page } = await open();
    try {
        assert.equal(await page.locator('select[multiple]').count(), 0);
        const interests = page.locator('[data-field-id="interests"]');
        await interests.getByRole('combobox', { name: 'Interests' }).waitFor();
        assert.match(await interests.innerText(), /Pick everything that applies to you\./);
    } finally {
        await context.close();
    }
});

test('a list too long for tiles still shows its question and help beside the search box', async () => {
    const { context, page } = await open();
    try {
        const regions = page.locator('[data-field-id="regions"]');
        await regions.getByRole('combobox', { name: 'Regions' }).waitFor();
        assert.match(await regions.innerText(), /Where you work\./);
    } finally {
        await context.close();
    }
});

test('a short multiple choice list is drawn as tiles under its question', async () => {
    const { context, page } = await open();
    try {
        const languages = page.locator('[data-field-id="languages"]');
        await languages.getByText('Languages', { exact: true }).waitFor();
        assert.match(await languages.innerText(), /The ones you speak\./);
        assert.equal(await languages.getByRole('combobox').count(), 0);
        assert.equal(await languages.getByRole('checkbox').count(), 6);
    } finally {
        await context.close();
    }
});
