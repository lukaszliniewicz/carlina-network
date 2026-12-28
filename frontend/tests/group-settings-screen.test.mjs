import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The group settings screen itself, over a stand-in for the API module.
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const group = {
    id: 7,
    slug: 'choir',
    name: 'Choir',
    description: { raw: 'Weekly' },
    status: 'hidden',
};
const stored = {
    name: 'Choir',
    description: 'Weekly',
    status: 'hidden',
    features: [
        {
            id: 'tasks',
            label: 'Tasks',
            description: 'Adds a board of tasks for the group.',
            value: true,
        },
    ],
};

let dom, screen, root, client, saved, loadSettings, createRoot;
let parentOptions = [];
let parentRequests = [];
let questions = [];
let answer = true;
const previousGlobals = new Map();

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as Settings } from './src/features/groups/components/GroupManageSettings';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                `,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'api-stand-in',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        contents:
                            name === 'feedback'
                                ? 'module.exports = globalThis.groupSettingsFeedback;'
                                : 'module.exports = globalThis.groupSettingsApi;',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid',
    });
    const api = {
        getGroupSettings: () => loadSettings(),
        getGroupParentOptions: async () => parentOptions.map((option) => ({ ...option })),
        requestGroupParent: async (id, parentId) => void parentRequests.push(parentId),
        updateGroupSettings: async (id, data) => void saved.push(data),
    };
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text) => text,
        isRTL: () => false,
    };
    dom.window.wp = { i18n };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        groupSettingsApi: api,
        groupSettingsFeedback: {
            toast: { success() {}, error() {} },
            confirmDialog: async (options) => {
                questions.push(options);
                return answer;
            },
        },
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    // React decides how to listen for typing when it loads, so the window has to exist first.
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
    client?.clear();
    saved = [];
    parentOptions = [];
    parentRequests = [];
    questions = [];
    answer = true;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    client = new screen.QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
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
const show = async () => {
    await act(() =>
        root.render(
            React.createElement(
                screen.QueryClientProvider,
                { client },
                React.createElement(screen.Settings, { group }),
            ),
        ),
    );
    await settle();
};
const submit = async () => {
    await act(() =>
        page()
            .querySelector('form')
            .dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true })),
    );
    await settle();
};

test('settings that did not load show a retry instead of a form, and the retry brings the form', async () => {
    loadSettings = async () => Promise.reject(new Error('offline'));
    await show();
    assert.equal(Boolean(page().querySelector('form')), false, 'nothing can be saved');
    assert.ok(Boolean(page().querySelector('[role="alert"]')), 'the failure is announced');

    loadSettings = async () => stored;
    await act(() => page().querySelector('button').click());
    await settle();
    assert.ok(Boolean(page().querySelector('form')), 'the form opens once the settings are there');
});

test('a Save sends only what the person changed, so a hidden group stays hidden', async () => {
    loadSettings = async () => stored;
    await show();
    const name = page().querySelector('input[name="name"]');
    await act(() => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLInputElement.prototype, 'value').set.call(
            name,
            'Chamber choir',
        );
        name.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
    await submit();
    assert.deepEqual(saved, [{ name: 'Chamber choir' }]);
});

test('a refresh that fails later leaves the open form in place', async () => {
    loadSettings = async () => stored;
    await show();
    loadSettings = async () => Promise.reject(new Error('offline'));
    await act(() =>
        client.invalidateQueries({ queryKey: ['group-settings', group.id] }).catch(() => {}),
    );
    await settle();
    assert.ok(Boolean(page().querySelector('form')));
});

// A field is named by its label: the label's text is what a screen reader announces for the control.
const namedBy = (name) => {
    const control = page().querySelector(`[name="${name}"]`);
    assert.ok(control, `the form has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.trim());
};

test('each setting is named by its label, and the features are a group with a name', async () => {
    loadSettings = async () => stored;
    await show();
    assert.deepEqual(namedBy('name'), ['Group Name']);
    assert.deepEqual(namedBy('description'), ['Description']);
    assert.deepEqual(namedBy('status'), ['Privacy Status']);
    const features = page().querySelector('fieldset');
    assert.equal(features?.querySelector('legend')?.textContent.trim(), 'Features');
});

