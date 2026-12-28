import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The insert-time dialog rendered from its real module, with a date field, a time field and a
// UTC box. The reader is in Warsaw. What is saved is the same instant the typed form gives.

process.env.TZ = 'Europe/Warsaw';
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, saves;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as LocalTimeEditorDialog } from './src/shared/time/LocalTimeEditorDialog.tsx';`,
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
                    builder.onResolve({ filter: /^@\/shared\/components\/ui$/ }, () => ({
                        path: 'ui',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /(^@\/shared\/i18n|\.\.\/i18n)\/wordpress(\.ts)?$/ },
                        () => ({
                            path: 'wordpress',
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            ui: `import { createElement as h } from 'react';
                                export function Dialog({ title, children, onSubmit, submitLabel, submitDisabled }) {
                                    return h('form', { onSubmit: (event) => { event.preventDefault(); onSubmit(); } },
                                        h('h2', null, title), children,
                                        h('button', { type: 'submit', disabled: submitDisabled }, submitLabel));
                                }`,
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%(\\d)\\$s/g, (match, n) => values[n - 1]);`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLInputElement: dom.window.HTMLInputElement,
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
    saves = [];
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const field = (type) => dom.window.document.querySelector(`input[type="${type}"]`);
const checkbox = () => dom.window.document.querySelector('input[type="checkbox"]');
const submit = () => dom.window.document.querySelector('button[type="submit"]');
const sourceZone = () => dom.window.document.getElementById('iarf-local-time-help').textContent;
const setValue = (element, value) =>
    act(() => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLInputElement.prototype, 'value').set.call(
            element,
            value,
        );
        element.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
const render = (initialValue) =>
    act(() =>
        root.render(
            React.createElement(ui.LocalTimeEditorDialog, {
                initialValue,
                onSave: (content) => saves.push(content),
                onClose() {},
            }),
        ),
    );

test('a time is entered with a date field and a time field, and saved as one instant', async () => {
    await render();
    assert.ok(field('date') && field('time'), 'the dialog has a date and a time field');
    assert.equal(submit().disabled, true, 'nothing is saved before both fields are filled');

    await setValue(field('date'), '2026-11-20');
    await setValue(field('time'), '21:05');
    assert.match(
        dom.window.document.body.textContent,
        /Original: 20-11-2026 21:05 Europe\/Warsaw\./,
    );
    assert.equal(submit().disabled, false);

    await act(() => submit().click());
    assert.deepEqual(saves, [
        {
            instant: '2026-11-20T20:05:00.000Z',
            sourceLocal: '20-11-2026 21:05',
            sourceTimezone: 'Europe/Warsaw',
        },
    ]);
});

test('reading the time as UTC changes the zone it is saved with', async () => {
    await render();
    await setValue(field('date'), '2026-11-20');
    await setValue(field('time'), '21:05');
    await act(() => checkbox().click());
    assert.match(sourceZone(), /UTC/);
    await act(() => submit().click());
    assert.deepEqual(saves, [
        {
            instant: '2026-11-20T21:05:00.000Z',
            sourceLocal: '20-11-2026 21:05',
            sourceTimezone: 'UTC',
        },
    ]);
});

test('a saved time opens with its date, time and zone in the fields', async () => {
    await render({
        instant: '2026-11-20T08:05:00.000Z',
        sourceLocal: '20-11-2026 21:05',
        sourceTimezone: 'Pacific/Auckland',
    });
    assert.equal(field('date').value, '2026-11-20');
    assert.equal(field('time').value, '21:05');
    assert.equal(checkbox().checked, false);
    assert.match(sourceZone(), /Pacific\/Auckland/);
    assert.equal(submit().textContent, 'Update time');
});
