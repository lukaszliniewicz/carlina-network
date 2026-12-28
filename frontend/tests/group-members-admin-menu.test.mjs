import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The group members screen with its real menu, over stand-ins for the API and the confirmation dialog.
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const group = {
    id: 7,
    slug: 'choir',
    name: 'Choir',
    creator_id: 9,
    is_subgroup: false,
    user_status: { is_admin: true },
};
const members = [
    { id: 2, name: 'Ada Lovelace', slug: 'ada', is_admin: false, is_mod: false },
    { id: 3, name: 'Bea Brown', slug: 'bea', is_admin: true, is_mod: false },
    {
        id: 4,
        name: 'Cy Carter',
        slug: 'cy',
        is_admin: false,
        is_mod: false,
        membership_source: {
            inherited_only: true,
            inherited: false,
            inherited_from: [{ id: 11, name: 'Parent Choir' }],
        },
    },
    { id: 5, name: 'Di Dahl', slug: 'di', is_admin: false, is_mod: true },
];

// What the members API was asked for, what changed, and the answers the dialog will give.
const harness = { promotions: [], removals: [], confirms: [], answers: [] };
const groupMembersApi = {
    get: async () => ({ data: members, headers: { 'x-wp-total': String(members.length) } }),
    promote: async (groupId, userId, role) => {
        harness.promotions.push([groupId, userId, role]);
        return { success: true };
    },
    remove: async (groupId, userId) => {
        harness.removals.push([groupId, userId]);
        return { success: true };
    },
    confirm: (options) => {
        harness.confirms.push(options);
        return Promise.resolve(harness.answers.shift() ?? false);
    },
};

const standIns = {
    '@/api': `export default { get: (url, config) => globalThis.groupMembersApi.get(url, config) };
        export const promoteGroupMember = (...args) => globalThis.groupMembersApi.promote(...args);
        export const removeGroupMember = (...args) => globalThis.groupMembersApi.remove(...args);`,
    '@/shared/feedback': `export const confirmDialog = (options) => globalThis.groupMembersApi.confirm(options);
        export const promptDialog = async () => null;
        export const mountFeedbackSystem = () => {};
        export const toast = { error() {}, success() {}, info() {}, warning() {} };`,
};

