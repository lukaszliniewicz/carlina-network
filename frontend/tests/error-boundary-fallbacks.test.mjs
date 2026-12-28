import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, afterEach, before, beforeEach, mock, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The root and the silent boundaries rendered from their real module. The root fallback is
// given no router and no provider, which is the situation it exists for.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, broken;

const Broken = () => {
    if (broken) throw new Error('The menu failed');
    return React.createElement('nav', null, 'Menu');
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { RootErrorBoundary, SilentErrorBoundary } from './src/shared/components/ErrorBoundaries.tsx';`,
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
                            'product-state': `export default function ProductState() { return null; }`,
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
        url: 'https://members.invalid/network/activity',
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
const render = (element) => act(() => root.render(element));

test('a root whose part fails shows the reload message, with no router or provider around it', async () => {
    broken = true;
    await render(React.createElement(ui.RootErrorBoundary, null, React.createElement(Broken)));
    const alert = dom.window.document.querySelector('[role="alert"]');
    assert.ok(alert, 'the fallback announces itself');
    assert.match(text(), /The Network could not be shown\. Reload the page to try again\./);
    assert.ok(
        [...alert.querySelectorAll('button')].some(
            (button) => button.textContent === 'Reload page',
        ),
    );
});

test('an optional part that fails is left out, and the rest of the page stays', async () => {
    broken = true;
    await render(
        React.createElement(
            'div',
            null,
            React.createElement(ui.SilentErrorBoundary, null, React.createElement(Broken)),
            React.createElement('main', null, 'Content'),
        ),
    );
    assert.equal(text(), 'Content');
    assert.equal(dom.window.document.querySelector('[role="alert"]'), null);
});

test('an optional part that works is shown', async () => {
    await render(
        React.createElement(
            'div',
            null,
            React.createElement(ui.SilentErrorBoundary, null, React.createElement(Broken)),
            React.createElement('main', null, 'Content'),
        ),
    );
    assert.equal(text(), 'MenuContent');
});
