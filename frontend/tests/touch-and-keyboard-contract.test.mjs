import assert from 'node:assert/strict';
import { globSync, readFileSync } from 'node:fs';
import test from 'node:test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { compile } from '@tailwindcss/node';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const source = (file) => readFileSync(path.join(root, 'src', file), 'utf8');
const screens = globSync('**/*.tsx', { cwd: path.join(root, 'src') });

/** Hints on a picture that does the same thing without them, and labels of the folded sidebar. */
const DECORATION = new Set([
    'features/activity/components/PhotoCollage.tsx',
    'features/groups/components/GroupManageSettings.tsx',
    'shared/components/ShellSidebar.tsx',
    'shared/components/Sidebar.tsx',
]);

test('no control waits for a mouse to appear', () => {
    const hidden = screens.filter(
        (file) =>
            !DECORATION.has(file) &&
            /(?<![\w:-])(lg:)?opacity-0 [^'"`]*group-hover(\/\w+)?:opacity-100/.test(source(file)),
    );
    assert.deepEqual(hidden, [], 'use reveal-on-hover, which a touch screen and the keyboard show');
    const menus = screens.filter((file) =>
        /(?<![\w:-])hidden [^'"`]*group-hover(\/\w+)?:(block|flex)/.test(source(file)),
    );
    assert.deepEqual(menus, [], 'use useMenuButton, which opens on a click');
});

test('reveal-on-hover hides only where something can hover', async () => {
    const css = source('styles/utilities.css');
    const from = css.indexOf('@utility reveal-on-hover');
    const compiled = await compile(
        css.slice(from, css.indexOf('\n}\n', from) + 3) + '@tailwind utilities;',
        {
            base: root,
            onDependency: () => {},
        },
    );
    const rule = compiled.build(['reveal-on-hover']).replace(/\s+/g, ' ');
    assert.match(
        rule,
        /@media \(hover: hover\) and \(pointer: fine\) \{ \.reveal-on-hover \{ opacity: 0; \} \}/,
    );
    assert.match(
        rule,
        /\.reveal-on-hover:focus-visible, \.reveal-on-hover:focus-within \{ opacity: 1; \}/,
    );
});

test('a button keeps its name where a phone has no room for the label', () => {
    assert.match(source('shared/components/ui/Button.tsx'), /'sr-only sm:not-sr-only'/);
    const nameless = screens.filter((file) =>
        /<Icon[^>]*\/>(\{' '\})?\s*<span className="hidden (sm|md):inline">/.test(source(file)),
    );
    assert.deepEqual(nameless, []);
});

test('a file or folder opens from the keyboard', () => {
    const browser = source('features/groups/components/FileBrowser.tsx');
    assert.equal(browser.match(/<button\s+\{\.\.\.nameProps\(file\)\}/g).length, 2);
    assert.equal(browser.match(/aria-label=\{actionsLabel\(file\)\}/g).length, 2);
});
