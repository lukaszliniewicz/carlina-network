import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The admin page editor shows a newer version beside a draft that was refused as changed elsewhere,
// and saves nothing over it until the member chooses. An edited page is held until it is saved or dropped.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const home = { slug: 'home', name: 'Home', is_native: true, link: '/groups/board/' };
const group = { id: 7, slug: 'board', name: 'Board', nav_items: [home] };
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
    status: 'draft',
    parent_id: 0,
    custom_link: '',
    link: '/groups/board/rules/',
    is_native: false,
    expected_revision: 'r1',
    modified_at: '2026-12-20T10:00:00+00:00',
    ...overrides,
});

let dom, app, root, container, createRoot, queryClient, site, writes;

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

// The server keeps the page's revision; a save that names another revision is refused as changed.
async function adapter(config) {
    const url = String(config.url);
    if (url.endsWith('iarf/v1/groups/7/pages/manage')) {
        return respond(config, 200, structuredClone(site.pages));
    }
    if (url.endsWith('/revisions')) return respond(config, 200, []);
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
            expected_revision: `${page.expected_revision}+`,
        });
        return respond(config, 200, page);
    }
    return respond(config, 404, { code: 'rest_no_route' });
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const settle = () =>
    act(async () => {
        await tick(150);
    });
const buttonIn = (scope, name) =>
    [...scope.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const feedbackRoot = () => document.getElementById('iarf-feedback-root');
const alertWith = (text) =>
    [...document.querySelectorAll('[role="alert"], [aria-live="assertive"]')].find((element) =>
        element.textContent.includes(text),
    ) ?? null;
const titleInput = () => {
    const label = [...container.querySelectorAll('label')].find(
        (element) => element.textContent.trim() === 'Navigation Title',
    );
    return label?.nextElementSibling ?? null;
};
const editButtonFor = (title) =>
    [...container.querySelectorAll('button')].find(
        (button) =>
            button.textContent.trim() === 'Edit' &&
            button.previousElementSibling?.textContent.trim() === title,
    ) ?? null;
const closingPage = () => {
    const event = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
};

async function press(name) {
    const button = buttonIn(container, name);
    assert.ok(button, `the ${name} button is shown`);
    await act(async () => {
        button.click();
    });
    await settle();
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

async function show() {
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
                    { element: React.createElement(app.Outlet, { context: { group } }) },
                    React.createElement(app.Route, {
                        path: '/groups/board/manage/pages',
                        element: React.createElement(app.GroupManagePages, { groupId: 7 }),
                    }),
                ),
            ),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

async function openRulesEditor() {
    const edit = editButtonFor('Rules');
    assert.ok(edit, 'the Rules page has an Edit button');
    await act(async () => {
        edit.click();
    });
    await tick();
}

// A published page is listed in the navigation, where its Edit button is named for the page.
async function openPublishedRulesEditor() {
    const edit = [...container.querySelectorAll('button')].find(
        (button) => button.getAttribute('aria-label') === 'Edit Rules',
    );
    assert.ok(edit, 'the published Rules page has an Edit button');
    await act(async () => {
        edit.click();
    });
    await tick();
}

// Opens the editor, types a change, and has the server move on to a newer revision before the save.
async function refusedSave() {
    await show();
    await openRulesEditor();
    await typeInto(titleInput(), 'Rules for members');
    site.pages[0] = rulesPage({ title: 'Rules (revised)', expected_revision: 'r2' });
    await press('Save and publish');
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
                export { default as GroupManagePages } from './features/groups/components/GroupManagePages.tsx';
                export { default as client } from './api/client.ts';
                export { installUnsavedWorkGuard } from './shared/unsaved/unsavedWork.ts';
                export { mountFeedbackSystem } from './shared/feedback/index.ts';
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
    app.installUnsavedWorkGuard();
    container = document.createElement('div');
    document.body.append(container);
    // Mounted after the app container, so the feedback dialog's buttons come last in the document.
    app.mountFeedbackSystem();
    root = createRoot(container);
});

