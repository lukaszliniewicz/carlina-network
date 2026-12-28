import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The members list with its real hook and query client, over a stand-in for the directory API.
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const schema = {
    schema_version: 1,
    revision: 'schema-1',
    filters: [
        {
            field_key: 'country',
            label: 'Country',
            url_alias: 'country',
            options: [{ value: 'Germany', label: 'Germany', count: 1 }],
        },
    ],
    details: [],
    member_types: [],
    defaults: { sort: 'active', view: 'grid' },
};
const member = {
    id: 5,
    name: 'Ada Lovelace',
    slug: 'ada-lovelace',
    member_types_display: [],
    directory_details: [],
    directory_summary: '',
    directory_badges: [],
};

// What the directory answers, and what the list asked for.
const directory = {
    requests: [],
    schemaCalls: 0,
    members: async (params) => {
        directory.requests.push(params);
        return {
            items: [member],
            total: 1,
            page: 1,
            per_page: 20,
            total_pages: 1,
            ...(params.include === 'schema' ? { schema } : {}),
        };
    },
    schema: async () => {
        directory.schemaCalls += 1;
        return schema;
    },
};

const standIns = {
    '@/api': 'export const adminDeleteUser = async () => ({}); export default {};',
    '@/api/directory': `export const getDirectoryMembers = (params, signal) => globalThis.directoryApi.members(params, signal);
        export const getDirectorySchema = (signal) => globalThis.directoryApi.schema(signal);`,
    '@/shared/feedback': `export const confirmDialog = async () => false;
        export const promptDialog = async () => null;
        export const mountFeedbackSystem = () => {};
        export const toast = { error() {}, success() {}, info() {}, warning() {} };`,
    '@/shared/hooks/useSearchTracking': 'export const useSearchTracking = () => {};',
};

const compiled = await build({
    stdin: {
        contents: `export { default as MembersList } from './src/features/directory/pages/MembersList';
            export { RouteLoadingSessionProvider } from './src/shared/components/RouteLoadingSessionProvider';
            export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            export { MemoryRouter } from 'react-router';`,
        resolveDir: frontend,
        loader: 'tsx',
    },
    bundle: true,
    write: false,
    platform: 'node',
    format: 'cjs',
    jsx: 'automatic',
    external: ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/client'],
    loader: { '.css': 'empty', '.scss': 'empty' },
    logLevel: 'silent',
    plugins: [
        {
            name: 'directory-stand-ins',
            setup(builder) {
                builder.onResolve({ filter: /^@\// }, ({ path: name }) =>
                    name in standIns ? { path: name, namespace: 'stand-in' } : null,
                );
                builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                    contents: standIns[name],
                    loader: 'js',
                }));
            },
        },
    ],
});

// The translation bridge WordPress provides to the page, with the placeholders filled in.
const sprintf = (format, ...args) => {
    let next = 0;
    return format.replace(/%(\d+\$)?[sd]/g, (_, position) =>
        String(position ? args[parseInt(position, 10) - 1] : args[next++]),
    );
};
const i18n = {
    __: (text) => text,
    _x: (text) => text,
    _n: (one, many, count) => (count === 1 ? one : many),
    _nx: (one, many, count) => (count === 1 ? one : many),
    sprintf,
};

let dom, screen, root, client, createRoot;
const previousGlobals = new Map();

before(() => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid',
    });
    dom.window.wp = { i18n };
    dom.window.IARF_Settings = { app_root: '/network', user_id: 1, is_site_admin: false };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        directoryApi: directory,
    })) {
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
    screen = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    root = null;
    client?.clear();
    directory.requests.length = 0;
    directory.schemaCalls = 0;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    client = new screen.QueryClient({ defaultOptions: { queries: { retry: false } } });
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

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const page = () => dom.window.document.body;
const listed = () => page().textContent.includes('Ada Lovelace');
const sortControl = () => page().querySelector('select[aria-label="Sort members"]');
const filtersShown = () => Boolean(page().querySelector('section[aria-label="Filter directory"]'));

const show = async () => {
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() =>
        root.render(
            React.createElement(
                screen.RouteLoadingSessionProvider,
                null,
                React.createElement(
                    screen.QueryClientProvider,
                    { client },
                    React.createElement(
                        screen.MemoryRouter,
                        { initialEntries: ['/network/members'] },
                        React.createElement(screen.MembersList),
                    ),
                ),
            ),
        ),
    );
    await settle();
};
const leave = async () => {
    await act(() => root.unmount());
    root = null;
};
const settleUntil = async (condition, label) => {
    for (let attempt = 0; attempt < 20; attempt += 1) {
        await settle();
        if (condition()) return;
    }
    assert.fail(`timed out waiting for ${label}`);
};

test('a return to a cached directory list keeps its filters and sort control', async () => {
    await show();
    await settleUntil(listed, 'the first page of members');
    assert.equal(sortControl().disabled, false, 'the sort control works on the first visit');
    assert.equal(filtersShown(), true, 'the filters show on the first visit');
    assert.equal(
        directory.schemaCalls,
        0,
        'the first page carries the schema, so no second request',
    );

    await leave();
    await show();
    await settle();
    assert.equal(directory.requests.length, 1, 'the cached list is not fetched again');
    assert.equal(sortControl().disabled, false, 'the sort control works after the return');
    assert.equal(filtersShown(), true, 'the filters are still there after the return');
});

test('after the directory settings change, the next visit asks for the schema with its first page', async () => {
    await show();
    await settleUntil(listed, 'the first page of members');
    await leave();

    await act(async () => {
        await client.invalidateQueries({ queryKey: ['member-directory-schema'] });
        await client.invalidateQueries({ queryKey: ['members', 'directory'] });
    });
    await show();
    await settleUntil(listed, 'the refreshed first page of members');
    assert.equal(directory.requests.at(-1).include, 'schema', 'the refreshed schema is requested');
    assert.equal(directory.schemaCalls, 0, 'it arrives with the page, not as a second request');
});
