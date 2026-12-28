import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// What a member sees in the post editor: the toolbar shows the formats of the selected text, and the Link
// button turns what was typed into a link. The editor is the real one; the dialogs beside it are stand-ins.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, RichTextEditor, createRoot, root;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as RichTextEditor } from './src/shared/components/RichTextEditor.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        loader: { '.css': 'empty', '.scss': 'empty' },
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const stand = (filter, name) =>
                        builder.onResolve({ filter }, () => ({
                            path: name,
                            namespace: 'stand-in',
                        }));
                    stand(/^\.\/Icon$/, 'icon');
                    stand(/^\.\/ScopedPortal$/, 'portal');
                    stand(/^\.\/mentionSuggestion$/, 'mention');
                    stand(/^@\/shared\/components\/MediaLibraryModal$/, 'empty');
                    stand(/^@\/shared\/members\/UserSearchModal$/, 'empty');
                    stand(/^@\/shared\/mermaid\/MermaidEditorDialog$/, 'empty');
                    stand(/^@\/shared\/time\/LocalTimeEditorDialog$/, 'empty');
                    stand(/^@\/shared\/feedback$/, 'feedback');
                    stand(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            icon: `export default function Icon() { return null; }`,
                            portal: `export default function ScopedPortal({ children }) { return children; }`,
                            mention: `export function createMentionSuggestion() {
                                return { char: '@', items: () => [], render: () => ({}) };
                            }`,
                            empty: `export default function Stub() { return null; }`,
                            feedback: `export const toast = { error: (message) => globalThis.toastErrors.push(message) };
                                export async function promptDialog() { return globalThis.typedAddress ?? null; }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const _x = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    // ProseMirror measures the selection to scroll to it; jsdom has no layout, so the measurements are empty.
    const emptyRect = { x: 0, y: 0, top: 0, left: 0, bottom: 0, right: 0, width: 0, height: 0 };
    dom.window.Range.prototype.getClientRects = () => [];
    dom.window.Range.prototype.getBoundingClientRect = () => emptyRect;
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ RichTextEditor } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    globalThis.toastErrors = [];
    globalThis.typedAddress = null;
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    // The editor finishes its clean-up on timers; the page must still be there when they run.
    await new Promise((resolve) => setTimeout(resolve, 300));
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** Shows the editor with one paragraph and returns the editable area and its text. */
const mountEditor = async () => {
    await act(() =>
        root.render(
            React.createElement(RichTextEditor, {
                value: '<p>Plain words</p>',
                onChange: () => {},
                ariaLabel: 'Post text',
            }),
        ),
    );
    const editable = dom.window.document.querySelector('.ProseMirror');
    assert.ok(editable, 'the editor is on the page');
    return { editable, text: editable.querySelector('p').firstChild };
};

/** Puts the cursor or a selection in the text, as a member does with the pointer or the keyboard. */
const select = async ({ editable, text }, start, end) => {
    await act(async () => {
        // The editor reads the selection only while it has focus; jsdom focuses only elements with a tab index.
        editable.setAttribute('tabindex', '0');
        editable.focus();
        dom.window.document.getSelection().setBaseAndExtent(text, start, text, end);
        dom.window.document.dispatchEvent(new dom.window.Event('selectionchange'));
    });
};

const toolbarButton = (label) =>
    dom.window.document.querySelector(`.iarf-rich-text-toolbar button[aria-label="${label}"]`);

test('applying Blockquote to a word shows the Blockquote button as pressed', async () => {
    const editor = await mountEditor();
    assert.equal(toolbarButton('Blockquote').getAttribute('aria-pressed'), 'false');

    await select(editor, 0, 5);
    await act(() => toolbarButton('Blockquote').click());

    assert.ok(dom.window.document.querySelector('.ProseMirror blockquote'), 'the word is quoted');
    assert.equal(toolbarButton('Blockquote').getAttribute('aria-pressed'), 'true');
});

test('a web address typed without https:// links the selected words to the full address', async () => {
    const editor = await mountEditor();
    await select(editor, 0, 5);
    globalThis.typedAddress = 'www.example.org';

    await act(() => toolbarButton('Link').click());

    const link = dom.window.document.querySelector('.ProseMirror a');
    assert.ok(link, 'the selected words are a link');
    assert.equal(link.textContent, 'Plain');
    assert.equal(link.getAttribute('href'), 'https://www.example.org/');
});

test('with nothing selected, the typed address is inserted as the linked text', async () => {
    const editor = await mountEditor();
    await select(editor, 2, 2);
    globalThis.typedAddress = 'www.example.org';

    await act(() => toolbarButton('Link').click());

    const link = dom.window.document.querySelector('.ProseMirror a');
    assert.ok(link, 'the address appears in the text');
    assert.equal(link.textContent, 'www.example.org');
    assert.equal(link.getAttribute('href'), 'https://www.example.org/');
});

test('an e-mail address becomes a mailto: link', async () => {
    const editor = await mountEditor();
    await select(editor, 0, 5);
    globalThis.typedAddress = 'editor@example.org';

    await act(() => toolbarButton('Link').click());

    assert.equal(
        dom.window.document.querySelector('.ProseMirror a').getAttribute('href'),
        'mailto:editor@example.org',
    );
});

test('a link that is neither a web nor an e-mail address is refused, with a message', async () => {
    const editor = await mountEditor();
    await select(editor, 0, 5);
    globalThis.typedAddress = 'javascript:alert(1)';

    await act(() => toolbarButton('Link').click());

    assert.equal(dom.window.document.querySelector('.ProseMirror a'), null, 'nothing is linked');
    assert.deepEqual(globalThis.toastErrors, ['That is not a web address or an e-mail address.']);
});
