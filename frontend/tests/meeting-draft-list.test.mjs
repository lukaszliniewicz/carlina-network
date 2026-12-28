import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The list of a group's private meeting drafts: a failed next page keeps the drafts already read, and
// "No saved drafts yet" is said only after a read that worked. The real list runs over jsdom with a
// stand-in for WordPress that answers the draft list.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const BASE = 'iarf/v1/groups/7/meeting-drafts';

let dom, app, root, container, createRoot, queryClient, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

function summary(id, title) {
    return {
        id,
        draft_id: id,
        group_id: 7,
        revision: 1,
        state: 'draft',
        title,
        schedule_mode: 'undecided',
        start_at: null,
        published_meeting_id: null,
        publication_operation_id: null,
        updated_at: '2026-12-25 09:00:00',
        updated_by: 8,
    };
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    const page = config.params?.page ?? 1;
    site.calls.push(`${method} ${url} page ${page}`);
    if (method === 'GET' && url === BASE) {
        if (site.fails(page)) {
            return reply(config, 500, { code: 'rest_error', message: 'The server is busy.' });
        }
        if (page === 1) {
            return reply(config, 200, {
                items: site.firstPage,
                has_more: site.hasMore,
                page: 1,
                per_page: 25,
            });
        }
        return reply(config, 200, { items: [], has_more: false, page, per_page: 25 });
    }
    return reply(config, 404, { code: 'rest_no_route', message: `Not in this test: ${url}` });
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
async function waitFor(check, ms = 6000) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        if (check()) return true;
        await act(async () => tick());
    }
    return check();
}
const bodyText = () => document.body.textContent || '';
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function mount() {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () =>
        root.render(
            React.createElement(
                app.QueryClientProvider,
                { client: queryClient },
                React.createElement(app.MeetingDraftList, {
                    groupId: 7,
                    refresh: 0,
                    onOpen: () => {},
                }),
            ),
        ),
    );
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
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
    ({ createRoot } = require('react-dom/client'));
    window.IARF_Settings = {
        root: 'https://network.invalid/wp-json/',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
    };
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingDraftList } from './features/groups/components/meetings/drafts/MeetingDraftList.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-list-entry.ts',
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
});

after(async () => {
    await unmount();
    dom?.window.close();
});

function listing({ firstPage, hasMore = false, fails = () => false }) {
    return { calls: [], firstPage, hasMore, fails };
}

test('a failed next page keeps the drafts already read', async () => {
    site = listing({
        firstPage: [summary(1, 'Budget review'), summary(2, 'Summer programme')],
        hasMore: true,
        fails: (page) => page === 2,
    });
    await mount();
    try {
        assert.ok(
            await waitFor(() => bodyText().includes('Budget review')),
            'the first page shows',
        );
        await act(async () => buttonNamed('Load more drafts').click());
        assert.ok(await waitFor(() => bodyText().includes('Retry')), 'the failure is shown');
        assert.ok(bodyText().includes('Budget review'), 'the first draft stays');
        assert.ok(bodyText().includes('Summer programme'), 'the second draft stays');
        assert.ok(!bodyText().includes('No saved drafts yet.'), 'nothing says there are none');
    } finally {
        await unmount();
    }
});

test('a list that cannot be read is not reported as empty', async () => {
    site = listing({ firstPage: [], fails: () => true });
    await mount();
    try {
        assert.ok(await waitFor(() => bodyText().includes('Retry')), 'the failure is shown');
        assert.ok(
            !bodyText().includes('No saved drafts yet.'),
            'a failed read is not an empty list',
        );
    } finally {
        await unmount();
    }
});

test('an empty list is said to be empty once it has been read', async () => {
    site = listing({ firstPage: [] });
    await mount();
    try {
        assert.ok(
            await waitFor(() => bodyText().includes('No saved drafts yet.')),
            'the empty list says so',
        );
    } finally {
        await unmount();
    }
});

test('a draft shows its date, and one whose publication stopped says so', async () => {
    const dated = {
        schedule_mode: 'date',
        start_at: '2027-03-21T17:00:00+00:00',
        timezone: 'Asia/Tokyo',
    };
    const publishing = { ...dated, state: 'publishing' };
    site = listing({
        firstPage: [
            { ...summary(1, 'Board'), ...dated },
            { ...summary(2, 'Council'), ...publishing, stopped: true },
            { ...summary(3, 'Choir'), ...publishing, stopped: false },
        ],
    });
    await mount();
    try {
        assert.ok(await waitFor(() => bodyText().includes('Board')));
        const [board, council, choir] = [...container.querySelectorAll('li')].map(
            (li) => li.textContent,
        );
        assert.match(
            board,
            /22.*2027|2027.*22/,
            'the day is the one where the meeting takes place',
        );
        assert.ok(!board.includes('Publishing'));
        assert.ok(council.includes('Publishing stopped: open it to see why'));
        assert.match(council, /2027/, 'the date tells it from the others of its series');
        assert.ok(choir.includes('Publishing') && !choir.includes('stopped'));
    } finally {
        await unmount();
    }
});
