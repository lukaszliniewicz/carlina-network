import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The group's polls page on a poll's own address. A manager who presses Edit there gets the editor straight
// away. The page is the real module; the API, the feedback helpers, the icon, the editor and the status line
// are stand-ins.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom,
    root,
    createRoot,
    GroupPolls,
    QueryClient,
    QueryClientProvider,
    MemoryRouter,
    Route,
    Routes,
    Outlet;
// Cleared after each case: a query keeps its garbage-collection timer until it is cleared.
let queryClient;

const standIns = {
    api: `export async function getSchedulerPolls() { return globalThis.groupPollsFixture ?? []; }
          export async function deleteSchedulerPoll() { return null; }`,
    feedback: `export const toast = { success() {}, error() {} };
          export async function confirmDialog() { return false; }`,
    ui: `import { createElement as h } from 'react';
          export function IconButton({ icon, title, onClick, variant, ...rest }) {
              return h('button', { type: 'button', title, onClick, 'data-icon': icon, 'aria-label': rest['aria-label'] });
          }`,
    icon: 'export default function Icon() { return null; }',
    editor: `import { createElement as h } from 'react';
          export default function PollCreateModal({ poll }) {
              return h('div', { role: 'dialog', 'data-poll-editor': poll ? String(poll.poll_id) : 'new' });
          }`,
    vote: 'export default function PollVote() { return null; }',
    status: 'export default function PollStatus() { return null; }',
    locale: "export const displayLocale = () => 'en-GB';",
    errors: 'export const getApiErrorMessage = (error, fallback) => fallback;',
};

const standInFor = {
    '@/api': 'api',
    '@/shared/feedback': 'feedback',
    '@/shared/components/ui': 'ui',
    '@/shared/components/Icon': 'icon',
    '@/features/polls/components/PollCreateModal': 'editor',
    '@/features/polls/components/PollVote': 'vote',
    '@/features/polls/components/PollStatus': 'status',
    '@/shared/i18n/locale': 'locale',
    '@/shared/utils/errors': 'errors',
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupPolls } from './src/features/groups/pages/GroupPolls.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: [
            'react',
            'react/jsx-runtime',
            'react-dom',
            'react-router',
            '@tanstack/react-query',
        ],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /^@\/(api|shared\/feedback|shared\/components\/ui|shared\/components\/Icon|features\/polls\/components\/(PollCreateModal|PollVote|PollStatus)|shared\/i18n\/locale|shared\/utils\/errors)$/,
                        },
                        (args) => ({ path: standInFor[args.path], namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: standIns[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/groups/tea/polls?poll_id=5',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    installWpI18nStub();
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    ({ MemoryRouter, Route, Routes, Outlet } = require('react-router'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ GroupPolls } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    queryClient?.clear();
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    queryClient?.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const group = { id: 8, slug: 'tea', name: 'Tea', user_status: { is_admin: true, is_mod: false } };
const openPoll = {
    poll_id: 5,
    title: 'Board dinner',
    status: 'open',
    has_answered: true,
    response_count: 2,
    poll_options: [],
    settings: { timezone: 'UTC' },
};

/** Shows the polls page at the address of one poll, with the group's polls already loaded. */
async function showPollPage(pollSearch) {
    globalThis.groupPollsFixture = [openPoll];
    queryClient = new QueryClient();
    queryClient.setQueryData(['group-polls', group.id], [openPoll]);
    const context = { group, accessMode: 'full_group' };
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(
                    MemoryRouter,
                    { initialEntries: [`/groups/tea/polls${pollSearch}`] },
                    React.createElement(
                        Routes,
                        null,
                        React.createElement(
                            Route,
                            {
                                path: '/groups/tea/polls',
                                element: React.createElement(Outlet, { context }),
                            },
                            React.createElement(Route, {
                                index: true,
                                element: React.createElement(GroupPolls),
                            }),
                        ),
                    ),
                ),
            ),
        ),
    );
}

const pageRoot = () => dom.window.document.getElementById('root');

test('Edit on an open poll opens the editor on that poll at once', async () => {
    await showPollPage('?poll_id=5');
    assert.equal(
        pageRoot().querySelector('[data-poll-editor]'),
        null,
        'no editor before Edit is pressed',
    );
    const edit = pageRoot().querySelector('button[aria-label="Edit poll"]');
    assert.ok(edit, 'a manager sees Edit on the open poll');
    await act(async () => edit.click());
    assert.equal(
        pageRoot().querySelector('[data-poll-editor]')?.getAttribute('data-poll-editor'),
        '5',
    );
});

test('the editor does not open on its own when the poll is shown', async () => {
    await showPollPage('?poll_id=5');
    assert.equal(pageRoot().querySelector('[data-poll-editor]'), null);
});
