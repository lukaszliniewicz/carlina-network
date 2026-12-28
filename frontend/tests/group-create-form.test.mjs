import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The create-group form rendered from its real component, with validation through the zod
// resolver. Only the groups API and the toast are stand-ins. A refused form sends nothing, the
// chosen parent reaches the API as a number, and a group without a parent asks for none.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

let dom, ui, root, client, calls, parentOptions, createResult, createRoot;
let toasts, createGate, createFailure, parentFailure;
const previousGlobals = new Map();

const groupsApi = {
    getCreateGroupParentOptions: async () => parentOptions.map((option) => ({ ...option })),
    createGroup: async (data) => {
        calls.push({ name: 'createGroup', args: [structuredClone(data)] });
        if (createGate) await createGate;
        if (createFailure) throw createFailure;
        return { ...createResult };
    },
    requestGroupParent: async (id, parentId) => {
        calls.push({ name: 'requestGroupParent', args: [id, parentId] });
        if (parentFailure) throw parentFailure;
        return {};
    },
};
const feedbackStandIn = {
    toast: {
        success(message) {
            toasts.push({ kind: 'success', message });
        },
        info(message) {
            toasts.push({ kind: 'info', message });
        },
        warning(message) {
            toasts.push({ kind: 'warning', message });
        },
        error(message) {
            toasts.push({ kind: 'error', message });
        },
    },
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupCreate } from './src/features/groups/pages/GroupCreate';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Route, Routes, useParams } from 'react-router';`,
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
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'api-stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'api-stand-in' }, () => ({
                        contents: 'module.exports = globalThis.groupsApi;',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'feedback-stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'feedback-stand-in' }, () => ({
                        contents: 'module.exports = globalThis.feedbackStandIn;',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/groups/new',
    });
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text) => text,
        isRTL: () => false,
    };
    dom.window.wp = { i18n };
    dom.window.IARF_Settings = { app_root: '/network' };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        groupsApi,
        feedbackStandIn,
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
    ui = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    client?.clear();
    calls = [];
    toasts = [];
    createGate = null;
    createFailure = null;
    parentFailure = null;
    parentOptions = [{ id: 12, name: 'Operations' }];
    createResult = { id: 42, slug: 'climate-action' };
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    client = new ui.QueryClient({
        defaultOptions: {
            queries: { retry: false, gcTime: 0 },
            mutations: { retry: false, gcTime: 0 },
        },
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
const text = () => dom.window.document.body.textContent;

async function render() {
    await act(() =>
        root.render(
            React.createElement(
                ui.QueryClientProvider,
                { client },
                React.createElement(
                    ui.MemoryRouter,
                    { initialEntries: ['/network/groups/new'] },
                    React.createElement(
                        ui.Routes,
                        null,
                        React.createElement(ui.Route, {
                            path: '/network/groups/new',
                            element: React.createElement(ui.GroupCreate),
                        }),
                        React.createElement(ui.Route, {
                            path: '/network/groups/:slug',
                            element: React.createElement(OpenedGroup),
                        }),
                    ),
                ),
            ),
        ),
    );
    await settle();
}

/** Where the page opens a group it has created. */
function OpenedGroup() {
    const { slug } = ui.useParams();
    return React.createElement('p', null, `Opened group ${slug}`);
}

/** The control a visible label names: its `for` target, or the control beside it. */
function fieldFor(label) {
    const element = [...dom.window.document.querySelectorAll('label')].find(
        (item) => item.textContent.replace(/\s+/g, ' ').trim() === label,
    );
    assert.ok(element, `a field labelled "${label}"`);
    const control =
        (element.htmlFor && dom.window.document.getElementById(element.htmlFor)) ||
        element.querySelector('input, textarea, select') ||
        element.parentElement.querySelector('input, textarea, select');
    assert.ok(control, `a control for "${label}"`);
    return control;
}

function setField(control, value) {
    const prototype =
        control.tagName === 'SELECT'
            ? dom.window.HTMLSelectElement.prototype
            : control.tagName === 'TEXTAREA'
              ? dom.window.HTMLTextAreaElement.prototype
              : dom.window.HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(prototype, 'value').set.call(control, value);
    control.dispatchEvent(
        new dom.window.Event(control.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }),
    );
}

async function submit() {
    const button = [...dom.window.document.querySelectorAll('button')].find(
        (item) => item.textContent.trim() === 'Create Group',
    );
    assert.ok(button?.form, 'the Create Group button sits in the form');
    await act(async () =>
        button.form.dispatchEvent(
            new dom.window.Event('submit', { bubbles: true, cancelable: true }),
        ),
    );
    await settle();
    await settle();
}

/** Sends the form's submit, for a click made while the button already says Creating. */
async function submitForm() {
    const form = dom.window.document.querySelector('form');
    assert.ok(form, 'the create-group form is on the page');
    await act(async () =>
        form.dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true })),
    );
    await settle();
}

function fillGroup() {
    setField(fieldFor('Group Name *'), 'Climate action');
    setField(fieldFor('Description *'), 'Practical steps for members.');
}

test('a refused create-group form shows what is missing and sends nothing', async () => {
    await render();
    await submit();
    assert.match(text(), /Name is required/);
    assert.match(text(), /Description is required/);
    assert.deepEqual(calls, []);
});

test('a parent group chosen in the form reaches the API as a number', async () => {
    await render();
    setField(fieldFor('Group Name *'), 'Climate action');
    setField(fieldFor('Description *'), 'Practical steps for members.');
    setField(fieldFor('Privacy Status'), 'private');
    setField(fieldFor('Parent Group'), '12');
    await submit();
    assert.deepEqual(
        calls.map((call) => call.name),
        ['createGroup', 'requestGroupParent'],
    );
    assert.deepEqual(calls[0].args[0], {
        name: 'Climate action',
        description: 'Practical steps for members.',
        status: 'private',
    });
    assert.deepEqual(calls[1].args, [42, 12]);
    assert.equal(typeof calls[1].args[1], 'number');
});

test('a group created without a parent asks for none and keeps the default status', async () => {
    await render();
    setField(fieldFor('Group Name *'), 'Walking group');
    setField(fieldFor('Description *'), 'Weekly walks.');
    await submit();
    assert.deepEqual(
        calls.map((call) => call.name),
        ['createGroup'],
    );
    assert.deepEqual(calls[0].args[0], {
        name: 'Walking group',
        description: 'Weekly walks.',
        status: 'public',
    });
});

// A field is named by its label: the label's text is what a screen reader announces for the control.
const namedBy = (name) => {
    const control = dom.window.document.querySelector(`[name="${name}"]`);
    assert.ok(control, `the form has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.replace(/\s*\*\s*$/, '').trim());
};

