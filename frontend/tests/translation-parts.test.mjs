// Translation parts: a part loads once, resolves on load, and a missing or failed part warns once and resolves.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';

const FRONTEND = path.join(path.dirname(new URL(import.meta.url).pathname), '..');
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-parts-'));
const bundled = path.join(dir, 'translationParts.mjs');
await build({
    entryPoints: [path.join(FRONTEND, 'src/shared/i18n/translationParts.ts')],
    bundle: true,
    format: 'esm',
    platform: 'browser',
    outfile: bundled,
    logLevel: 'silent',
});
const { loadTranslationPart } = await import(`${bundled}?run=${Date.now()}`);

const appended = [];
const warnings = [];
globalThis.document = {
    createElement: () => ({}),
    head: { appendChild: (script) => appended.push(script) },
};
console.warn = (message) => warnings.push(message);
const setLocale = (translation_parts) => {
    globalThis.window = { IARF_Settings: { translation_parts } };
};

test('a part with a file loads once and resolves when the script has run', async () => {
    setLocale({ locale: 'pl_PL', urls: { groups: '/languages/groups.js' } });
    const first = loadTranslationPart('groups');
    const second = loadTranslationPart('groups');
    assert.equal(first, second);
    assert.equal(appended.length, 1);
    assert.equal(appended[0].src, '/languages/groups.js');
    let settled = false;
    first.then(() => (settled = true));
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(settled, false, 'the screen must wait for its messages');
    appended[0].onload();
    await first;
    assert.equal(warnings.length, 0);
});

test('a part with no file warns once in a non-English locale and still resolves', async () => {
    setLocale({ locale: 'hi_IN', urls: {} });
    await loadTranslationPart('lms');
    await loadTranslationPart('lms');
    assert.equal(warnings.length, 1);
    assert.match(warnings[0], /"lms"/);
});

test('a part whose file fails to load warns once and resolves', async () => {
    setLocale({ locale: 'ja', urls: { polls: '/languages/missing.js' } });
    const loading = loadTranslationPart('polls');
    appended.at(-1).onerror();
    await loading;
    assert.equal(warnings.length, 2);
    assert.match(warnings[1], /"polls"/);
});

test('English logs nothing when a part is absent', async () => {
    setLocale({ locale: 'en_US', urls: {} });
    await loadTranslationPart('directory');
    assert.equal(warnings.length, 2);
});

test.after(() => fs.rmSync(dir, { recursive: true, force: true }));
