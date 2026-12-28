import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The scroll to a highlighted post, as the group feed uses it: the list can arrive after the first render,
// and a later render with the same post must not scroll again.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
const scrolls = [];
let dom, useHighlightScroll, createRoot, root;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/activity/hooks/useHighlightScroll.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom'],
        logLevel: 'silent',
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/groups/a/discussion',
    });
    dom.window.Element.prototype.scrollIntoView = function scrollIntoView() {
        scrolls.push(this.id);
    };
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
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
    useHighlightScroll = module.exports.default;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    scrolls.length = 0;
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

function Highlight({ id, ready }) {
    useHighlightScroll(id, ready);
    return null;
}

const render = (props) => act(() => root.render(React.createElement(Highlight, props)));

/** Lets the scroll the hook schedules (500 ms) run. */
const passTime = (ms) => act(() => new Promise((resolve) => setTimeout(resolve, ms)));

const addPost = (id) => {
    const el = dom.window.document.createElement('div');
    el.id = `activity-${id}`;
    dom.window.document.body.append(el);
};

test('a post that appears after the first render is scrolled to once it is on the page', async () => {
    await render({ id: 21, ready: false });
    await passTime(700);
    assert.deepEqual(scrolls, [], 'nothing to scroll to before the list is there');

    addPost(21);
    await render({ id: 21, ready: true });
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-21']);
});

test('a render with the same post does not scroll to it again', async () => {
    addPost(21);
    await render({ id: 21, ready: true });
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-21']);

    await render({ id: 21, ready: true });
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-21'], 'the reader is not moved back');
});

test('a different highlighted post is scrolled to', async () => {
    addPost(21);
    addPost(22);
    await render({ id: 21, ready: true });
    await passTime(700);
    await render({ id: 22, ready: true });
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-21', 'activity-22']);
});
