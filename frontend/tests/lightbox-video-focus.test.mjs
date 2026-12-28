import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The viewer with one video, rendered from the real lightbox. Tab keeps to the viewer: from its
// last control it wraps to the first. The video follows the close button in the page, so Tab
// from the close button has to be left to the browser, which then reaches the video.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as Lightbox } from './src/shared/components/Lightbox.tsx';`,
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
                    builder.onResolve({ filter: /^\.\/(ScopedPortal|Icon)$/ }, (args) => ({
                        path: args.path,
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /safeNavigation$/ }, () => ({
                        path: 'safe-navigation',
                        namespace: 'stand-in',
                    }));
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
                            './ScopedPortal': `import { Fragment, createElement } from 'react';
                                export default function ScopedPortal({ children }) { return createElement(Fragment, null, children); }`,
                            './Icon': `export default function Icon() { return null; }`,
                            'safe-navigation': `export const resolveSafeNavigationUrl = (url) => url;`,
                            wordpress: `export const __ = (text) => text;
                                export const _x = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                            locale: `export const formatPercent = (value) => String(value);`,
                        }[name.startsWith('.') ? name : name.split('/').pop()],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    // jsdom does no layout; an element counts as shown when it has a parent, as it does on a page.
    Object.defineProperty(dom.window.HTMLElement.prototype, 'offsetParent', {
        configurable: true,
        get() {
            return this.parentElement;
        },
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLVideoElement: dom.window.HTMLVideoElement,
        KeyboardEvent: dom.window.KeyboardEvent,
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

test('Tab from the close button is left to the browser, so it reaches the video', async () => {
    await act(() =>
        root.render(
            React.createElement(ui.Lightbox, {
                images: [
                    {
                        url: 'https://files.invalid/clip.mp4',
                        download_url: 'https://files.invalid/clip.mp4',
                        name: 'Clip',
                    },
                ],
                onClose() {},
            }),
        ),
    );
    const document = dom.window.document;
    const video = document.querySelector('video[controls]');
    assert.ok(video, 'the video has its controls');
    const close = document.querySelector('button[aria-label="Close viewer"]');
    close.focus();
    const tab = new dom.window.KeyboardEvent('keydown', {
        key: 'Tab',
        bubbles: true,
        cancelable: true,
    });
    close.dispatchEvent(tab);
    assert.equal(tab.defaultPrevented, false, 'the viewer does not wrap from the close button');
    assert.equal(document.activeElement, close);
});
