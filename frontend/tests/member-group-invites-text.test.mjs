import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Group names in a member's invitations come with entities in them. They are shown as the text they stand for.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const invitations = [
    {
        id: 3,
        group_id: 3,
        group_name: 'Women&#8217;s Circle',
        group_avatar: '',
        inviter_name: 'Ana Smith',
        date_modified: '2026-12-20T10:00:00+00:00',
        message: { rendered: '' },
    },
    {
        id: 4,
        group_id: 4,
        group_name: 'Peace &amp; Dialogue',
        group_avatar: '',
        inviter_name: 'Ana Smith',
        date_modified: '2026-12-21T10:00:00+00:00',
        message: { rendered: '' },
    },
];

let dom, app, root, container, createRoot, queryClient;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const url = String(config.url);
    if (url.endsWith('iarf/v1/members/me/group-invites')) return respond(config, 200, invitations);
    return respond(config, 404, { code: 'rest_no_route' });
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const settle = () =>
    act(async () => {
        await tick(150);
    });
const bodyText = () => document.body.textContent;

async function showInvitations() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.MemoryRouter,
            { initialEntries: ['/members/8/groups'] },
            React.createElement(
                app.Routes,
                null,
                React.createElement(
                    app.Route,
                    {
                        path: '/members/8',
                        element: React.createElement(app.Outlet, {
                            context: { isOwnProfile: true, member: { id: 8 } },
                        }),
                    },
                    React.createElement(app.Route, {
                        path: 'groups',
                        element: React.createElement(app.MemberGroupInvites),
                    }),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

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
    globalThis.DOMParser = dom.window.DOMParser;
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
            sprintf: (value, ...values) => {
                let index = 0;
                return value.replace(/%[sd]/g, () => String(values[index++]));
            },
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MemberGroupInvites } from './features/directory/components/member-tabs/MemberGroups.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Outlet, Route, Routes } from 'react-router';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'member-group-invites-text-entry.ts',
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

test('group names in invitations are shown as the text they stand for', async () => {
    await showInvitations();
    assert.equal(
        bodyText().includes('Women\u2019s Circle'),
        true,
        'the apostrophe is shown as an apostrophe',
    );
    assert.equal(
        bodyText().includes('Peace & Dialogue'),
        true,
        'the ampersand is shown as an ampersand',
    );
    assert.equal(bodyText().includes('&#8217;'), false, 'no entity is shown for the apostrophe');
    assert.equal(bodyText().includes('&amp;'), false, 'no entity is shown for the ampersand');
});
