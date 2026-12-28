import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The message host rendered from its real module and driven through the public toast API.
// A screen reader reads what is written into the two live areas; the cards add nothing.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as FeedbackHost } from './src/shared/feedback/FeedbackHost.tsx';
                export { toast } from './src/shared/feedback/toast.ts';
                export { promptDialog } from './src/shared/feedback/index.ts';`,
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
                    builder.onResolve({ filter: /^@\/shared\/components\/Icon$/ }, () => ({
                        path: 'icon',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'wordpress',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            icon: `export default function Icon() { return null; }`,
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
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
        CustomEvent: dom.window.CustomEvent,
        Event: dom.window.Event,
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
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

test('a message is read out from a live area that is there before any message', async () => {
    const document = dom.window.document;
    await act(() => root.render(React.createElement(ui.FeedbackHost)));
    const polite = document.querySelector('[aria-live="polite"]');
    const urgent = document.querySelector('[aria-live="assertive"]');
    assert.ok(polite && urgent, 'both live areas exist before any message');
    assert.equal(polite.textContent, '');
    assert.equal(urgent.textContent, '');

    await act(() => {
        ui.toast.success('Your reply was posted.');
    });
    assert.equal(polite.textContent, 'Success. Your reply was posted.');
    const card = document.querySelector('section');
    assert.ok(card, 'the message is also shown on screen');
    assert.equal(card.getAttribute('role'), null, 'the card has no live role of its own');
    assert.equal(card.getAttribute('aria-live'), null);

    await act(() => {
        ui.toast.error('The page could not be saved.');
    });
    assert.equal(urgent.textContent, 'Something went wrong. The page could not be saved.');
    assert.equal(polite.textContent, 'Success. Your reply was posted.');
});

test('a click beside a question keeps the text that was typed into it', async () => {
    const { document, HTMLInputElement, Event, MouseEvent } = dom.window;
    await act(() => root.render(React.createElement(ui.FeedbackHost)));
    const ask = async () => {
        let answer = 'open';
        await act(async () => {
            void ui.promptDialog({ message: 'Why?', initialValue: 'Because' }).then((value) => {
                answer = value;
            });
        });
        return () => answer;
    };
    const clickBeside = () =>
        act(async () => {
            const backdrop = document.querySelector('[role="dialog"]').parentElement;
            for (const kind of ['mousedown', 'click'])
                backdrop.dispatchEvent(new MouseEvent(kind, { bubbles: true }));
        });

    const untouched = await ask();
    await clickBeside();
    assert.equal(untouched(), null, 'an untouched question closes');

    const typed = await ask();
    await act(async () => {
        const field = document.querySelector('[role="dialog"] input');
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(
            field,
            'A long reason',
        );
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await clickBeside();
    assert.equal(typed(), 'open');
    assert.equal(document.querySelector('[role="dialog"] input').value, 'A long reason');
});
