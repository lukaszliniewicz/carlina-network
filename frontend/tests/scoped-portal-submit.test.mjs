import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

let dom, root, ScopedPortal;
const previousGlobals = new Map();

before(async () => {
    const compiled = await build({
        entryPoints: [path.join(frontend, 'src/shared/components/ScopedPortal.tsx')],
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ScopedPortal = module.exports.default;

    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid',
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

test('a form inside a portal submits only its own handler, not the form that encloses the portal', async () => {
    const submitted = [];
    const Dialog = () =>
        React.createElement(
            ScopedPortal,
            null,
            React.createElement(
                'form',
                {
                    onSubmit: (event) => {
                        event.preventDefault();
                        submitted.push('dialog');
                    },
                },
                React.createElement('button', { type: 'submit' }, 'Save Meta'),
            ),
        );
    const Composer = () =>
        React.createElement(
            'form',
            {
                onSubmit: (event) => {
                    event.preventDefault();
                    submitted.push('composer');
                },
            },
            React.createElement(Dialog),
        );

    await act(() => root.render(React.createElement(Composer)));
    const saveButton = document.querySelector('.iarf-network button[type="submit"]');
    assert.ok(saveButton, 'the portal dialog should render its submit button');

    await act(() => saveButton.click());

    assert.deepEqual(submitted, ['dialog']);
});

test('a form outside any portal still submits its own handler', async () => {
    const submitted = [];
    const Plain = () =>
        React.createElement(
            'form',
            {
                onSubmit: (event) => {
                    event.preventDefault();
                    submitted.push('plain');
                },
            },
            React.createElement('button', { type: 'submit' }, 'Post'),
        );

    await act(() => root.render(React.createElement(Plain)));
    await act(() => document.querySelector('button[type="submit"]').click());

    assert.deepEqual(submitted, ['plain']);
});
