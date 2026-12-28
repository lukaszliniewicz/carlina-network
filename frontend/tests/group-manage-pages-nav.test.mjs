import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The group's page editor keeps what has been typed when the navigation changes under it: a reorder,
// a trashed page, or a refresh of the group by someone else. The navigation list follows the server.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const home = { slug: 'home', name: 'Home', is_native: true, link: '/groups/board/' };
const resources = {
    slug: 'resources',
    name: 'Resources',
    is_native: true,
    link: '/groups/board/resources/',
};
const group = (nav_items) => ({ id: 7, slug: 'board', name: 'Board', nav_items });

let dom, app, root, container, createRoot, queryClient;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

// How the server answers a navigation save: at once, held until released, or refused.
let layoutSaves = { mode: 'ok', release: null };
const freeLayoutSaves = () => {
    layoutSaves.release?.();
    layoutSaves.release = null;
};

async function adapter(config) {
    const url = String(config.url);
    if (url.endsWith('iarf/v1/groups/7/pages/manage')) return respond(config, 200, []);
    if (
        url.endsWith('iarf/v1/groups/7/pages/reorder') ||
        url.endsWith('iarf/v1/groups/7/nav-order')
    ) {
        if (layoutSaves.mode === 'fail') return respond(config, 500, { message: 'Refused' });
        if (layoutSaves.mode === 'hold') {
            await new Promise((resolve) => {
                layoutSaves.release = resolve;
            });
        }
        return respond(config, 200, {});
    }
    return respond(config, 404, { code: 'rest_no_route' });
}

const moveResourcesUp = () =>
    document.querySelector('[aria-label="Move Resources up among its siblings"]');

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const titleInput = () => {
    const label = [...document.querySelectorAll('label')].find(
        (element) => element.textContent.trim() === 'Navigation Title',
    );
    return label?.nextElementSibling ?? null;
};
const treeNames = () =>
    [...document.querySelectorAll('[role="treeitem"]')].map((item) => item.textContent);

async function show(current) {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.MemoryRouter,
            { initialEntries: ['/groups/board/manage/pages'] },
            React.createElement(
                app.Routes,
                null,
                React.createElement(
                    app.Route,
                    { element: React.createElement(app.Outlet, { context: { group: current } }) },
                    React.createElement(app.Route, {
                        path: '/groups/board/manage/pages',
                        element: React.createElement(app.GroupManagePages, { groupId: 7 }),
                    }),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await act(async () => tick());
}

async function typeInto(input, value) {
    const setValue = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(async () => {
        setValue.call(input, value);
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
}

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.requestAnimationFrame = (callback) => dom.window.requestAnimationFrame(callback);
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    dom.window.Element.prototype.scrollIntoView = () => {};
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'HTMLSelectElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = { root: ROOT, nonce: 'aaaaaaaaaa', user_id: 8 };
    window.wp = {
        i18n: {
            __: (value) => value,
            _x: (value) => value,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (value, ...values) => value.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { default as GroupManagePages } from './features/groups/components/GroupManagePages.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Outlet, Route, Routes } from 'react-router';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'group-manage-pages-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
    app.client.defaults.adapter = adapter;
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

beforeEach(async () => {
    freeLayoutSaves();
    layoutSaves = { mode: 'ok', release: null };
    queryClient?.clear();
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(null));
});

after(async () => {
    await act(async () => root.unmount());
    queryClient?.clear();
    await tick();
    dom.window.close();
    globalThis.setTimeout = nodeSetTimeout;
});

test('a change to the navigation under an open page editor keeps the editor and what was typed', async () => {
    await show(group([home, resources]));
    await act(async () => buttonNamed('Add Page').click());
    await tick();
    assert.ok(titleInput(), 'the page editor is open');
    await typeInto(titleInput(), 'Rules for members');

    await show(group([resources, home]));
    assert.ok(titleInput(), 'the page editor is still open after the navigation changed');
    assert.equal(titleInput().value, 'Rules for members');
});

test('the navigation shown follows the server when nothing is being saved', async () => {
    await show(group([home, resources]));
    assert.match(treeNames()[0], /Home/);

    await show(group([resources, home]));
    assert.match(treeNames()[0], /Resources/);
    assert.match(treeNames()[1], /Home/);
});

test('a reorder shows at once, keeps the editor, and settles on the order the server saved', async () => {
    layoutSaves.mode = 'hold';
    await show(group([home, resources]));
    await act(async () => buttonNamed('Add Page').click());
    await tick();
    await typeInto(titleInput(), 'Rules for members');

    await act(async () => moveResourcesUp().click());
    await tick();
    assert.match(treeNames()[0], /Resources/, 'the new order shows while it is saved');
    assert.equal(titleInput().value, 'Rules for members');

    layoutSaves.mode = 'ok';
    await act(async () => freeLayoutSaves());
    await tick();
    await show(group([resources, home]));
    assert.match(treeNames()[0], /Resources/);
    assert.match(treeNames()[1], /Home/);
    assert.equal(titleInput().value, 'Rules for members');
});

test('a reorder the server refuses puts back the navigation the server holds', async () => {
    layoutSaves.mode = 'fail';
    await show(group([home, resources]));
    await act(async () => moveResourcesUp().click());
    await tick();
    await tick();
    assert.match(treeNames()[0], /Home/, 'the refused order is not left on screen');
});