const chooseStatus = async (value) => {
    const select = page().querySelector('select[name="status"]');
    assert.ok(select, 'the form has a privacy field');
    await act(() => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLSelectElement.prototype, 'value').set.call(
            select,
            value,
        );
        select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
};

test('the privacy options are explained, and making a hidden group public is asked about first', async () => {
    loadSettings = async () => stored;
    await show();
    assert.match(page().textContent, /Anyone can see and join/);
    assert.match(page().textContent, /Only invited members can see/);
    await chooseStatus('public');
    answer = false;
    await submit();
    assert.equal(questions.length, 1, 'the change is asked about');
    assert.match(questions[0].message, /anyone can see this group/i);
    assert.deepEqual(saved, [], 'a change that is not confirmed is not saved');
    answer = true;
    await submit();
    assert.deepEqual(saved, [{ status: 'public' }], 'the confirmed change is saved');
});

test('making a public group hidden is saved without a question', async () => {
    loadSettings = async () => ({ ...stored, status: 'public' });
    await show();
    await chooseStatus('hidden');
    await submit();
    assert.equal(questions.length, 0);
    assert.deepEqual(saved, [{ status: 'hidden' }]);
});

test('a group feature shows its line about what it adds, under its label', async () => {
    loadSettings = async () => stored;
    await show();
    const option = [...page().querySelectorAll('label')].find((label) =>
        label.textContent.includes('Tasks'),
    );
    assert.ok(option, 'the feature has a checkbox');
    assert.match(option.textContent, /Tasks\s*Adds a board of tasks for the group\./);
});

/** Types into a field the way a person does, so the form sees the change. */
const typeInto = (selector, value) => {
    const control = page().querySelector(selector);
    const prototype =
        control.tagName === 'TEXTAREA'
            ? dom.window.HTMLTextAreaElement.prototype
            : dom.window.HTMLInputElement.prototype;
    return act(() => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(control, value);
        control.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
};

test('typed text stays when a parent-group action changes the settings the page shows', async () => {
    loadSettings = async () => stored;
    await show();
    await typeInto('input[name="name"]', 'Chamber choir');
    await typeInto('textarea[name="description"]', 'Rehearses on Tuesdays.');
    // Once a parent group is requested, the server sends settings that differ from those shown.
    loadSettings = async () => ({
        ...stored,
        hierarchy: {
            parent_relationships: [
                { id: 12, parent_group: { id: 12, name: 'Operations' }, status: 'pending' },
            ],
            incoming_parent_requests: [],
            subgroups: [],
        },
    });
    await act(() => client.invalidateQueries({ queryKey: ['group-settings', group.id] }));
    await settle();
    assert.equal(page().querySelector('input[name="name"]').value, 'Chamber choir');
    assert.equal(
        page().querySelector('textarea[name="description"]').value,
        'Rehearses on Tuesdays.',
    );
});

const choose = (selector, value) => {
    const control = page().querySelector(selector);
    return act(() => {
        Object.getOwnPropertyDescriptor(dom.window.HTMLSelectElement.prototype, 'value').set.call(
            control,
            value,
        );
        control.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
};

const clickButton = (label) => {
    const button = [...page().querySelectorAll('button')].find(
        (item) => item.textContent.trim() === label,
    );
    assert.ok(button, `a button labelled "${label}"`);
    return act(() => button.click());
};

test('typed text stays through choosing and adding a parent group', async () => {
    parentOptions = [{ id: 12, name: 'Operations' }];
    loadSettings = async () => stored;
    await show();
    await typeInto('input[name="name"]', 'Chamber choir');
    await typeInto('textarea[name="description"]', 'Rehearses on Tuesdays.');
    await choose('select[aria-label="Parent Group"]', '12');
    await clickButton('Add Parent');
    await settle();
    assert.deepEqual(parentRequests, [12], 'the parent request was sent');
    assert.equal(page().querySelector('input[name="name"]').value, 'Chamber choir');
    assert.equal(
        page().querySelector('textarea[name="description"]').value,
        'Rehearses on Tuesdays.',
    );
});