const compiled = await build({
    stdin: {
        contents: `export { default as GroupMembers } from './src/features/groups/pages/GroupMembers';
            export { RouteLoadingSessionProvider } from './src/shared/components/RouteLoadingSessionProvider';
            export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            export { MemoryRouter, Outlet, Route, Routes } from 'react-router';`,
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
            name: 'group-members-stand-ins',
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
        groupMembersApi,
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
    harness.promotions.length = 0;
    harness.removals.length = 0;
    harness.confirms.length = 0;
    harness.answers.length = 0;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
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
const listed = () => page().textContent.includes('Ada Lovelace');
const trigger = (name) => page().querySelector(`button[aria-label="Actions for ${name}"]`);
const openMenu = async (name) => {
    await act(() => trigger(name).click());
    await settle();
    return page().querySelector('[role="menu"]');
};
const menuItems = () =>
    [...page().querySelectorAll('[role="menuitem"]')].map((item) => item.textContent.trim());
const choose = async (label) => {
    const item = [...page().querySelectorAll('[role="menuitem"]')].find(
        (candidate) => candidate.textContent.trim() === label,
    );
    assert.ok(item, `the menu offers ${label}`);
    await act(() => item.click());
    await settle();
};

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
                        { initialEntries: ['/groups/choir/members'] },
                        React.createElement(
                            screen.Routes,
                            null,
                            React.createElement(
                                screen.Route,
                                {
                                    path: '/groups/choir',
                                    element: React.createElement(screen.Outlet, {
                                        context: { group },
                                    }),
                                },
                                React.createElement(screen.Route, {
                                    path: 'members',
                                    element: React.createElement(screen.GroupMembers),
                                }),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    );
    for (let attempt = 0; attempt < 20 && !listed(); attempt += 1) await settle();
    assert.ok(listed(), 'the members are listed');
};

test('each member card has one menu button with the roles the person does not have', async () => {
    await show();
    const ada = trigger('Ada Lovelace');
    assert.equal(ada?.getAttribute('aria-haspopup'), 'menu', 'the button opens a menu');
    assert.equal(ada.getAttribute('aria-expanded'), 'false');

    await openMenu('Ada Lovelace');
    assert.deepEqual(
        menuItems(),
        ['Make Admin', 'Make Moderator', 'Remove'],
        'a member can be given either role or removed',
    );
    await act(() =>
        page()
            .querySelector('[role="menu"]')
            .dispatchEvent(
                new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
            ),
    );

    await openMenu('Bea Brown');
    assert.deepEqual(menuItems(), ['Make Moderator', 'Demote', 'Remove']);
    await act(() =>
        page()
            .querySelector('[role="menu"]')
            .dispatchEvent(
                new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
            ),
    );

    await openMenu('Cy Carter');
    assert.deepEqual(
        menuItems(),
        ['Make Admin', 'Make Moderator'],
        'a member who only inherits the membership cannot be removed here',
    );
});

test('making an admin asks first, names the person and the role, and changes nothing on no', async () => {
    await show();
    harness.answers.push(false);
    await openMenu('Ada Lovelace');
    await choose('Make Admin');

    assert.equal(harness.confirms.length, 1);
    assert.match(harness.confirms[0].title, /Ada Lovelace/, 'the dialog names the person');
    assert.match(harness.confirms[0].title, /admin/, 'the dialog names the role');
    assert.deepEqual(harness.promotions, [], 'the role is not changed before the person confirms');
});

test('making an admin changes the role once it is confirmed', async () => {
    await show();
    harness.answers.push(true);
    await openMenu('Ada Lovelace');
    await choose('Make Admin');
    assert.deepEqual(harness.promotions, [[7, 2, 'admin']]);
});

test('demoting an admin asks first, names the person and the role, then sends the member role', async () => {
    await show();
    harness.answers.push(true);
    await openMenu('Bea Brown');
    await choose('Demote');

    assert.match(harness.confirms[0].title, /Bea Brown/);
    assert.match(harness.confirms[0].title, /admin/);
    assert.deepEqual(harness.promotions, [[7, 3, 'member']]);
});

test('a moderator can be made an ordinary member again, and an admin a moderator', async () => {
    await show();
    harness.answers.push(true, true);
    await openMenu('Di Dahl');
    assert.deepEqual(menuItems(), ['Make Admin', 'Demote', 'Remove']);
    await choose('Demote');
    assert.match(harness.confirms[0].title, /Di Dahl.*moderator/);
    await openMenu('Bea Brown');
    await choose('Make Moderator');
    assert.match(harness.confirms[1].title, /Bea Brown.*moderator/);
    assert.deepEqual(harness.promotions, [
        [7, 5, 'member'],
        [7, 3, 'mod'],
    ]);
});

test('removing a member asks first, names the person, and removes only on yes', async () => {
    await show();
    harness.answers.push(false, true);
    await openMenu('Ada Lovelace');
    await choose('Remove');
    assert.match(
        `${harness.confirms[0].title} ${harness.confirms[0].message}`,
        /Ada Lovelace/,
        'the dialog names the person',
    );
    assert.deepEqual(harness.removals, [], 'nothing is removed on no');

    await openMenu('Ada Lovelace');
    await choose('Remove');
    assert.deepEqual(harness.removals, [[7, 2]]);
});

test('Escape closes the menu and returns focus to its button', async () => {
    await show();
    const menu = await openMenu('Ada Lovelace');
    assert.ok(menu, 'the menu is open');
    assert.equal(
        dom.window.document.activeElement.textContent.trim(),
        'Make Admin',
        'focus moves into the menu',
    );

    await act(() =>
        dom.window.document.activeElement.dispatchEvent(
            new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        ),
    );
    await settle();
    assert.equal(page().querySelector('[role="menu"]'), null, 'the menu closes');
    assert.equal(
        dom.window.document.activeElement,
        trigger('Ada Lovelace'),
        'focus returns to the button that opened it',
    );
});
