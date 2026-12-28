import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A group page edit keeps to the revision it began from. A page saved elsewhere meanwhile is shown
// beside the draft, which waits for the member's choice. Moving to another page ends the edit.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const group = { id: 7, name: 'Board', slug: 'board', nav_items: [] };
const rulesPage = (overrides = {}) => ({
    id: 9,
    slug: 'rules',
    navigation_slug: 'rules',
    title: 'Rules',
    raw_content: '<p>Old rules</p>',
    rendered: '<p>Old rules</p>',
    render_mode: 'sanitized_html',
    code_mode: false,
    page_type: 'standard',
    can_manage: true,
    status: 'publish',
    parent_id: 0,
    custom_link: '',
    link: '/groups/board/rules/',
    is_native: false,
    expected_revision: 'r1',
    modified_at: '2026-12-20T10:00:00+00:00',
    ...overrides,
});
const otherPage = {
    id: 10,
    slug: 'other',
    navigation_slug: 'other',
    title: 'Other',
    raw_content: '<p>Other</p>',
    rendered: '<p>Other</p>',
    render_mode: 'sanitized_html',
    code_mode: false,
    page_type: 'standard',
    can_manage: true,
    status: 'publish',
    parent_id: 0,
    custom_link: '',
    link: '/groups/board/other/',
    is_native: false,
    expected_revision: 'o1',
    modified_at: '2026-12-20T10:00:00+00:00',
};

let dom, app, root, container, createRoot, queryClient, site, writes;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

// The server keeps the page's revision; a save that names another revision is refused as changed.
async function adapter(config) {
    const url = String(config.url);
    // Each list is a fresh copy, as an HTTP response is, so a refresh is seen as a change.
    if (url.endsWith('iarf/v1/groups/7/pages')) {
        return respond(config, 200, structuredClone(site.pages));
    }
    const match = url.match(/iarf\/v1\/group-pages\/(\d+)$/);
    if (match && String(config.method).toUpperCase() === 'POST') {
        const body = JSON.parse(config.data);
        writes.push({ id: Number(match[1]), body });
        const page = site.pages.find((item) => item.id === Number(match[1]));
        if (!page || body.expected_revision !== page.expected_revision) {
            return respond(config, 409, { code: 'group_page_edit_conflict' });
        }
        Object.assign(page, {
            title: body.title,
            raw_content: body.content,
            rendered: body.content,
            expected_revision: `${page.expected_revision}+`,
        });
        return respond(config, 200, page);
    }
    return respond(config, 404, { code: 'rest_no_route' });
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const titleInput = () => {
    const label = [...document.querySelectorAll('label')].find((element) =>
        element.textContent.includes('Page title'),
    );
    return label?.querySelector('input') ?? null;
};
const alertText = () =>
    [...document.querySelectorAll('[role="alert"], [aria-live="assertive"]')]
        .map((element) => element.textContent)
        .join(' ');
const buttonIn = (scope, name) =>
    [...scope.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const feedbackRoot = () => document.getElementById('iarf-feedback-root');
const alertWith = (text) =>
    [...document.querySelectorAll('[role="alert"], [aria-live="assertive"]')].find((element) =>
        element.textContent.includes(text),
    ) ?? null;
const settle = () =>
    act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 150));
    });
const closingPage = () => {
    const event = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
};

