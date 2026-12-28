import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A group that is already on screen stays there when a background reload fails. The error replaces
// the content only when nothing has been loaded yet, and then it offers to try again.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const groupName = 'Trustees Circle';
const groupRecord = {
    id: 7,
    slug: 'board',
    name: groupName,
    status: 'public',
    description: '',
    nav_items: [],
    is_member: true,
    can_manage: false,
};

const pageRecord = {
    id: 9,
    slug: 'rules',
    navigation_slug: 'rules',
    title: 'Rules',
    raw_content: '<p>Rules text</p>',
    rendered: '<p>Rules text</p>',
    render_mode: 'sanitized_html',
    code_mode: false,
    page_type: 'standard',
    can_manage: false,
    status: 'publish',
    parent_id: 0,
    custom_link: '',
    expected_revision: 'r1',
    modified_at: '2026-12-20T10:00:00+00:00',
};

let dom, app, root, container, createRoot, queryClient, failing;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

// Each read answers with its current state; a failing read answers as the server does when it is down.
async function adapter(config) {
    const url = String(config.url);
    if (url.endsWith('buddypress/v1/groups')) {
        if (failing.groups)
            return respond(config, failing.status ?? 500, { message: 'Down for a moment' });
        return respond(config, 200, [groupRecord]);
    }
    if (url.endsWith('iarf/v1/groups/7/pages')) {
        if (failing.pages) return respond(config, 500, { message: 'Down for a moment' });
        return respond(config, 200, [pageRecord]);
    }
    if (url.endsWith('iarf/v1/groups/7/docs')) {
        if (failing.docs)
            return respond(config, failing.status ?? 500, { message: 'Down for a moment' });
        return respond(config, 200, []);
    }
    return respond(config, 404, { code: 'rest_no_route' });
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const settle = () =>
    act(async () => {
        await tick(150);
    });
const bodyText = () => document.body.textContent;
const alertWith = (text) =>
    [...document.querySelectorAll('[role="alert"], [aria-live="assertive"]')].find((element) =>
        element.textContent.includes(text),
    ) ?? null;
const failureText = 'The documents could not be loaded.';

async function showGroup() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.RouteLoadingSessionProvider,
            null,
            React.createElement(
                app.MemoryRouter,
                { initialEntries: ['/groups/board'] },
                React.createElement(
                    app.Routes,
                    null,
                    React.createElement(app.Route, {
                        path: '/groups/:slug',
                        element: React.createElement(app.GroupView),
                    }),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

async function showDocuments() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.RouteLoadingSessionProvider,
            null,
            React.createElement(
                app.MemoryRouter,
                { initialEntries: ['/groups/board/documents'] },
                React.createElement(
                    app.Routes,
                    null,
                    React.createElement(
                        app.Route,
                        {
                            path: '/groups/board',
                            element: React.createElement(app.Outlet, {
                                context: { group: groupRecord },
                            }),
                        },
                        React.createElement(app.Route, {
                            path: 'documents',
                            element: React.createElement(app.GroupDocuments),
                        }),
                    ),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

async function showPage() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.RouteLoadingSessionProvider,
            null,
            React.createElement(
                app.MemoryRouter,
                { initialEntries: ['/groups/board/rules'] },
                React.createElement(
                    app.Routes,
                    null,
                    React.createElement(
                        app.Route,
                        {
                            path: '/groups/board',
                            element: React.createElement(app.Outlet, {
                                context: { group: groupRecord },
                            }),
                        },
                        React.createElement(app.Route, {
                            path: ':tab',
                            element: React.createElement(app.GroupCustomPage),
                        }),
                    ),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

async function failFrom(now, key, queryKey) {
    failing[key] = now;
    await act(async () => {
        await queryClient.invalidateQueries({ queryKey });
    });
    await settle();
}

const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
    // The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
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
        'DOMParser',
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
                export { default as GroupView } from './features/groups/pages/GroupView.tsx';
                export { default as GroupDocuments } from './features/groups/pages/GroupDocuments.tsx';
                export { default as GroupCustomPage } from './features/groups/pages/GroupCustomPage.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Outlet, Route, Routes } from 'react-router';
                export { RouteLoadingSessionProvider } from './shared/components/RouteLoadingSessionProvider.tsx';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'group-background-reload-entry.ts',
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
    failing = { groups: false, docs: false, pages: false };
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

test('a failed background reload keeps the group on screen', async () => {
    await showGroup();
    assert.equal(bodyText().includes(groupName), true, 'the group is shown');
    await failFrom(true, 'groups', ['group', 'board']);
    assert.equal(bodyText().includes(groupName), true, 'the group stays on screen');
    assert.equal(bodyText().includes('Group not found.'), false, 'no error replaces it');
});

test('a group the server no longer shows to this member leaves the screen', async () => {
    await showGroup();
    failing.status = 403;
    await failFrom(true, 'groups', ['group', 'board']);
    assert.equal(bodyText().includes('Group not found.'), true);
    assert.equal(bodyText().includes(groupName), false, 'nothing of the group stays');
});

test('a documents listing the server refuses leaves the screen', async () => {
    await showDocuments();
    failing.status = 403;
    await failFrom(true, 'docs', ['group-docs', 7]);
    assert.equal(bodyText().includes(failureText), true);
});

test('a group that cannot be loaded says so, and offers to try again', async () => {
    failing.groups = true;
    await showGroup();
    const panel = alertWith('The group could not be loaded.');
    assert.equal(Boolean(panel), true, 'the failure is shown');
    assert.equal(bodyText().includes('Group not found.'), false, 'it is not reported as missing');
    failing.groups = false;
    await act(async () => {
        panel.querySelector('button').click();
    });
    await settle();
    assert.equal(bodyText().includes(groupName), true, 'trying again loads the group');
});

test('a failed background reload keeps the documents listing on screen', async () => {
    await showDocuments();
    assert.equal(bodyText().includes(failureText), false, 'the listing is loaded');
    await failFrom(true, 'docs', ['group-docs', 7]);
    assert.equal(bodyText().includes(failureText), false, 'the listing stays on screen');
});

test('a documents listing that cannot be loaded offers to try again', async () => {
    failing.docs = true;
    await showDocuments();
    const panel = alertWith(failureText);
    assert.equal(bodyText().includes(failureText), true, 'the failure is shown');
    const retry = [...panel.querySelectorAll('button')].find(
        (button) => button.textContent.trim() === 'Try again',
    );
    assert.equal(Boolean(retry), true, 'it offers to try again');
    failing.docs = false;
    await act(async () => {
        retry.click();
    });
    await settle();
    assert.equal(bodyText().includes(failureText), false, 'trying again loads the listing');
});

test('a group page that cannot be loaded says so, and offers to try again', async () => {
    failing.pages = true;
    await showPage();
    const panel = alertWith('The group page could not be loaded.');
    assert.equal(Boolean(panel), true, 'the failure is shown');
    assert.equal(bodyText().includes('Page not found'), false, 'it is not reported as missing');
    failing.pages = false;
    await act(async () => {
        panel.querySelector('button').click();
    });
    await settle();
    assert.equal(bodyText().includes('Rules text'), true, 'trying again loads the page');
});

test('a failed background reload keeps the group page on screen', async () => {
    await showPage();
    assert.equal(bodyText().includes('Rules text'), true, 'the page is shown');
    await failFrom(true, 'pages', ['group-pages', 7]);
    assert.equal(bodyText().includes('Rules text'), true, 'the page stays on screen');
    assert.equal(bodyText().includes('Page not found'), false, 'no error replaces it');
});

test('an archived group opens by its address and says that it is archived', async () => {
    await showGroup();
    assert.equal(bodyText().includes(groupName), true, 'the group is shown');
    assert.equal(
        bodyText().includes('Archived'),
        false,
        'a group that is not archived says nothing of it',
    );
    groupRecord.is_archived = true;
    try {
        queryClient.clear();
        await showGroup();
        assert.equal(bodyText().includes(groupName), true, 'the archived group opens');
        assert.equal(bodyText().includes('Archived'), true, 'the page says the group is archived');
    } finally {
        delete groupRecord.is_archived;
    }
});

test('a member is not sent to the Drive connection when the documents cannot be loaded', async () => {
    failing.docs = true;
    await showDocuments();
    const panel = alertWith(failureText);
    assert.equal(Boolean(panel), true, 'the failure is shown');
    assert.equal(panel.textContent.includes('GDrive'), false, 'only administrators see the hint');
    failing.docs = false;
});

test('a site administrator is pointed to the Drive connection when the documents cannot be loaded', async () => {
    const previous = window.IARF_Settings;
    window.IARF_Settings = { ...previous, is_site_admin: true };
    try {
        failing.docs = true;
        await showDocuments();
        assert.equal(Boolean(alertWith('Check Group Settings or GDrive Connection')), true);
    } finally {
        window.IARF_Settings = previous;
        failing.docs = false;
    }
});

test('a group name the server sends with entities reads as plain text in a sentence', async () => {
    groupRecord.name = 'Women&#8217;s Network';
    groupRecord.subgroups = [{ id: 8, name: 'Choir', slug: 'choir', status: 'public' }];
    try {
        queryClient.clear();
        await showGroup();
        const toggle = document.querySelector('[aria-controls="group-subgroups-panel"]');
        assert.ok(toggle, 'the subgroups can be opened');
        await act(async () => toggle.click());
        await tick();
        assert.equal(bodyText().includes('Groups within Women’s Network'), true);
        assert.equal(bodyText().includes('&#8217;'), false, 'no entity code is shown');
    } finally {
        delete groupRecord.subgroups;
        groupRecord.name = groupName;
        queryClient.clear();
    }
});
