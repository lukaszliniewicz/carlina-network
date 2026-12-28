import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The conversation view over a stub server, with the page's clock under the test's control.
// While the socket has joined the conversation, nothing polls. Without a live connection, only the
// newest page is refreshed, every 15 seconds while the tab is visible. The history already loaded
// stays, and no page of it is requested again.

const root = path.resolve(import.meta.dirname, '..');
const THREAD = '/wp-json/iarf/v1/messages/thread/101';
const READ = `${THREAD}/read`;
const POLL_MS = 15000;
let directory, server, browser, origin;

const fixture = `
import React from 'react';
import { createRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import ChatArea from './src/features/messaging/components/ChatArea';
import RealtimeBridge from './src/shared/realtime/RealtimeBridge';
import { SocketContext } from './src/shared/context/socketContextState';
import { connectDialogHost } from './src/shared/feedback/dialog';
import { connectToastHost } from './src/shared/feedback/toast';

connectDialogHost();
connectToastHost();
const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
window.client = client;
const handlers = new Map();
const socket = {
    connected: window.socketConnected,
    on(name, fn) {
        if (!handlers.has(name)) handlers.set(name, new Set());
        handlers.get(name).add(fn);
    },
    off(name, fn) {
        handlers.get(name)?.delete(fn);
    },
    emit(name, ...args) {
        const acknowledge = args[args.length - 1];
        if (name === 'join_thread' && typeof acknowledge === 'function' && socket.connected) {
            window.joins = (window.joins || 0) + 1;
            Promise.resolve().then(() => acknowledge({ ok: true }));
        }
    },
};
window.setConnected = (next) => {
    socket.connected = next;
    handlers.get(next ? 'connect' : 'disconnect')?.forEach((fn) => fn());
};

window.trigger = (name, data) => handlers.get(name)?.forEach((fn) => fn(data));

function App() {
    return (
        <QueryClientProvider client={client}>
            <SocketContext value={{ socket, onlineUsers: new Map(), realtimeStatus: 'connected' }}>
                <div className="chat-fixture" style={{ height: '650px' }}>
                    <RealtimeBridge surface="app" />
                    <ChatArea threadId="101" />
                </div>
            </SocketContext>
        </QueryClientProvider>
    );
}
const root = createRoot(document.getElementById('root'));
root.render(<App />);
// Unmounts the conversation and mounts it again, as opening it again does. The cache stays. The
// unmount is flushed first, so React cannot merge the two renders into one update.
window.remount = () => {
    flushSync(() => root.render(null));
    root.render(<App />);
};
`;

const thread = {
    id: 101,
    subject: 'Conversation 101',
    type: 'private',
    recipients: [1, 2].map((id) => ({
        user_id: id,
        name: `User ${id}`,
        slug: `user-${id}`,
        last_read_at: '1970-01-01T00:00:00Z',
        user_avatars: { thumb: '' },
    })),
};
const message = (id) => ({
    id,
    thread_id: 101,
    sender_id: (id % 2) + 1,
    type: 'text',
    message: { rendered: `Message ${id}` },
    date: `2026-12-25T08:${String(id % 60).padStart(2, '0')}:00Z`,
    iarf_likes: [],
    attachments: [],
});
const range = (from, to) =>
    Array.from({ length: to - from + 1 }, (_, index) => message(from + index));
const pageOf = (messages) => ({ ...thread, messages });
/** The server's pages of twenty, newest first: the newest one, or the twenty before a cursor. */
const pageBefore = (newest, beforeId) => {
    const upper = beforeId ? beforeId - 1 : newest;
    return range(Math.max(1, upper - 19), upper);
};

const incoming = {
    id: 1004,
    thread_id: 101,
    sender_id: 2,
    type: 'text',
    message: { rendered: 'Arrived while the conversation was open' },
    date: '2026-12-25T09:00:00Z',
    iarf_likes: [],
    attachments: [],
};

const initScript = (connected) => `
window.socketConnected = ${connected};
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
document.hasFocus = () => true;
`;