beforeEach(async () => {
    site = { pages: [rulesPage()] };
    group.nav_items = [home];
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

test('a save refused as changed elsewhere shows the newer version beside the draft, and waits for a choice', async () => {
    await refusedSave();
    const panel = alertWith('saved elsewhere while you were editing');
    assert.equal(Boolean(panel), true, 'the newer version is shown beside the draft');
    assert.match(panel.textContent, /Rules \(revised\)/);
    assert.equal(
        buttonIn(container, 'Save and publish').disabled,
        true,
        'saving waits for the choice',
    );
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1'],
        'nothing is saved over the newer version',
    );
    assert.equal(titleInput().value, 'Rules for members', 'the draft is still here');
});

test('Keep my version saves the draft over the newer version, knowingly', async () => {
    await refusedSave();
    await press('Keep my version');
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1', 'r2'],
        'the draft is saved over the latest revision',
    );
    assert.equal(site.pages[0].title, 'Rules for members');
    assert.equal(Boolean(titleInput()), false, 'the editor closes after the save');
});

test('Use the latest version asks first, then replaces the draft', async () => {
    await refusedSave();
    assert.equal(
        Boolean(alertWith('saved elsewhere while you were editing')),
        true,
        'the newer version is shown',
    );
    await press('Use the latest version');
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
    assert.equal(
        Boolean(alertWith('saved elsewhere while you were editing')),
        false,
        'the newer version panel closes',
    );
    assert.deepEqual(
        writes.map((write) => write.body.expected_revision),
        ['r1'],
        'nothing is saved',
    );
});

test('an edited page is held until it is saved or dropped', async () => {
    await show();
    await openRulesEditor();
    assert.equal(closingPage(), false, 'an editor with no changes does not hold the page');
    await typeInto(titleInput(), 'Rules for members');
    assert.equal(closingPage(), true, 'typed text holds the page');
});

test('Cancel asks before an edited page is dropped', async () => {
    await show();
    await openRulesEditor();
    await typeInto(titleInput(), 'Rules for members');
    await press('Cancel');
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

// The editor's draft button sits just before its publish button; the list has its own Unpublish controls.
const draftButton = () => buttonIn(container, 'Save and publish')?.previousElementSibling;
const pressDraftButton = async () => {
    const button = draftButton();
    assert.ok(button, 'the editor has a draft button');
    await act(async () => {
        button.click();
    });
    await settle();
};

test('a published page is taken offline by a draft save only once that is confirmed', async () => {
    site = { pages: [rulesPage({ status: 'publish' })] };
    group.nav_items = [home, { id: 9, slug: 'rules', name: 'Rules', link: '/groups/board/rules/' }];
    await show();
    await openPublishedRulesEditor();
    assert.equal(draftButton().textContent.trim(), 'Unpublish', 'the button says what it does');
    await pressDraftButton();
    assert.equal(writes.length, 0, 'nothing is saved before the question is answered');
    const confirm = buttonIn(feedbackRoot(), 'Unpublish page');
    assert.equal(Boolean(confirm), true, 'the question names the action');
    await act(async () => {
        confirm.click();
    });
    await settle();
    assert.equal(writes.length, 1, 'the page is saved once');
    assert.equal(writes[0].body.status, 'draft');
});

test('cancelling the question leaves the published page as it is', async () => {
    site = { pages: [rulesPage({ status: 'publish' })] };
    group.nav_items = [home, { id: 9, slug: 'rules', name: 'Rules', link: '/groups/board/rules/' }];
    await show();
    await openPublishedRulesEditor();
    await pressDraftButton();
    const cancel = buttonIn(feedbackRoot(), 'Cancel');
    assert.equal(Boolean(cancel), true, 'the question can be cancelled');
    await act(async () => {
        cancel.click();
    });
    await settle();
    assert.equal(writes.length, 0, 'the page stays published');
});

test('a draft page is saved as a draft without any question', async () => {
    await show();
    await openRulesEditor();
    assert.equal(draftButton().textContent.trim(), 'Save draft');
    await pressDraftButton();
    assert.equal(writes.length, 1);
    assert.equal(writes[0].body.status, 'draft');
    assert.equal(document.body.textContent.includes('Unpublish this page?'), false);
});

// A field is named by its label: the label's text is what a screen reader announces for the control.
const namedBy = (name) => {
    const control = container.querySelector(`[name="${name}"]`);
    assert.ok(control, `the page editor has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.trim());
};

test('the page editor names its fields by their labels', async () => {
    await show();
    await openRulesEditor();
    assert.deepEqual(namedBy('title'), ['Navigation Title']);
    assert.deepEqual(namedBy('parent_id'), ['Parent Menu (Optional)']);
    const editable = container.querySelector('[aria-multiline="true"]');
    assert.equal(editable?.getAttribute('aria-label'), 'Content', 'the editor is named Content');
    assert.deepEqual(namedBy('navigation_slug'), ['Page address']);
});
