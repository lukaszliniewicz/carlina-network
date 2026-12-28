import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, afterEach, before, beforeEach, mock, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The page error boundary rendered from its real module. ProductState is a stand-in that shows
// the title and the actions it is given; the chunk helpers and the translation are stand-ins too.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, broken;

const Page = ({ name }) => {
    if (broken) throw new Error(`${name} failed`);
    return React.createElement('p', null, `${name} page`);
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { ErrorBoundary } from './src/shared/components/ErrorBoundaries.tsx';`,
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
                    builder.onResolve({ filter: /^@\/shared\/components\/ProductState$/ }, () => ({
                        path: 'product-state',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'wordpress',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/utils\/chunkRecovery$/ }, () => ({
                        path: 'chunk-recovery',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            'product-state': `import { createElement as h } from 'react';
                                export default function ProductState({ title, message, actions }) {
                                    return h('section', { role: 'alert' }, h('h2', null, title), h('p', null, message), actions);
                                }`,
                            wordpress: `export const __ = (text) => text;`,
                            'chunk-recovery': `export const isChunkLoadError = () => false;
                                export const recoverFromChunkError = () => Promise.resolve();`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/groups',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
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
    ui = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    // React reports each caught error to the console; the test asserts what is shown instead.
    mock.method(console, 'error', () => {});
    broken = false;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

afterEach(() => mock.restoreAll());

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const text = () => dom.window.document.body.textContent;

const showPage = (pathname, name) =>
    act(() =>
        root.render(
            React.createElement(
                ui.ErrorBoundary,
                { resetKey: pathname },
                React.createElement(Page, { name }),
            ),
        ),
    );

test('an error stays on its page, and going to another page shows that page', async () => {
    broken = true;
    await showPage('/network/groups', 'Groups');
    assert.match(text(), /Something went wrong/);

    broken = false;
    await showPage('/network/groups', 'Groups');
    assert.match(text(), /Something went wrong/, 'the same page keeps its error');

    await showPage('/network/activity', 'Activity');
    assert.equal(text(), 'Activity page');
});

test('a page that works is shown without an error', async () => {
    await showPage('/network/groups', 'Groups');
    assert.equal(text(), 'Groups page');
});
