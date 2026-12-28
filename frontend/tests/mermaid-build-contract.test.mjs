import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const dist = path.join(root, 'dist');
const manifest = JSON.parse(fs.readFileSync(path.join(dist, '.vite', 'manifest.json'), 'utf8'));

const staticDependencyKeys = (entryKey) => {
    const found = new Set();
    const visit = (key) => {
        if (!key || found.has(key)) return;
        found.add(key);
        for (const imported of manifest[key]?.imports || []) visit(imported);
    };
    visit(entryKey);
    return found;
};

test('Mermaid stays outside the initial application shell and PWA precache', () => {
    const mermaidEntry = Object.values(manifest).find((entry) =>
        /assets\/mermaid\.core-[^/]+\.js$/.test(entry.file),
    );
    assert.ok(mermaidEntry, 'a separate Mermaid core chunk was not emitted');
    assert.equal(mermaidEntry.isDynamicEntry, true, 'Mermaid core is not a dynamic entry');

    const initialFiles = [...staticDependencyKeys('index.html')]
        .map((key) => manifest[key]?.file)
        .filter(Boolean);
    assert.ok(
        !initialFiles.some((file) => file === mermaidEntry.file),
        'the initial app imports Mermaid',
    );

    const html = fs.readFileSync(path.join(dist, 'index.html'), 'utf8');
    assert.ok(!html.includes(mermaidEntry.file), 'index.html preloads Mermaid');

    const serviceWorker = fs.readFileSync(path.join(dist, 'sw.js'), 'utf8');
    assert.ok(!serviceWorker.includes(mermaidEntry.file), 'the PWA app shell precaches Mermaid');

    const mermaidChunk = fs.statSync(path.join(dist, mermaidEntry.file));
    assert.ok(
        mermaidChunk.size < 800_000,
        'Mermaid core unexpectedly collapsed all diagram grammars into one chunk',
    );
});

test('the build carries no diagram layout the app cannot use: ELK and cose-bilkent are left out', () => {
    const assets = path.join(dist, 'assets');
    const scripts = fs
        .readdirSync(assets)
        .filter((name) => name.endsWith('.js'))
        .map((name) => ({ name, text: fs.readFileSync(path.join(assets, name), 'utf8') }));
    // The app sets the dagre layout and Mermaid's diagram config refuses to change it, so the
    // ELK renderer (about 1.5 MB of elkjs) and the cose-bilkent loader have no route to run.
    const removed = scripts
        .map(({ name }) => name)
        .filter((name) => /^(elk|cose-bilkent)-/.test(name));
    assert.deepEqual(removed, [], 'an ELK or cose-bilkent chunk is built');
    assert.ok(
        !scripts.some(({ text }) => text.includes('org.eclipse.elk')),
        'ELK source is in the build',
    );
    // The layout the app uses is still built, so the checks above look at the right output.
    assert.ok(
        scripts.some(({ name }) => /^dagre-/.test(name)),
        'the dagre layout is not in the build',
    );
});
