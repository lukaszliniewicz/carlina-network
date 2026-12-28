import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import axios from 'axios';
import React, { act } from 'react';

// The contact editors rendered from their real components. Only the Contacts API is a stand-in,
// and it answers the way the server does: an update names the revision the editor opened, and any
// other current revision is a 409 that leaves the record as the colleague saved it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const { AxiosError } = axios;
const RIGHTS = {
    view: true,
    edit: true,
    manage: false,
    loosen: true,
    add_restrictions: true,
    settings: false,
    via: 'app',
};
// The rights the page is rendered with; a test that needs a group admin sets its own.
let contextRights = RIGHTS;
const STAGES = [
    { id: 'identified', label: 'Identified' },
    { id: 'contacted', label: 'Contacted' },
];
const KINDS = ['meeting', 'call', 'email', 'message', 'event', 'note'];

let dom, ui, root, client, state, calls, createRoot;
// The feedback dialogs are answered by the test: a dialog nobody expected is declined.
let dialogs = [];
let dialogAnswer = false;
const previousGlobals = new Map();

const clone = (value) => structuredClone(value);
const conflict = (current) =>
    new AxiosError('Conflict', 'ERR_BAD_RESPONSE', undefined, undefined, {
        status: 409,
        statusText: 'Conflict',
        headers: {},
        config: {},
        data: {
            code: 'contacts_conflict',
            message: 'Someone else changed this in the meantime.',
            data: { status: 409, current_revision: current },
        },
    });

function freshState() {
    return { record: null, entries: [], labels: [], site: null, readsFail: false };
}

