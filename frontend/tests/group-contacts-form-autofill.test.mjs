import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The contact form rendered from its real component. The Contacts API is a stand-in that never answers,
// because nothing is saved here. Browsers offer earlier entries in a field unless the field asks them not to,
// so each text field that holds a contact's details must say autocomplete off, including rows the member adds.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const RIGHTS = {
    view: true,
    edit: true,
    manage: false,
    loosen: true,
    add_restrictions: true,
    settings: false,
    via: 'app',
};
const NO_FIELD_TYPES = ['radio', 'checkbox', 'date', 'hidden'];

let dom, ui, root, client, createRootFn;
const previousGlobals = new Map();

const i18n = {
    __: (text) => text,
    _x: (text) => text,
    _n: (one, many, count) => (count === 1 ? one : many),
    sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
    isRTL: () => false,
};

const apiSource = await readFile(path.join(frontend, 'src/api/groupContacts.ts'), 'utf8');
const contactsApi = Object.fromEntries(
    [...apiSource.matchAll(/^export const (\w+)/gm)].map(([, name]) => [
        name,
        () => new Promise(() => {}),
    ]),
);
const feedbackStandIn = {
    confirmDialog: async () => false,
    promptDialog: async () => null,
    toast: { success: () => {}, error: () => {} },
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as ContactForm } from './src/features/groups/contacts/ContactForm';
                export { ContactsContext } from './src/features/groups/contacts/contactsContext';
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
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        contents: 'module.exports = globalThis.contactsApi;',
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
        url: 'https://members.invalid',
    });
    dom.window.wp = { i18n };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        contactsApi,
        feedbackStandIn,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    dom.window.HTMLElement.prototype.scrollIntoView ??= () => {};
    createRootFn = require('react-dom/client').createRoot;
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
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRootFn(dom.window.document.getElementById('root'));
    // Cached data is dropped as soon as nothing shows it, so no cache timer keeps the test running.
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
const contactsContext = () => ({
    groupId: 5,
    base: '/groups/5/contacts',
    currentUserId: 1,
    rights: RIGHTS,
    stages: [{ id: 'identified', label: 'Identified' }],
    entryKinds: ['meeting', 'call'],
    options: {},
    labels: [],
    labelPeople: {},
    showNotice: () => {},
    official: null,
});

async function renderNewContact() {
    await act(() =>
        root.render(
            React.createElement(
                ui.QueryClientProvider,
                { client },
                React.createElement(
                    ui.MemoryRouter,
                    { initialEntries: ['/groups/5/contacts/new'] },
                    React.createElement(
                        ui.ContactsContext.Provider,
                        { value: contactsContext() },
                        React.createElement(ui.ContactForm, {
                            onCancelPath: '/groups/5/contacts',
                            listPath: '/groups/5/contacts',
                        }),
                    ),
                ),
            ),
        ),
    );
    await settle();
}

async function addRow(label) {
    const button = [...dom.window.document.querySelectorAll('button')].find(
        (candidate) => candidate.textContent.trim() === label,
    );
    assert.ok(button, `the form has a button "${label}"`);
    await act(async () => button.click());
    await settle();
}

const textFields = () =>
    [...dom.window.document.querySelectorAll('input[name], textarea[name]')].filter(
        (field) => !NO_FIELD_TYPES.includes(field.type),
    );

test('every text field of a contact asks the browser not to offer earlier entries', async () => {
    await renderNewContact();
    await addRow('Add an email address');
    await addRow('Add a phone number');
    await addRow('Add a web profile');

    const names = textFields().map((field) => field.name);
    for (const expected of [
        'emails.0.email',
        'emails.0.label',
        'phones.0.number',
        'phones.0.label',
        'web_profiles.0.url',
        'web_profiles.0.label',
        'website',
    ]) {
        assert.ok(names.includes(expected), `the form has the field ${expected}`);
    }
    const missing = textFields()
        .filter((field) => field.getAttribute('autocomplete') !== 'off')
        .map((field) => field.name);
    assert.deepEqual(missing, [], 'these fields do not turn browser autofill off');
});
