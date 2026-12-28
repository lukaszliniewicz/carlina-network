import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A converted time, as the server writes it, read by the real runtime. The reader is in Warsaw
// and the time was set in Auckland. Focus, a tap or Enter shows the original time and zone.

process.env.TZ = 'Europe/Warsaw';
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as LocalTimeRuntime } from './src/shared/time/LocalTimeRuntime.tsx';`,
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
                        { filter: /^@\/shared\/i18n\/(wordpress|locale)$/ },
                        (args) => ({
                            path: args.path,
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%(\\d)\\$s/g, (match, n) => values[n - 1]);`,
                            locale: `export const displayLocale = () => 'en-GB';`,
                        }[name.split('/').pop()],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM(
        '<!doctype html><html lang="en"><body><main><p>The call starts at <time class="iarf-local-time" datetime="2026-11-20T08:05:00.000Z" data-iarf-source-local="20-11-2026 21:05" data-iarf-source-timezone="Pacific/Auckland">21:05</time> today.</p></main><div id="root"></div></body></html>',
        { url: 'https://members.invalid/network/activity' },
    );
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        MutationObserver: dom.window.MutationObserver,
        Element: dom.window.Element,
        Node: dom.window.Node,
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
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() => root.render(React.createElement(ui.LocalTimeRuntime)));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const timeElement = () => dom.window.document.querySelector('time.iarf-local-time');
const note = () => dom.window.document.querySelector('.iarf-local-time-note');
// The author's date and the reader's are the same day here, and the date is still shown.
const SHOWN = 'Fri 20 Nov, 9:05';
const shownNote = () => (note() && !note().hidden ? note().textContent : null);

test('the converted time is shown with its day and date, and its original time is in the note', () => {
    assert.equal(timeElement().textContent, SHOWN);
    assert.ok(note(), 'the runtime adds a note');
    assert.equal(note().hidden, true);
});

test('focus opens the note with the original time and zone, and leaving the time closes it', async () => {
    await act(() => timeElement().focus());
    assert.match(shownNote(), /Original: .*21:05.*Pacific\/Auckland/);
    await act(() => timeElement().blur());
    assert.equal(shownNote(), null);
});

test('a tap and Enter open the note, and Escape closes it', async () => {
    await act(() => timeElement().click());
    assert.notEqual(shownNote(), null);
    await act(() =>
        timeElement().dispatchEvent(
            new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        ),
    );
    assert.equal(shownNote(), null);
    await act(() =>
        timeElement().dispatchEvent(
            new dom.window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
        ),
    );
    assert.notEqual(shownNote(), null);
});
