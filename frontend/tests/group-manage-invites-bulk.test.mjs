import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Inviting or adding many people, from the real GroupManageInvites. The API is a stand-in that answers as the
// server does: one answer per person, with the reason for a refusal as a code. A list goes in requests of at most
// 100, one after another, and a person named twice is sent once.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, client, QueryClient, QueryClientProvider;
let bulkCalls, singleCalls, answerFor, batchGate, failBatchAt, toasts, confirmAnswer, selectionText;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupManageInvites } from './src/features/groups/components/GroupManageInvites.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const standIn = (filter, name) =>
                        builder.onResolve({ filter }, () => ({
                            path: name,
                            namespace: 'stand-in',
                        }));
                    standIn(/^@\/api$/, 'api');
                    standIn(/^@\/shared\/feedback$/, 'feedback');
                    standIn(/^@\/shared\/members\/UserSearchModal$/, 'modal');
                    standIn(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    standIn(/^@\/shared\/utils\/errors$/, 'errors');
                    standIn(/shared\/components\/Icon$/, 'icon');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            api: `export const inviteUsersToGroup = (groupId, userIds) => globalThis.bulkAnswer('invite', groupId, userIds);
                                export const addUsersToGroup = (groupId, userIds) => globalThis.bulkAnswer('add', groupId, userIds);
                                export const inviteUserToGroup = (groupId, userId) => globalThis.singleAnswer('invite', userId);
                                export const addGroupMember = (groupId, userId) => globalThis.singleAnswer('add', userId);`,
                            feedback: `export const toast = {
                                    success(message) { globalThis.recordToast('success', message); },
                                    error(message) { globalThis.recordToast('error', message); },
                                    info() {},
                                };
                                export const confirmDialog = async () => globalThis.confirmAnswer();`,
                            modal: `import React from 'react';
                                export default function UserSearchModal({ onUserSelected }) {
                                    return React.createElement('button', {
                                        type: 'button',
                                        onClick: () => onUserSelected(globalThis.selectionText()),
                                    }, 'Choose the list');
                                }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const sprintf = (text, ...values) => {
                                    let next = 0;
                                    return text.replace(/%(\\d+\\$)?[ds]/g, (match, position) =>
                                        String(position ? values[parseInt(position, 10) - 1] : values[next++]));
                                };`,
                            errors: `export const getApiErrorMessage = (error, fallback) => (error && error.message) || fallback;`,
                            icon: 'export default function Icon() { return null; }',
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/groups/7/manage',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        bulkAnswer: (kind, groupId, userIds) => {
            const list = [...userIds];
            bulkCalls.push({ kind, groupId, userIds: list });
            const index = bulkCalls.length - 1;
            return (async () => {
                if (batchGate && index === 1) await batchGate;
                if (failBatchAt === index)
                    throw Object.assign(new Error('Down for a moment'), { name: 'Error' });
                return { results: list.map((userId) => answerFor(kind, userId)) };
            })();
        },
        singleAnswer: (kind, userId) => {
            singleCalls.push({ kind, userId });
            return Promise.resolve({ success: true });
        },
        recordToast: (kind, message) => toasts.push([kind, message]),
        confirmAnswer: () => confirmAnswer,
        selectionText: () => selectionText(),
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ui = module.exports;
});

beforeEach(async () => {
    bulkCalls = [];
    singleCalls = [];
    toasts = [];
    confirmAnswer = true;
    batchGate = null;
    failBatchAt = -1;
    answerFor = (kind, userId) => ({ user_id: userId, name: `Member ${userId}`, ok: true });
    selectionText = () => '';
    await act(() => root?.unmount());
    client?.clear();
    client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(ui.GroupManageInvites, { groupId: 7 }),
            ),
        ),
    );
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
const button = (label) => {
    const found = [...dom.window.document.querySelectorAll('button')].find(
        (item) => item.textContent.trim() === label,
    );
    assert.ok(found, `a button labelled "${label}"`);
    return found;
};
const choose = async (kind, list) => {
    selectionText = () => list.join(',');
    await act(() => button(kind === 'invite' ? 'Invite' : 'Add Directly').click());
    await act(() => button('Choose the list').click());
    await settle();
    await settle();
};
const people = (count) => Array.from({ length: count }, (_, index) => index + 1);

test('a long list goes in requests of at most 100, and each person is sent once', async () => {
    await choose('invite', [...people(250), 5, 5]);
    assert.deepEqual(
        bulkCalls.map((call) => call.userIds.length),
        [100, 100, 50],
        'the list is sent in three requests',
    );
    assert.deepEqual(singleCalls, [], 'nobody is invited one request at a time');
    const sent = bulkCalls.flatMap((call) => call.userIds);
    assert.equal(new Set(sent).size, sent.length, 'nobody is named twice');
    assert.equal(sent.length, 250);
});

test('the progress says how many have been answered out of all chosen, while the list goes on', async () => {
    let release;
    batchGate = new Promise((resolve) => {
        release = resolve;
    });
    await choose('invite', people(250));
    assert.match(text(), /Working through the list: 100 of 250\./, 'the first request is counted');
    release();
    await settle();
    await settle();
    assert.equal(
        text().includes('Working through the list'),
        false,
        'the progress goes once the list is done',
    );
});

test('people the server refused are named with the reason from their code, and the rest are counted', async () => {
    answerFor = (kind, userId) => {
        if (userId === 2) return { user_id: 2, name: 'Ana', ok: false, code: 'already_member' };
        if (userId === 3) return { user_id: 3, name: 'Ben', ok: false, code: 'pending_request' };
        return { user_id: userId, name: `Member ${userId}`, ok: true };
    };
    await choose('invite', [1, 2, 3, 4]);
    assert.match(text(), /Ana is already a member\./);
    assert.match(text(), /Ben has asked to join\. Approve the request instead\./);
    assert.match(text(), /2 people were not invited\./);
    assert.deepEqual(toasts, [['success', 'Invitations sent to 2 people.']]);
});

test('a request that fails stops the list, keeps what was answered, and says the rest were not sent', async () => {
    failBatchAt = 1;
    await choose('invite', people(250));
    assert.equal(bulkCalls.length, 2, 'no request is sent after the one that failed');
    assert.match(text(), /The request stopped before it reached the others\./);
    assert.match(text(), /Down for a moment/);
    assert.deepEqual(toasts, [['error', 'Down for a moment']]);
});

test('adding people directly is one request per hundred, after one confirmation', async () => {
    await choose('add', [7, 8, 9]);
    assert.equal(bulkCalls.length, 1);
    assert.equal(bulkCalls[0].kind, 'add');
    assert.deepEqual(bulkCalls[0].userIds, [7, 8, 9]);
    assert.deepEqual(toasts, [['success', '3 members added.']]);
});

test('a member list is refreshed once the people have been answered', async () => {
    const invalidated = [];
    const original = client.invalidateQueries.bind(client);
    client.invalidateQueries = (options) => {
        invalidated.push(options.queryKey);
        return original(options);
    };
    await choose('invite', [1, 2]);
    assert.ok(
        invalidated.some((key) => key[0] === 'group-members' && key[1] === 7),
        'the group members are reloaded',
    );
});
