import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { unnamedButtonLines } from './helpers/jsx-contract.mjs';

// A button that shows only an icon needs a name, or a screen reader says "button" and nothing else.
// The JSX tree is read, not the text, so a name that is passed in as a prop is not mistaken for a missing one.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const src = path.join(frontend, 'src');

const tsxFiles = (dir) =>
    fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) return tsxFiles(full);
        return entry.name.endsWith('.tsx') ? [full] : [];
    });

test('the check finds an icon-only button, and passes buttons with a name or text', () => {
    assert.deepEqual(unnamedButtonLines('const a = <button><Icon /></button>;'), [1]);
    assert.deepEqual(unnamedButtonLines('<button aria-label="Close"><Icon /></button>'), []);
    assert.deepEqual(unnamedButtonLines('<button title="Close"><Icon /></button>'), []);
    assert.deepEqual(unnamedButtonLines('<button>Save</button>'), []);
    assert.deepEqual(unnamedButtonLines('<button {...props}><Icon /></button>'), []);
    assert.deepEqual(unnamedButtonLines('<button type="button" />'), [1]);
});

test('every icon-only button has a name', () => {
    const missing = [];
    for (const file of tsxFiles(src)) {
        const rel = path.relative(src, file).split(path.sep).join('/');
        const source = fs.readFileSync(file, 'utf8');
        for (const line of unnamedButtonLines(source)) missing.push(`${rel}:${line}`);
    }
    assert.deepEqual(missing, []);
});