async function press(name) {
    await act(async () => {
        buttonNamed(name).click();
    });
    await tick();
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

// A link to another page of the group, as the page's own navigation would be.
const Jump = () => {
    const navigate = app.useNavigate();
    return ['other', 'rules'].map((slug) =>
        React.createElement(
            'button',
            { key: slug, type: 'button', onClick: () => navigate(`/groups/board/${slug}`) },
            slug === 'other' ? 'Go to other page' : 'Go to the rules',
        ),
    );
};

async function show() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.MemoryRouter,
            { initialEntries: ['/groups/board/rules'] },
            React.createElement(
                app.Routes,
                null,
                React.createElement(
                    app.Route,
                    { element: React.createElement(app.Outlet, { context: { group } }) },
                    React.createElement(app.Route, {
                        path: '/groups/board/:tab',
                        element: React.createElement(
                            React.Fragment,
                            null,
                            React.createElement(Jump),
                            React.createElement(app.GroupCustomPage),
                        ),
                    }),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await act(async () => tick());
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
    window.IARF_Settings = {
        root: 'https://network.invalid/wp-json/',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
    };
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
                export { default as GroupCustomPage } from './features/groups/pages/GroupCustomPage.tsx';
                export { default as client } from './api/client.ts';
                export { installUnsavedWorkGuard } from './shared/unsaved/unsavedWork.ts';
                export { mountFeedbackSystem } from './shared/feedback/index.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Outlet, Route, Routes, useNavigate } from 'react-router';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'group-custom-page-entry.ts',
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
    app.installUnsavedWorkGuard();
    container = document.createElement('div');
    document.body.append(container);
    // Mounted after the app container, so the feedback dialog's buttons come last in the document.
    app.mountFeedbackSystem();
    root = createRoot(container);
});

beforeEach(async () => {
    site = { pages: [rulesPage(), otherPage] };
    writes = [];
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

test('a save sends the revision the edit began from, and a newer page on the server is a conflict', async () => {
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');
    // Another member saves the page while this edit is open.
    site.pages[0] = rulesPage({ title: 'Rules (revised)', expected_revision: 'r2' });
    await act(async () => {
        await queryClient.invalidateQueries({ queryKey: ['group-pages'] });
    });
    await tick();
    assert.ok(titleInput(), 'the edit is still open after the page was refreshed');

    await press('Save page');
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1'],
        'the save names the revision the edit began from',
    );
    assert.match(alertText(), /saved elsewhere while you were editing/);
});

test('a save refused as changed elsewhere shows the newer version, and waits for a choice', async () => {
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');
    site.pages[0] = rulesPage({ title: 'Rules (revised)', expected_revision: 'r2' });

    await press('Save page');
    assert.match(alertText(), /Rules \(revised\)/);
    assert.equal(buttonNamed('Save page').disabled, true, 'saving waits for the choice');

    await press('Keep my version');
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1', 'r2'],
        'keeping the draft saves it over the latest revision, knowingly',
    );
    assert.equal(Boolean(titleInput()), false, 'the saved edit closes');
});

test('moving to another page ends the edit, and nothing is saved into the other page', async () => {
    // Both pages use the HTML editor, a plain text area, so the test does not depend on the rich-text editor.
    site.pages[0].code_mode = true;
    site.pages[1] = { ...otherPage, code_mode: true };
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');

    // Synchronous, so that a page the old code would suspend on cannot hold the test.
    act(() => {
        buttonNamed('Go to other page').click();
    });
    await tick();
    assert.equal(
        Boolean(buttonNamed('Save page')),
        false,
        'the edit does not follow to the other page',
    );
    assert.deepEqual(writes, []);
});

test('a page renamed elsewhere stays open for the person editing it', async () => {
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');
    site.pages[0] = rulesPage({
        title: 'House rules',
        slug: 'house-rules',
        navigation_slug: 'house-rules',
        expected_revision: 'r2',
    });
    await act(async () => {
        await queryClient.invalidateQueries({ queryKey: ['group-pages'] });
    });
    await tick();
    assert.equal(titleInput()?.value, 'Rules for members', 'the draft is still there');

    await press('Save page');
    assert.match(alertText(), /House rules/);
    await press('Keep my version');
    assert.deepEqual(
        writes.map((write) => [write.id, write.body.expected_revision]),
        [
            [9, 'r1'],
            [9, 'r2'],
        ],
    );
});

test('an edit that was left does not open again on the way back', async () => {
    site.pages[0].code_mode = true;
    site.pages[1] = { ...otherPage, code_mode: true };
    await show();
    await press('Edit page');
    act(() => {
        buttonNamed('Go to other page').click();
    });
    await tick();
    act(() => {
        buttonNamed('Go to the rules').click();
    });
    await tick();
    assert.ok(buttonNamed('Edit page'), 'the page is shown');
    assert.equal(Boolean(titleInput()), false, 'its editor is closed');
});

test('an edit with unsaved text holds the page until it is saved or dropped', async () => {
    await show();
    assert.equal(closingPage(), false, 'a page that is only viewed does not hold the page');
    await press('Edit page');
    assert.equal(closingPage(), false, 'an edit that is not changed does not hold the page');
    await typeInto(titleInput(), 'Rules for members');
    assert.equal(closingPage(), true, 'typed text holds the page');
});

test('Cancel closes an edit that has not been changed', async () => {
    await show();
    await press('Edit page');
    await press('Cancel');
    assert.equal(Boolean(titleInput()), false, 'the edit is closed');
    assert.deepEqual(writes, []);
});

test('Use the latest version asks first, then replaces the draft', async () => {
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');
    site.pages[0] = rulesPage({ title: 'Rules (revised)', expected_revision: 'r2' });
    await press('Save page');
    assert.equal(
        Boolean(alertWith('saved elsewhere while you were editing')),
        true,
        'the newer version is shown',
    );
    await act(async () => {
        buttonNamed('Use the latest version').click();
    });
    await settle();
    const confirm = buttonIn(feedbackRoot(), 'Use the latest version');
    assert.equal(Boolean(confirm), true, 'the choice is confirmed first');
    await act(async () => {
        confirm.click();
    });
    await settle();
    assert.equal(
        titleInput().value,
        'Rules (revised)',
        'the draft is replaced by the latest version',
    );
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1'],
        'nothing more is saved',
    );
});

test('Cancel asks before an edited page is dropped', async () => {
    await show();
    await press('Edit page');
    await typeInto(titleInput(), 'Rules for members');
    await act(async () => {
        buttonNamed('Cancel').click();
    });
    await settle();
    const leave = buttonIn(feedbackRoot(), 'Leave without saving');
    assert.equal(Boolean(leave), true, 'the leaving question is asked first');
    assert.equal(Boolean(titleInput()), true, 'the editor stays open until the member answers');
    await act(async () => {
        leave.click();
    });
    await settle();
    assert.equal(Boolean(titleInput()), false, 'the editor closes once the member agrees');
    assert.deepEqual(writes, [], 'nothing is saved');
});