async function open({ connected }) {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await page.clock.install({ time: new Date('2026-12-25T10:00:00Z') });
    const state = { newest: 60 };
    const calls = [];
    const unexpected = [];
    await page.addInitScript(initScript(connected));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (!url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        calls.push({ method: request.method(), path: url.pathname, query: url.search });
        if (url.pathname === THREAD && request.method() === 'GET') {
            const beforeId = Number(url.searchParams.get('before_id') || 0);
            await route.fulfill({ json: pageOf(pageBefore(state.newest, beforeId)) });
            return;
        }
        if (url.pathname === READ && request.method() === 'POST') {
            await route.fulfill({ json: { success: true, thread_id: 101 } });
            return;
        }
        unexpected.push(`${request.method()} ${url.pathname}`);
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page.getByText('Message 60', { exact: true }).waitFor();
    return {
        page,
        state,
        threadGets: () => calls.filter((call) => call.method === 'GET' && call.path === THREAD),
        reads: () => calls.filter((call) => call.method === 'POST' && call.path === READ),
        beforeIds: (from) =>
            calls
                .filter((call) => call.method === 'GET' && call.path === THREAD)
                .slice(from)
                .map((call) => new URLSearchParams(call.query).get('before_id')),
        unexpected,
    };
}

async function waitFor(condition, label) {
    const deadline = Date.now() + 4000;
    while (Date.now() < deadline) {
        if (condition()) return;
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    assert.fail(label);
}

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-polling-'));
    await build({
        stdin: {
            contents: fixture,
            resolveDir: root,
            sourcefile: 'chat-polling-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/') {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } else {
            response.statusCode = 404;
            response.end();
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server?.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

test('without a live connection, an open conversation is marked read for each newest message', async () => {
    const session = await open({ connected: false });
    await waitFor(() => session.reads().length === 1, 'the open conversation was not marked read');
    await session.page.clock.runFor(POLL_MS);
    await waitFor(() => session.threadGets().length >= 2, 'the poll did not run');
    await session.page.waitForTimeout(300);
    assert.equal(session.reads().length, 1);
    session.state.newest = 61;
    await session.page.clock.runFor(POLL_MS);
    await waitFor(() => session.reads().length === 2, 'the newer message was not marked read');
    await session.page.clock.runFor(POLL_MS);
    await session.page.waitForTimeout(300);
    assert.equal(session.reads().length, 2);
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('reopening a cached conversation without a live connection refreshes its newest page at once', async () => {
    const session = await open({ connected: false });
    const before = session.threadGets().length;
    session.state.newest = 61;
    await session.page.evaluate(() => window.remount());
    await waitFor(
        () => session.threadGets().length > before,
        'the cached conversation was not refreshed when opened',
    );
    assert.deepEqual(session.beforeIds(before), ['0']);
    await session.page.getByText('Message 61', { exact: true }).waitFor();
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('a conversation whose socket has joined does not poll', async () => {
    const session = await open({ connected: true });
    await session.page.waitForFunction(() => window.joins >= 1);
    await session.page.clock.runFor(60000);
    assert.equal(session.threadGets().length, 1);
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('without a live connection only the newest page is refreshed, and the history stays', async () => {
    const session = await open({ connected: false });
    await session.page.evaluate(
        (pages) =>
            window.client.setQueryData(['messages', '101'], {
                pages,
                pageParams: [0, 41, 21],
            }),
        [pageOf(range(41, 60)), pageOf(range(21, 40)), pageOf(range(1, 20))],
    );
    session.state.newest = 61;
    await session.page.clock.runFor(POLL_MS);
    await waitFor(
        () => session.threadGets().length >= 2,
        'the poll did not request the newest page',
    );
    await session.page.waitForTimeout(300);
    assert.equal(session.threadGets().length, 2, 'the poll requested more than the newest page');
    assert.deepEqual(session.beforeIds(1), ['0']);
    assert.equal(new URLSearchParams(session.threadGets()[1].query).get('mark_read'), '0');
    await session.page.getByText('Message 61', { exact: true }).waitFor();
    const { ids, pageParams } = await session.page.evaluate(() => {
        const data = window.client.getQueryData(['messages', '101']);
        return {
            ids: data.pages.flatMap((page) => page.messages.map((entry) => Number(entry.id))),
            pageParams: data.pageParams,
        };
    });
    // Pages run newest first, so the ids are sorted before they are compared with the whole history.
    assert.deepEqual(
        [...ids].sort((a, b) => a - b),
        Array.from({ length: 61 }, (_, index) => index + 1),
    );
    assert.deepEqual(pageParams, [0, 41, 21]);
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('reconnecting refreshes the newest page once, and a joined conversation stops polling', async () => {
    const session = await open({ connected: true });
    await session.page.waitForFunction(() => window.joins >= 1);
    await session.page.evaluate(() => window.setConnected(false));
    await session.page.waitForTimeout(50);
    await session.page.clock.runFor(POLL_MS);
    await waitFor(() => session.threadGets().length === 2, 'no poll while the socket was down');
    await session.page.evaluate(() => window.setConnected(true));
    await waitFor(() => session.threadGets().length === 3, 'no refresh after reconnecting');
    await session.page.waitForTimeout(50);
    await session.page.clock.runFor(60000);
    assert.equal(session.threadGets().length, 3);
    assert.deepEqual(session.beforeIds(1), ['0', '0']);
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('a message and read sync delivered over the socket load no pages of an open conversation', async () => {
    const session = await open({ connected: true });
    await session.page.waitForFunction(() => window.joins >= 1);
    await session.page.evaluate((message) => window.trigger('new_message', message), incoming);
    await session.page.evaluate(() =>
        window.trigger('thread_updated', { thread_id: 101, sender_id: 2, sender_name: 'User 2' }),
    );
    await session.page.evaluate(() => window.trigger('thread_read_sync', { threadId: 101 }));
    await session.page
        .getByText('Arrived while the conversation was open', { exact: true })
        .waitFor();
    await session.page.waitForTimeout(800);
    assert.equal(session.threadGets().length, 1);
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});
