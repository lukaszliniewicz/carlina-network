import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Run with --test-force-exit (see package.json): a timer the record view starts keeps the process alive after the
// tests have passed, so the runner is asked to exit once they have reported.
// The record's menu as a manager reads it. The Contacts API is a stand-in: the record is read from it, and each
// deletion is recorded. A contact without an email address has nothing to keep out, so it is only deleted for good.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const RIGHTS = {
    view: true,
    edit: true,
    manage: true,
    loosen: true,
    add_restrictions: true,
    settings: true,
    via: 'app',
};
const NO_ADDRESS_ITEM = 'Delete for good…';
const ADDRESS_ITEM = 'Delete and never record again…';

let dom,
    ui,
    root,
    client,
    createRootFn,
    state,
    deletions,
    dialogs,
    contextRights,
    contextSuppression;
const previousGlobals = new Map();

const clone = (value) => structuredClone(value);
const record = (overrides = {}) => ({
    id: 3,
    group_id: 5,
    kind: 'person',
    display_name: 'Ana Ruiz',
    sort_name: 'Ruiz, Ana',
    stage: 'identified',
    affiliation: null,
    primary_email: '',
    labels: [],
    lead_user_id: null,
    next_step_due: null,
    restricted: false,
    level: null,
    updated_at: '2026-12-01 10:00:00',
    deleted_at: null,
    official: null,
    parent: null,
    location: '',
    country: '',
    website: '',
    emails: [],
    phones: [],
    web_profiles: [],
    languages: [],
    contact_guidance: '',
    notes: '',
    sources: '',
    verified_month: '',
    known_by: [],
    next_step: '',
    affiliations: [],
    restrictions: { view: null, edit: null },
    who_can_see: {
        group: { roles: [], users: [] },
        labels: [],
        record: null,
        managers: { roles: [], users: [] },
        always: [],
        kept_from_external: false,
        include_inherited: false,
    },
    can: { edit: true, restrict: true, loosen: true },
    revision: 5,
    created_by: 1,
    created_at: '2026-11-01 10:00:00',
    updated_by: 1,
    deleted_by: null,
    links: [],
    people: {},
    ...overrides,
});

const apiSource = await readFile(path.join(frontend, 'src/api/groupContacts.ts'), 'utf8');
const contactsApi = Object.fromEntries(
    [...apiSource.matchAll(/^export const (\w+)/gm)].map(([, name]) => [
        name,
        () => new Promise(() => {}),
    ]),
);
contactsApi.getContact = async () => clone(state.record);
contactsApi.deleteContact = async (...args) => {
    deletions.push(args);
    return { id: state.record.id, deleted: true, purged: true };
};
const feedbackStandIn = {
    confirmDialog: async (options) => {
        dialogs.push(options);
        return true;
    },
    promptDialog: async () => null,
    toast: { success: () => {}, error: () => {} },
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as ContactRecordView } from './src/features/groups/contacts/ContactRecordView';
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
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        isRTL: () => false,
    };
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
    state = { record: record() };
    deletions = [];
    dialogs = [];
    contextRights = RIGHTS;
    contextSuppression = true;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRootFn(dom.window.document.getElementById('root'));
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
    rights: contextRights,
    stages: [{ id: 'identified', label: 'Identified' }],
    entryKinds: ['meeting', 'call'],
    options: { suppression: contextSuppression },
    labels: [],
    labelPeople: {},
    showNotice: () => {},
    official: null,
});

async function renderRecord() {
    await act(() =>
        root.render(
            React.createElement(
                ui.QueryClientProvider,
                { client },
                React.createElement(
                    ui.MemoryRouter,
                    { initialEntries: ['/groups/5/contacts/3'] },
                    React.createElement(
                        ui.ContactsContext.Provider,
                        { value: contactsContext() },
                        React.createElement(ui.ContactRecordView, {
                            contactId: 3,
                            listPath: '/groups/5/contacts',
                            listState: null,
                        }),
                    ),
                ),
            ),
        ),
    );
    await settle();
}

const moreActions = () => dom.window.document.querySelector('button[aria-label="More actions"]');
async function openMenu() {
    const trigger = moreActions();
    assert.ok(trigger, 'the record has a More actions menu');
    await act(async () => trigger.click());
    await settle();
}
const menuItems = () =>
    [...dom.window.document.querySelectorAll('[role="menuitem"]')].map((item) =>
        item.textContent.trim(),
    );

test('a contact with no email address is offered a plain delete for good, and nothing is promised', async () => {
    await renderRecord();
    await openMenu();
    const items = menuItems();
    assert.ok(
        items.includes(NO_ADDRESS_ITEM),
        `the menu offers "${NO_ADDRESS_ITEM}": ${items.join(' | ')}`,
    );
    assert.ok(!items.includes(ADDRESS_ITEM), 'and does not offer to keep an address out');

    const item = [...dom.window.document.querySelectorAll('[role="menuitem"]')].find(
        (candidate) => candidate.textContent.trim() === NO_ADDRESS_ITEM,
    );
    await act(async () => item.click());
    await settle();
    assert.equal(dialogs.length, 1, 'the deletion is confirmed first');
    assert.ok(
        dialogs[0].message.includes('Nothing prevents someone from entering this person again'),
        'the confirmation says nothing prevents a new entry',
    );
    assert.deepEqual(
        deletions,
        [[5, 3, 5, false, true]],
        'the record is deleted for good, without the promise',
    );
});

test('a contact with an email address is offered to be forgotten, not a plain delete', async () => {
    state.record = record({
        emails: [{ id: 1, email: 'ana@example.org', label: '', is_primary: true }],
    });
    await renderRecord();
    await openMenu();
    const items = menuItems();
    assert.ok(
        items.includes(ADDRESS_ITEM),
        `the menu offers "${ADDRESS_ITEM}": ${items.join(' | ')}`,
    );
    assert.ok(
        !items.includes(NO_ADDRESS_ITEM),
        'and no plain delete, which would keep the address out of nothing',
    );
});

test('a member who may not loosen the directory is not offered a delete for good', async () => {
    contextRights = { ...RIGHTS, loosen: false, manage: false, settings: false };
    await renderRecord();
    await openMenu();
    assert.ok(
        !menuItems().includes(NO_ADDRESS_ITEM),
        'the plain delete is for those who may loosen the directory',
    );
});
