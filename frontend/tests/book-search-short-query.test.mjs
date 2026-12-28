import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The book search panel over the real retrieval hook. The catalogues are stand-ins that record
// what they are asked. A query under three characters asks nothing and says why.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, asked;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as PostBookSearchPanel } from './src/shared/components/PostBookSearchPanel.tsx';
                export { usePostBookRetrieval } from './src/shared/components/usePostBookRetrieval.ts';`,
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
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /^@\/(api|shared\/feedback|shared\/i18n\/wordpress|shared\/utils\/errors)$/,
                        },
                        (args) => ({
                            path: args.path,
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onResolve({ filter: /^\.\/Icon$/ }, () => ({
                        path: 'icon',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            '@/api': `export const searchBooks = (query) => { globalThis.askedCatalogues.push(query); return Promise.resolve({ results: [], total_pages: 0 }); };
                                export const searchLibraryCatalogue = () => Promise.resolve([]);
                                export const importBookMetadata = () => Promise.resolve({});`,
                            '@/shared/feedback': `export const toast = { success() {}, error() {}, info() {} };`,
                            '@/shared/i18n/wordpress': `export const __ = (text) => text;
                                export const _x = (text) => text;
                                export const sprintf = (text) => text;`,
                            '@/shared/utils/errors': `export const getApiErrorMessage = (error, fallback) => fallback;`,
                            icon: `export default function Icon() { return null; }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLInputElement: dom.window.HTMLInputElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        askedCatalogues: [],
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
    ui = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    asked = globalThis.askedCatalogues;
    asked.length = 0;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() =>
        root.render(
            React.createElement(function Harness() {
                const retrieval = ui.usePostBookRetrieval({
                    active: true,
                    type: 'book',
                    draftIdentity: 'draft-1',
                    restorationIdentity: 'restore-1',
                    onSelected() {},
                });
                return React.createElement(ui.PostBookSearchPanel, {
                    retrieval,
                    onManualEntry() {},
                });
            }),
        ),
    );
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const typeQuery = (text) =>
    act(() => {
        const input = dom.window.document.querySelector('input[type="text"]');
        Object.getOwnPropertyDescriptor(dom.window.HTMLInputElement.prototype, 'value').set.call(
            input,
            text,
        );
        input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
const pressSearch = () =>
    act(() =>
        [...dom.window.document.querySelectorAll('button')]
            .find((button) => button.textContent === 'Search')
            .click(),
    );
const field = () => dom.window.document.querySelector('input[type="text"]');
// The hint is read through the field's description, as a screen reader reads it.
const hintText = () => {
    const id = field().getAttribute('aria-describedby');
    return id ? (dom.window.document.getElementById(id)?.textContent ?? '') : '';
};

test('a query under three characters says so under the field, and searches nothing', async () => {
    await typeQuery('ab');
    assert.equal(hintText(), 'Type at least 3 characters.');
    await pressSearch();
    assert.deepEqual(asked, []);
    assert.equal(dom.window.document.querySelector('[role="alert"]'), null);
});

test('a query of three characters is searched, and the hint goes', async () => {
    await typeQuery('ab');
    await typeQuery('abc');
    assert.equal(hintText(), '');
    assert.equal(field().hasAttribute('aria-describedby'), false);
    await pressSearch();
    assert.deepEqual(asked, ['abc']);
});
