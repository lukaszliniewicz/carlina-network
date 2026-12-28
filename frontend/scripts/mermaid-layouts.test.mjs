import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { trimMermaidLayouts } from './mermaid-layouts.mjs';

const frontend = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const registryDirectory = path.join(frontend, 'node_modules/mermaid/dist/chunks/mermaid.core');
const registryName = fs
    .readdirSync(registryDirectory)
    .find((name) =>
        fs
            .readFileSync(path.join(registryDirectory, name), 'utf8')
            .includes('var elkLayoutLoaders'),
    );
const registry = registryName
    ? fs.readFileSync(path.join(registryDirectory, registryName), 'utf8')
    : '';
const loadedLayoutChunks = (code) =>
    [...code.matchAll(/import\("\.\/(elk|cose-bilkent)-[^"]+"\)/g)].map((match) => match[1]);

test('the installed Mermaid registry is found', () => {
    assert.ok(registryName, 'no Mermaid chunk registers the ELK layouts');
});

test('the untrimmed registry still loads the ELK and cose-bilkent chunks', () => {
    assert.deepEqual(loadedLayoutChunks(registry).sort(), ['cose-bilkent', 'elk']);
});

test('the trimmed registry loads neither layout, keeps dagre and swimlane, and still parses', () => {
    const trimmed = trimMermaidLayouts(registry);
    assert.deepEqual(loadedLayoutChunks(trimmed), []);
    assert.match(trimmed, /import\("\.\/dagre-/);
    assert.match(trimmed, /import\("\.\/swimlanes-/);

    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-mermaid-layouts-'));
    try {
        const file = path.join(directory, 'registry.mjs');
        fs.writeFileSync(file, trimmed);
        execFileSync(process.execPath, ['--check', file]);
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('other modules are left as they are', () => {
    assert.equal(trimMermaidLayouts('export const value = 1;\n'), null);
});

test('a registry of another shape stops the build instead of keeping the loaders', () => {
    const changed = registry.replace('...true ? [', '...flag ? [');
    assert.throws(
        () => trimMermaidLayouts(changed),
        /expected one switch that adds the cose-bilkent and ELK loaders, found 0/,
    );
});