// The stand-in server. Each update is recorded, then checked against the current revision.
const api = {
    getContact: async () => {
        if (state.readsFail)
            throw new AxiosError('Unavailable', 'ERR_BAD_RESPONSE', undefined, undefined, {
                status: 503,
                statusText: 'Service Unavailable',
                headers: {},
                config: {},
                data: { code: 'contacts_unavailable', message: 'The Network did not answer.' },
            });
        return clone(state.record);
    },
    getContactEntries: async () => ({
        items: clone(state.entries),
        total: state.entries.length,
        page: 1,
        per_page: 30,
        has_more: false,
        people: {},
    }),
    getContactLabels: async () => ({ items: clone(state.labels), people: {} }),
    getContactsSiteSettings: async () => clone(state.site),
    updateContact: async (groupId, id, expectedRevision, changes) => {
        calls.push({ target: 'contact', expectedRevision, changes: clone(changes) });
        if (expectedRevision !== state.record.revision) throw conflict(state.record.revision);
        const next = { ...state.record, revision: state.record.revision + 1 };
        for (const [key, value] of Object.entries(changes)) {
            if (key === 'restrictions') next.restrictions = { ...next.restrictions, ...value };
            else next[key] = value;
        }
        state.record = next;
        return clone(next);
    },
    updateContactEntry: async (groupId, entryId, expectedRevision, changes) => {
        calls.push({ target: 'entry', expectedRevision, changes: clone(changes) });
        const index = state.entries.findIndex((entry) => entry.id === entryId);
        if (expectedRevision !== state.entries[index].revision)
            throw conflict(state.entries[index].revision);
        state.entries[index] = {
            ...state.entries[index],
            ...changes,
            revision: state.entries[index].revision + 1,
        };
        return clone(state.entries[index]);
    },
    updateContactLabel: async (groupId, labelId, expectedRevision, rules) => {
        calls.push({ target: 'label', expectedRevision, rules: clone(rules) });
        const index = state.labels.findIndex((label) => label.id === labelId);
        if (expectedRevision !== state.labels[index].revision)
            throw conflict(state.labels[index].revision);
        state.labels[index] = {
            ...state.labels[index],
            ...rules,
            revision: state.labels[index].revision + 1,
        };
        return clone(state.labels[index]);
    },
    deleteContactLabel: async (groupId, labelId, expectedRevision) => {
        calls.push({ target: 'label-delete', expectedRevision });
        const index = state.labels.findIndex((label) => label.id === labelId);
        if (expectedRevision !== state.labels[index].revision)
            throw conflict(state.labels[index].revision);
        state.labels.splice(index, 1);
        return { id: labelId, deleted: true };
    },
    updateContactsSiteSettings: async (expectedRevision, changes) => {
        calls.push({ target: 'site', expectedRevision, changes: clone(changes) });
        if (expectedRevision !== state.site.revision) throw conflict(state.site.revision);
        const next = { ...state.site, revision: state.site.revision + 1 };
        if ('available' in changes) next.available = changes.available;
        if ('agents_site_routes' in changes) next.agents_site_routes = changes.agents_site_routes;
        if ('suppression' in changes)
            next.suppression = { ...next.suppression, enabled: changes.suppression };
        state.site = next;
        return clone(next);
    },
};
// The feedback module answers its dialogs from the test; toasts are not read by any test.
const feedbackStandIn = {
    confirmDialog: async (options) => {
        dialogs.push(options);
        return dialogAnswer;
    },
    promptDialog: async () => null,
    toast: { success: () => {}, error: () => {} },
};
// Every other export of the Contacts API waits for ever: the tests do not read those answers.
const apiSource = await readFile(path.join(frontend, 'src/api/groupContacts.ts'), 'utf8');
const standIn = Object.fromEntries(
    [...apiSource.matchAll(/^export const (\w+)/gm)].map(([, name]) => [
        name,
        api[name] ?? (() => new Promise(() => {})),
    ]),
);

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as ContactForm } from './src/features/groups/contacts/ContactForm';
                export { default as ContactHistory } from './src/features/groups/contacts/ContactHistory';
                export { default as WhoCanSeeSection } from './src/features/groups/contacts/ContactRestrictions';
                export { default as ContactLabelsPage } from './src/features/groups/contacts/ContactLabelsPage';
                export { default as AdminContactsPage } from './src/features/groups/contacts/AdminContactsPage';
                export { ContactsContext } from './src/features/groups/contacts/contactsContext';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter, Route, Routes } from 'react-router';
                export { EditRoute } from './src/features/groups/contacts/ContactsWorkspace';`,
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
        contactsApi: standIn,
        feedbackStandIn,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    // jsdom has no layout, so nothing scrolls.
    dom.window.HTMLElement.prototype.scrollIntoView ??= () => {};
    // React decides how to listen for typing when it loads, so the window has to exist first.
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
    state = freshState();
    calls = [];
    dialogs = [];
    dialogAnswer = false;
    contextRights = RIGHTS;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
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
const text = () => dom.window.document.body.textContent;
const contactsContext = () => ({
    groupId: 5,
    base: '/groups/5/contacts',
    currentUserId: 1,
    rights: contextRights,
    stages: STAGES,
    entryKinds: KINDS,
    options: {},
    labels: [],
    labelPeople: {},
    showNotice: () => {},
    official: null,
});

/** Renders a screen in the providers it reads, or re-renders it with new data in the same place. */
async function render(screen, path = '/') {
    await act(() =>
        root.render(
            React.createElement(
                ui.QueryClientProvider,
                { client },
                React.createElement(
                    ui.MemoryRouter,
                    { initialEntries: [path] },
                    React.createElement(
                        ui.ContactsContext.Provider,
                        { value: contactsContext() },
                        screen,
                    ),
                ),
            ),
        ),
    );
    await settle();
}

const click = async (element) => {
    await act(async () => element.click());
    await settle();
};

const submitForm = async (button) => {
    await act(async () =>
        button.form.dispatchEvent(
            new dom.window.Event('submit', { bubbles: true, cancelable: true }),
        ),
    );
    await settle();
    await settle();
};

function findButton(label) {
    const button = [...dom.window.document.querySelectorAll('button')].find(
        (item) => item.textContent.trim() === label,
    );
    assert.ok(button, `a button reading "${label}"`);
    return button;
}

/** The control a visible label names: its `for` target, or the control inside the label. */
function fieldFor(label) {
    const element = [...dom.window.document.querySelectorAll('label')].find(
        (item) => item.textContent.trim() === label,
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

const radio = (name, value) => {
    const input = dom.window.document.querySelector(`input[name="${name}"][value="${value}"]`);
    assert.ok(input, `the ${value} choice of ${name}`);
    return input;
};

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
    notes: 'Met at the fair.',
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

const entry = (overrides = {}) => ({
    id: 31,
    contact_id: 3,
    occurred_on: '2026-12-01',
    kind: 'call',
    summary: 'Called her',
    participants: [],
    restricted: null,
    level: null,
    links: [],
    can: { edit: true },
    revision: 3,
    created_by: 1,
    created_at: '2026-12-01 10:00:00',
    updated_by: 1,
    updated_at: '2026-12-01 10:00:00',
    ...overrides,
});

const label = (overrides = {}) => ({
    id: 9,
    label: 'Press',
    rank: 0,
    view: null,
    edit: null,
    kept_from_external: false,
    default_person: false,
    default_organisation: false,
    restricting: false,
    count: 2,
    revision: 5,
    ...overrides,
});

const site = (overrides = {}) => ({
    revision: 5,
    available: true,
    schema_current: true,
    schema_missing: [],
    suppression: {
        enabled: false,
        available: true,
        key: 'dedicated',
        dedicated_key_rejected: false,
        kept_out: { site: 0, groups: 0 },
    },
    groups: [],
    totals: { groups_enabled: 0, records: 0, trashed: 0 },
    updated_by: null,
    updated_at: null,
    agents_site_routes: false,
    providers: [{ key: 'pandatask', name: 'Pandatask' }],
    ...overrides,
});

const contactForm = (record) =>
    React.createElement(ui.ContactForm, {
        record,
        onCancelPath: '/groups/5/contacts/3',
        listPath: '/groups/5/contacts',
    });

test('a contact edit that nothing else touched saves under the revision it opened', async () => {
    state.record = record();
    await render(contactForm(state.record));
    setField(fieldFor('Notes'), 'Met at the fair. Send the deck.');
    await submitForm(findButton('Save changes'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5);
    assert.deepEqual(calls[0].changes, { notes: 'Met at the fair. Send the deck.' });
    assert.equal(state.record.notes, 'Met at the fair. Send the deck.');
    assert.equal(state.record.revision, 6);
});

test('a contact edit made from a copy read before a colleague saved is refused, not overwritten', async () => {
    state.record = record();
    await render(contactForm(state.record));
    // The colleague saves a note while the form is open, and the record is read again.
    state.record = { ...state.record, notes: 'Met at the fair. Call on Thursday.', revision: 6 };
    await render(contactForm(state.record));
    setField(fieldFor('Notes'), 'Met at the fair. Send the deck.');
    await submitForm(findButton('Save changes'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5, 'the save names the revision the form opened');
    assert.equal(
        state.record.notes,
        'Met at the fair. Call on Thursday.',
        "the colleague's note is kept",
    );
    assert.ok(text().includes('Someone else changed this contact while you were editing'));
    assert.equal(
        fieldFor('Notes').value,
        'Met at the fair. Send the deck.',
        'what the member typed stays in the form',
    );
});

test('an entry edit sends only what the member changed, under the revision it opened', async () => {
    state.record = record();
    state.entries = [entry()];
    await render(
        React.createElement(ui.ContactHistory, {
            record: state.record,
            adding: false,
            onAddingChange: () => {},
        }),
    );
    await click(findButton('Edit'));
    // A colleague adds to the summary meanwhile, and the history is read again.
    state.entries = [{ ...state.entries[0], summary: 'Called her. Left a message.', revision: 4 }];
    await act(() => client.invalidateQueries({ queryKey: ['group-contacts', 5, 'entries', 3] }));
    await settle();
    setField(fieldFor('Kind'), 'email');
    await submitForm(findButton('Save'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 3, 'the save names the revision the editor opened');
    assert.deepEqual(calls[0].changes, { kind: 'email' });
    assert.equal(state.entries[0].summary, 'Called her. Left a message.');
    assert.ok(text().includes('Someone else changed this entry while you were editing'));
});

test('a limit sends only the audience the member changed, under the revision it opened', async () => {
    state.record = record({ restrictions: { view: null, edit: { roles: [], users: [40] } } });
    await render(React.createElement(ui.WhoCanSeeSection, { record: state.record }));
    await click(findButton('Limit who can see or edit this contact'));
    // A colleague changes who can edit meanwhile, and the record is read again.
    state.record = {
        ...state.record,
        restrictions: { view: null, edit: { roles: [], users: [41] } },
        revision: 6,
    };
    await render(React.createElement(ui.WhoCanSeeSection, { record: state.record }));
    await click(fieldFor('Only some people can see this contact'));
    await click(findButton('Save'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5, 'the save names the revision the editor opened');
    assert.deepEqual(Object.keys(calls[0].changes.restrictions), ['view']);
    assert.deepEqual(state.record.restrictions.edit, { roles: [], users: [41] });
    assert.ok(text().includes('Someone else changed this contact meanwhile'));
});

test('a label edit sends only the rules the manager changed, under the revision it opened', async () => {
    state.labels = [label()];
    await render(React.createElement(ui.ContactLabelsPage));
    const row = [...dom.window.document.querySelectorAll('button[aria-expanded]')].find((item) =>
        item.textContent.includes('Press'),
    );
    assert.ok(row, 'the label row');
    await click(row);
    // A colleague limits the label meanwhile, and the labels are read again.
    state.labels = [label({ revision: 6, view: { roles: [], users: [41] }, restricting: true })];
    await act(() => client.invalidateQueries({ queryKey: ['group-contacts', 5, 'labels'] }));
    await settle();
    await act(() => setField(fieldFor('Name'), 'Press and media'));
    await click(findButton('Save'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5, 'the save names the revision the editor opened');
    assert.deepEqual(calls[0].rules, { label: 'Press and media' });
    assert.deepEqual(state.labels[0].view, { roles: [], users: [41] });
});

test('a label deleted from a copy read before a colleague changed it is refused, not removed', async () => {
    state.labels = [label()];
    await render(React.createElement(ui.ContactLabelsPage));
    const row = [...dom.window.document.querySelectorAll('button[aria-expanded]')].find((item) =>
        item.textContent.includes('Press'),
    );
    assert.ok(row, 'the label row');
    await click(row);
    // A colleague limits the label meanwhile, and the labels are read again.
    state.labels = [label({ revision: 6, view: { roles: [], users: [41] }, restricting: true })];
    await act(() => client.invalidateQueries({ queryKey: ['group-contacts', 5, 'labels'] }));
    await settle();
    // The member confirms the deletion.
    dialogAnswer = true;
    await click(findButton('Delete label'));

    assert.equal(dialogs.length, 1, 'the deletion is confirmed first');
    assert.equal(dialogs[0].title, 'Delete this label?');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5, 'the delete names the revision the editor opened');
    assert.equal(state.labels.length, 1, "the colleague's label is kept");
    assert.deepEqual(state.labels[0].view, { roles: [], users: [41] });
});

async function deleteDialogFor(labelState, rights = RIGHTS) {
    dialogs.length = 0;
    contextRights = rights;
    state.labels = [labelState];
    await render(React.createElement(ui.ContactLabelsPage));
    const row = [...dom.window.document.querySelectorAll('button[aria-expanded]')].find((item) =>
        item.textContent.includes(labelState.label),
    );
    assert.ok(row, 'the label row');
    await click(row);
    await click(findButton('Delete label'));
    assert.equal(dialogs.length, 1, 'the deletion is confirmed first');
    return dialogs[0].message;
}

test('deleting a label kept from agents says that agents will read its contacts and their history', async () => {
    // Only a group admin sees the delete of a label kept from agents.
    const message = await deleteDialogFor(
        label({ kept_from_external: true, restricting: true, count: 3 }),
        { ...RIGHTS, settings: true },
    );
    assert.ok(message.includes('3 contacts have this label'), 'the number of contacts');
    assert.ok(message.includes('Agents and connected apps will be able to read'), 'agents');
    assert.ok(message.includes('history entries'), 'the history entries');
});

test('deleting a label that limits editing says who gains the right to edit', async () => {
    const message = await deleteDialogFor(
        label({ edit: { roles: [], users: [41] }, restricting: true, count: 1 }),
    );
    assert.ok(message.includes('1 contact has this label'), 'the number of contacts');
    assert.ok(message.includes('editable by everyone'), 'the editing release');
    assert.ok(!message.includes('visible to everyone'), 'the sight is not named');
    assert.ok(!message.includes('Agents'), 'agents are not named');
});

test('an edit keeps its form and the text typed in it when a refresh of the record fails', async () => {
    state.record = record();
    const id = state.record.id;
    await render(
        React.createElement(
            ui.Routes,
            null,
            React.createElement(ui.Route, {
                path: '/groups/5/contacts/:contactId/edit',
                element: React.createElement(ui.EditRoute),
            }),
        ),
        `/groups/5/contacts/${id}/edit`,
    );
    await act(() => setField(fieldFor('Notes'), 'Met at the fair. Send the deck.'));
    // The next read of the record fails while the form is open.
    state.readsFail = true;
    await act(() => client.invalidateQueries({ queryKey: ['group-contacts', 5, 'record', id] }));
    await settle();

    assert.equal(fieldFor('Notes').value, 'Met at the fair. Send the deck.');
    assert.equal(calls.length, 0, 'nothing is saved by the failed read');
});

test('a site switch saves only the switch the administrator touched, under the revision it opened', async () => {
    state.site = site();
    await render(React.createElement(ui.AdminContactsPage));
    await click(radio('suppression', 'on'));
    // Another administrator switches the offer off meanwhile, and the settings are read again.
    state.site = { ...state.site, available: false, revision: 6 };
    await act(() => client.invalidateQueries({ queryKey: ['admin-contacts-settings'] }));
    await settle();
    await submitForm(findButton('Save settings'));

    assert.equal(calls.length, 1);
    assert.equal(calls[0].expectedRevision, 5, 'the save names the revision the form opened');
    assert.deepEqual(calls[0].changes, { suppression: true });
    assert.equal(state.site.available, false, "the other administrator's switch is kept");
});

test('after a save the site settings form names the revision the server answered with', async () => {
    state.site = site();
    await render(React.createElement(ui.AdminContactsPage));
    await click(radio('suppression', 'on'));
    await submitForm(findButton('Save settings'));
    await click(radio('agents', 'on'));
    await submitForm(findButton('Save settings'));

    assert.equal(calls.length, 2);
    assert.equal(calls[0].expectedRevision, 5);
    assert.equal(calls[1].expectedRevision, 6, 'the second save names the saved revision');
    assert.deepEqual(calls[1].changes, { agents_site_routes: true });
    assert.equal(state.site.agents_site_routes, true);
});
