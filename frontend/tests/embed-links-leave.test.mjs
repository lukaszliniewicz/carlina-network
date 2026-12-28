import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { Link, MemoryRouter, Route, Routes, useLocation } from 'react-router';

// A link in an embedded page, with react-router's own Link. A link to a page the embed does not
// show is followed as a page load; a link that stays in the embed still goes through its router.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, followLinkOutOfEmbed, root, createRoot, opened, here;

const Here = () => {
    here = useLocation();
    return null;
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { followLinkOutOfEmbed } from './src/shared/navigation/embedLinks.ts';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        logLevel: 'silent',
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/news/',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        Element: dom.window.Element,
        HTMLAnchorElement: dom.window.HTMLAnchorElement,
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
    ({ followLinkOutOfEmbed } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    opened = [];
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

const renderEmbed = (entry, staysInEmbed) =>
    act(() =>
        root.render(
            React.createElement(
                MemoryRouter,
                { initialEntries: [entry] },
                React.createElement(
                    'div',
                    {
                        onClickCapture: (event) =>
                            followLinkOutOfEmbed(event, staysInEmbed, (href) => opened.push(href)),
                    },
                    React.createElement(Link, { to: '/network/members/ada' }, 'Ada'),
                    React.createElement(Link, { to: '/network/activity?tag=tea' }, 'tea'),
                    React.createElement(Link, { to: '/network/groups/other' }, 'Other group'),
                    React.createElement(
                        Routes,
                        null,
                        React.createElement(Route, {
                            path: '/network/activity',
                            element: React.createElement('p', null, 'Feed'),
                        }),
                        React.createElement(Route, {
                            path: '*',
                            element: React.createElement('p', null, 'Nothing here'),
                        }),
                    ),
                    React.createElement(Here),
                ),
            ),
        ),
    );

const link = (text) =>
    [...dom.window.document.querySelectorAll('a')].find((anchor) => anchor.textContent === text);
const click = (element, init = {}) =>
    act(() => {
        element.dispatchEvent(
            new dom.window.MouseEvent('click', {
                bubbles: true,
                cancelable: true,
                button: 0,
                ...init,
            }),
        );
    });
const where = () => `${here.pathname}${here.search}`;
const showing = () => dom.window.document.body.textContent;

test('a link to a page the embed does not show is followed as a page load', async () => {
    await renderEmbed('/network/activity', (pathname) => pathname === '/network/activity');
    await click(link('Ada'));
    assert.deepEqual(opened, ['https://members.invalid/network/members/ada']);
    assert.equal(where(), '/network/activity', 'the embed does not change its own page');
    assert.match(showing(), /Feed/);
});

test('a link to another group leaves the group embed the same way', async () => {
    await renderEmbed('/network/groups/mine', (pathname) =>
        pathname.startsWith('/network/groups/mine'),
    );
    await click(link('Other group'));
    assert.deepEqual(opened, ['https://members.invalid/network/groups/other']);
    assert.equal(where(), '/network/groups/mine');
});

test('a link that stays in the embed is left to the embed’s router', async () => {
    await renderEmbed('/network/activity', (pathname) => pathname === '/network/activity');
    await click(link('tea'));
    assert.deepEqual(opened, []);
    assert.equal(where(), '/network/activity?tag=tea');
});

test('a click with a modifier key is left to the browser, as it is for any link', async () => {
    await renderEmbed('/network/activity', (pathname) => pathname === '/network/activity');
    await click(link('Ada'), { ctrlKey: true });
    assert.deepEqual(opened, []);
    assert.equal(where(), '/network/activity');
});
