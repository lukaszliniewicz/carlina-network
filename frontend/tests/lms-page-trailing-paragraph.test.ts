/**
 * A text that ends in a list, heading, quote or table gets an empty paragraph from the
 * editor's trailing node as soon as anything touches it, a click included. Clicking into
 * such a text must save nothing, so the baseline and the saved body both leave that
 * paragraph out. The live editor runs on the shared rich-text list the page schema builds
 * on; the page's own extensions need packages this checkout does not install.
 *
 *   node --experimental-strip-types --test tests/lms-page-trailing-paragraph.test.ts
 */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import test, { after, before } from 'node:test';
import { stripTrailingEmptyParagraph } from '../src/features/lms/pages/textEditor/trailingEmptyParagraph.ts';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const { build } = require('esbuild');

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const GLOBALS = [
    'window',
    'document',
    'Node',
    'HTMLElement',
    'Element',
    'DOMParser',
    'requestAnimationFrame',
    'cancelAnimationFrame',
    'getComputedStyle',
    'MutationObserver',
];

let dom: InstanceType<typeof JSDOM>;
let previous: Record<string, unknown>;
let shared: any;

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://network.invalid/',
        pretendToBeVisual: true,
    });
    previous = Object.fromEntries(
        GLOBALS.map((name) => [name, (globalThis as Record<string, unknown>)[name]]),
    );
    for (const name of GLOBALS)
        (globalThis as Record<string, unknown>)[name] = (
            dom.window as unknown as Record<string, unknown>
        )[name];
    const compiled = await build({
        stdin: {
            contents: [
                "export { richTextStarterKit, richTextTable, richTextLink } from './shared/editor/richTextExtensions';",
                "export { Editor } from '@tiptap/core';",
            ].join('\n'),
            resolveDir: path.join(frontendRoot, 'src'),
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        tsconfig: path.join(frontendRoot, 'tsconfig.json'),
        logLevel: 'silent',
    });
    const module = { exports: {} as Record<string, unknown> };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    shared = module.exports;
});

after(() => {
    dom.window.close();
    for (const name of GLOBALS) {
        if (previous[name] === undefined) delete (globalThis as Record<string, unknown>)[name];
        else (globalThis as Record<string, unknown>)[name] = previous[name];
    }
});

const extensions = () => [
    shared.richTextStarterKit(),
    shared.richTextTable(),
    shared.richTextLink(),
];

/** The baseline the saver starts from: a headless editor, as the page schema renders it. */
function baselineFor(html: string): string {
    const editor = new shared.Editor({ element: null, extensions: extensions(), content: html });
    try {
        return stripTrailingEmptyParagraph(editor.getHTML());
    } finally {
        editor.destroy();
    }
}

/** A live editor touched the way a click into the end of the text touches it. */
function clickedEditorHtml(html: string): string {
    const element = dom.window.document.createElement('div');
    dom.window.document.body.appendChild(element);
    const editor = new shared.Editor({ element, extensions: extensions(), content: html });
    try {
        editor.commands.focus('end');
        editor.commands.setTextSelection(editor.state.doc.content.size);
        return editor.getHTML();
    } finally {
        editor.destroy();
        element.remove();
    }
}

const endings: Array<[string, string]> = [
    ['a list', '<p>Intro</p><ul><li><p>One</p></li></ul>'],
    ['a heading', '<p>Intro</p><h2>Closing</h2>'],
    ['a quote', '<p>Intro</p><blockquote><p>Quoted</p></blockquote>'],
    ['a table', '<p>Intro</p><table><tbody><tr><td><p>Cell</p></td></tr></tbody></table>'],
];

for (const [name, html] of endings) {
    test(`clicking into a text that ends in ${name} leaves the saved body as it was`, () => {
        const live = clickedEditorHtml(html);
        assert.match(
            live,
            /<p><\/p>$/,
            'The editor no longer appends its trailing paragraph; re-check the premise of this test.',
        );
        assert.equal(stripTrailingEmptyParagraph(live), baselineFor(html));
    });
}

test('clicking into a text that ends in a paragraph leaves the saved body as it was', () => {
    const html = '<p>Intro</p><p>Last</p>';
    assert.equal(stripTrailingEmptyParagraph(clickedEditorHtml(html)), baselineFor(html));
});

test('stripping removes one trailing empty paragraph and nothing else', () => {
    assert.equal(
        stripTrailingEmptyParagraph('<ul><li><p>a</p></li></ul><p></p>'),
        '<ul><li><p>a</p></li></ul>',
    );
    assert.equal(stripTrailingEmptyParagraph('<p>a</p><p></p><p></p>'), '<p>a</p><p></p>');
    assert.equal(stripTrailingEmptyParagraph('<p>a</p><p></p><p>b</p>'), '<p>a</p><p></p><p>b</p>');
    assert.equal(stripTrailingEmptyParagraph('<p>a</p>'), '<p>a</p>');
});

test('a text that is only an empty paragraph keeps it', () => {
    assert.equal(stripTrailingEmptyParagraph('<p></p>'), '<p></p>');
});
