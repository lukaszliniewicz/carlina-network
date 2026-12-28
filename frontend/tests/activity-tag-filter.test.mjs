import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The feed filtered by a tag: the address that choosing the hub or a theme leaves, and the line that
// says which tag the feed shows, with a Clear button. The components are the real modules.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, feedAddressForTheme, ActivityTagNotice, root, createRoot, cleared;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { feedAddressForTheme } from './src/features/activity/utils/feedAddress.ts';
export { default as ActivityTagNotice } from './src/features/activity/components/ActivityTagNotice.tsx';`,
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
                        () => ({ path: 'wordpress', namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            ui: `import { createElement as h } from 'react';
                                export function Button({ variant, onClick, children }) {
                                    return h('button', { type: 'button', 'data-variant': variant, onClick }, children);
                                }`,
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity?tag=tea',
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
    ({ feedAddressForTheme, ActivityTagNotice } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    cleared = 0;
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

test('choosing the hub itself leaves the tag filter, as well as the theme and topic', () => {
    const address = feedAddressForTheme(
        new URLSearchParams('tag=tea&theme=news&topic=Events'),
        null,
        null,
    );
    assert.equal(address.get('tag'), null, 'the feed shows every post again');
    assert.equal(address.get('theme'), null);
    assert.equal(address.get('topic'), null);
});

test('choosing a theme keeps the tag filter', () => {
    const address = feedAddressForTheme(new URLSearchParams('tag=tea'), 'news', null);
    assert.equal(address.get('tag'), 'tea');
    assert.equal(address.get('theme'), 'news');
});

test('choosing a topic keeps the tag filter and the other parameters', () => {
    const address = feedAddressForTheme(
        new URLSearchParams('tag=tea&theme=news'),
        'news',
        'Events',
    );
    assert.equal(address.get('tag'), 'tea');
    assert.equal(address.get('theme'), 'news');
    assert.equal(address.get('topic'), 'Events');
});

test('the feed says which tag it shows and offers to clear it', async () => {
    await act(() =>
        root.render(
            React.createElement(ActivityTagNotice, {
                tag: 'tea',
                onClear: () => {
                    cleared += 1;
                },
            }),
        ),
    );
    assert.match(dom.window.document.body.textContent, /Showing posts tagged #tea\./);
    const clear = [...dom.window.document.querySelectorAll('button')].find(
        (button) => button.textContent.trim() === 'Clear',
    );
    assert.ok(clear, 'there is a Clear button');
    await act(() => clear.click());
    assert.equal(cleared, 1);
});
