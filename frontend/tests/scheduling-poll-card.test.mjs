import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The scheduling poll card in the feed. Its button says what the poll's page says: Vote Now while the
// poll is open, View results once a date is chosen or the poll is closed. The card, its status line and
// the query policy are the real modules; the API call and the icon are stand-ins.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, SchedulingPollCard, QueryClient, QueryClientProvider, MemoryRouter;
// Cleared after each case: a query keeps its garbage-collection timer until it is cleared.
let queryClient;

const standIns = {
    api: 'export async function getSchedulerPoll() { return null; }',
    icon: 'export default function Icon() { return null; }',
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as SchedulingPollCard } from './src/features/polls/components/SchedulingPollCard.tsx';`,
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
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /^\.\.\/\.\.\/\.\.\/shared\/components\/Icon$/ },
                        () => ({
                            path: 'icon',
                            namespace: 'stand-in',
                        }),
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
        url: 'https://members.invalid/network/groups/tea/polls',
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
    ({ MemoryRouter } = require('react-router'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ SchedulingPollCard } = module.exports);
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

const poll = (overrides) => ({
    poll_id: 5,
    title: 'Board dinner',
    description: '',
    status: 'open',
    has_answered: false,
    response_count: 3,
    timezone: 'UTC',
    poll_options: [],
    settings: { timezone: 'UTC' },
    ...overrides,
});

/** Shows the card with the poll already in the query cache, as the feed does after it has loaded. */
async function showCard(pollData) {
    queryClient = new QueryClient();
    queryClient.setQueryData(['scheduler-poll', 5], pollData);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(
                    MemoryRouter,
                    null,
                    React.createElement(SchedulingPollCard, { pollId: 5, groupSlug: 'tea' }),
                ),
            ),
        ),
    );
    // The card has two links to the poll: the title, then the button at the foot of the card.
    const links = [...dom.window.document.getElementById('root').querySelectorAll('a')];
    return links[links.length - 1];
}

test('an open poll invites the reader to vote', async () => {
    const link = await showCard(poll({ status: 'open' }));
    assert.equal(link?.textContent.trim(), 'Vote Now');
});

test('a poll with a date chosen says so and offers its results, not a vote', async () => {
    const link = await showCard(poll({ status: 'called', selected_option: 'slot-1' }));
    assert.equal(link?.textContent.trim(), 'View results');
});

test('a closed poll offers its results, not a vote', async () => {
    const link = await showCard(poll({ status: 'closed' }));
    assert.equal(link?.textContent.trim(), 'View results');
});
