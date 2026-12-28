import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The loader of a group's custom page, from the real useDynamicAssets hook. The server sends the scripts in
// the order they must run (see IARF_Group_Service::page_script_assets()); the test gives the loader that order
// and checks that the data is in place before the file it belongs to.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let Probe, createRoot, root, dom;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import useDynamicAssets from './src/shared/hooks/useDynamicAssets.ts';
export function Probe({ assets }) {
    useDynamicAssets(assets);
    return null;
}`,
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
    });
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Probe } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/groups/board/rules/',
        runScripts: 'dangerously',
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** A file the browser has finished fetching: jsdom does not fetch files here, so the test fires its load. */
const finishFile = async (id) => {
    await act(async () => {
        dom.window.document.getElementById(`js-${id}`).dispatchEvent(new dom.window.Event('load'));
    });
};

test('a page script runs after its dependency and after the data it reads, and before its after-script', async () => {
    const assets = {
        js: [
            { id: 'jquery-core', src: '/wp-includes/js/jquery/jquery.min.js' },
            {
                id: 'feed-widget-inline',
                inline: 'window.feedSettings = { tag: "news" }; window.feedBeforeRan = true;',
            },
            { id: 'feed-widget', src: '/wp-content/plugins/feed/widget.js' },
            {
                id: 'feed-widget-inline-after',
                inline: 'window.feedAfterRan = window.feedBeforeRan;',
            },
        ],
    };
    await act(() => root.render(React.createElement(Probe, { assets })));

    // The dependency is requested first, and nothing after it has run yet.
    assert.equal(dom.window.feedSettings, undefined, 'the data waits for the dependency');
    await finishFile('jquery-core');

    assert.equal(
        dom.window.feedSettings?.tag,
        'news',
        'the data is in place before the widget file',
    );
    assert.equal(dom.window.feedBeforeRan, true);
    assert.ok(dom.window.document.getElementById('js-feed-widget'), 'the widget file is requested');
    assert.equal(dom.window.feedAfterRan, undefined, 'the after-script waits for the widget file');

    await finishFile('feed-widget');
    assert.equal(dom.window.feedAfterRan, true, 'the after-script runs once the file has loaded');
    assert.deepEqual(
        [...dom.window.document.querySelectorAll('script[id^="js-"]')].map((script) => script.id),
        [
            'js-jquery-core',
            'js-feed-widget-inline',
            'js-feed-widget',
            'js-feed-widget-inline-after',
        ],
    );
});
