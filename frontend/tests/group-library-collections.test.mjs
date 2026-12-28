import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The Library tab of a group with several collections: every collection is shown under its title, each with its own
// items and its own Add Resource link. A group with one collection keeps the single header link it always had.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, page, root, client, QueryClient, QueryClientProvider, createRoot;
let collections, itemsByCollection, itemRequests, isAdmin;

before(async () => {
    const compiled = await build({
        stdin: {
            contents:
                "export { default as GroupLibrary } from './src/features/groups/pages/GroupLibrary.tsx';",
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const standIn = (filter, name) =>
                        builder.onResolve({ filter }, () => ({
                            path: name,
                            namespace: 'stand-in',
                        }));
                    standIn(/^@\/api$/, 'api');
                    standIn(/^@\/shared\/components\/ui$/, 'ui');
                    standIn(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    standIn(/^@\/shared\/query\/networkQueryPolicy$/, 'policy');
                    standIn(/^@\/shared\/components\/Icon$/, 'icon');
                    standIn(/^react-router$/, 'router');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            api: `const api = {
                                get: (url, config) => globalThis.libraryGet(url, config),
                                post: () => Promise.reject(new Error('no creation in this test')),
                            };
                            export default api;`,
                            ui: `import React from 'react';
                                export function TextField(props) {
                                    return React.createElement('input', { type: 'search', placeholder: props.placeholder, value: props.value, onChange: props.onChange });
                                }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const sprintf = (text, ...values) => {
                                    let next = 0;
                                    return text.replace(/%(\\d+\\$)?[sd]/g, (match, position) =>
                                        String(position ? values[parseInt(position, 10) - 1] : values[next++]));
                                };`,
                            policy: `export const NETWORK_QUERY_STALE_TIME = { routeMetadata: 0, feed: 0 };
                                export const NETWORK_QUERY_GC_TIME = { route: 0 };`,
                            icon: 'export default function Icon() { return null; }',
                            router: `export const useOutletContext = () => globalThis.routerStub.context;`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/groups/7/library',
    });
    // The page reads the settings object once, so each test changes this one object.
    dom.window.IARF_Settings = { user_id: 1 };
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        routerStub: { context: null },
        libraryGet: (url, config) => {
            if (url === 'free-library/v1/collections') {
                return Promise.resolve({ data: collections });
            }
            if (url === 'free-library/v1/items') {
                const id = config.params.collections;
                itemRequests.push(id);
                return Promise.resolve({
                    data: itemsByCollection[id] ?? [],
                    headers: { 'x-wp-totalpages': '1' },
                });
            }
            return Promise.reject(new Error(`unexpected request ${url}`));
        },
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    page = module.exports;
});

const member = (admin) => ({
    id: 7,
    name: 'Choir',
    user_status: { is_member: true, is_admin: admin, is_mod: false },
});

beforeEach(async () => {
    collections = [];
    itemsByCollection = {};
    itemRequests = [];
    isAdmin = false;
    dom.window.IARF_Settings.library_page_url = 'https://members.invalid/our-shelf/';
    await act(() => root?.unmount());
    client?.clear();
    client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0, retry: false } },
    });
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    client?.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 30)));
const show = async () => {
    globalThis.routerStub.context = { group: member(isAdmin) };
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(page.GroupLibrary),
            ),
        ),
    );
    await settle();
    await settle();
};
const text = () => dom.window.document.body.textContent;
const headings = () =>
    Array.from(dom.window.document.querySelectorAll('h3.text-lg')).map(
        (element) => element.textContent,
    );
const addAddresses = () =>
    Array.from(dom.window.document.querySelectorAll('a'))
        .filter((link) => link.textContent.includes('Add Resource'))
        .map((link) => new URL(link.getAttribute('href'), 'https://members.invalid'));
const addLinks = () => addAddresses().map((url) => url.searchParams.get('collection_id'));

const choir = { id: 7, title: 'Choir Library', sharing_token: 'choir-token' };
const archive = { id: 9, title: 'Archive', sharing_token: 'archive-token' };
const minutes = { id: 201, title: 'Old minutes', type: 'file' };
const score = { id: 101, title: 'Choir score', type: 'file' };

test('a group with several collections shows every one, each under its own title', async () => {
    isAdmin = false;
    collections = [archive, choir];
    itemsByCollection = { 9: [minutes], 7: [score] };
    await show();
    assert.deepEqual(headings(), ['Archive', 'Choir Library']);
    assert.match(text(), /Old minutes/, 'the items of the first collection are shown');
    assert.match(text(), /Choir score/, 'the items of the second collection are shown too');
    assert.deepEqual(
        itemRequests.slice().sort(),
        [7, 9],
        'each collection is asked for its own items',
    );
});

test('each section of a group with several collections has its own Add Resource link', async () => {
    isAdmin = true;
    collections = [archive, choir];
    itemsByCollection = { 9: [minutes], 7: [score] };
    await show();
    assert.deepEqual(
        addLinks(),
        ['9', '7'],
        'every collection has its own link, to its own collection',
    );
    assert.deepEqual(
        addAddresses().map((url) => url.pathname),
        ['/our-shelf/add-item', '/our-shelf/add-item'],
        "the links lead to the site's own Library page",
    );
});

test('a group with one collection shows no heading and one link, as before', async () => {
    isAdmin = true;
    collections = [choir];
    itemsByCollection = { 7: [score] };
    await show();
    assert.deepEqual(headings(), [], 'the single collection has no heading');
    assert.deepEqual(addLinks(), ['7'], 'the one link adds to the one collection');
    assert.match(text(), /Choir score/);
});

test('a site without a Library page offers no link that leads nowhere, and no hint to use one', async () => {
    isAdmin = true;
    collections = [choir];
    itemsByCollection = { 7: [] };
    dom.window.IARF_Settings.library_page_url = '';
    await show();
    assert.match(text(), /library is currently empty/);
    assert.deepEqual(addLinks(), []);
    assert.doesNotMatch(text(), /Add Resource/);
});