test('each field of the create-group form is named by its label', async () => {
    await render();
    assert.deepEqual(namedBy('name'), ['Group Name']);
    assert.deepEqual(namedBy('description'), ['Description']);
    assert.deepEqual(namedBy('status'), ['Privacy Status']);
    assert.deepEqual(namedBy('parent_group_id'), ['Parent Group']);
});

test('a second click while the group is being created sends nothing more', async () => {
    let release;
    createGate = new Promise((resolve) => {
        release = resolve;
    });
    await render();
    fillGroup();
    await submit();
    await submitForm();
    const button = [...dom.window.document.querySelectorAll('button')].find(
        (item) => item.type === 'submit',
    );
    assert.equal(button.disabled, true, 'the button is disabled while the group is being created');
    assert.match(button.textContent, /Creating/);
    release();
    await settle();
    assert.deepEqual(
        calls.map((call) => call.name),
        ['createGroup'],
        'one group is created, and no parent is asked for',
    );
    assert.match(text(), /Opened group climate-action/);
});

test('a parent request refused after the group is made opens the new group and says only that', async () => {
    parentFailure = new Error('The parent group refused the request.');
    await render();
    fillGroup();
    setField(fieldFor('Parent Group'), '12');
    await submit();
    assert.deepEqual(
        calls.map((call) => call.name),
        ['createGroup', 'requestGroupParent'],
    );
    assert.match(text(), /Opened group climate-action/);
    assert.deepEqual(toasts, [
        {
            kind: 'error',
            message: 'The group was created, but its parent group could not be requested.',
        },
    ]);
});

test('a failed create keeps the form, sends no parent request and says the group was not created', async () => {
    // A failure with no message of its own gets the screen's sentence, not a message it cannot use.
    createFailure = new Error('');
    await render();
    fillGroup();
    setField(fieldFor('Parent Group'), '12');
    await submit();
    assert.deepEqual(
        calls.map((call) => call.name),
        ['createGroup'],
    );
    assert.deepEqual(toasts, [
        {
            kind: 'error',
            message: 'Failed to create group. You may not have permission.',
        },
    ]);
    assert.equal(text().includes('Opened group'), false);
    assert.match(text(), /Create Group/);
});
