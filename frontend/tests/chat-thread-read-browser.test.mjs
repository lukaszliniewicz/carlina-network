import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The real conversation view over a stub server. Opening a conversation reads it without marking
// it read; the member's read state changes only through the read route, while the conversation
// is in view (tab visible, window focused).

const root = path.resolve(import.meta.dirname, '..');
const THREAD = '/wp-json/iarf/v1/messages/thread/101';
const READ = `${THREAD}/read`;
let directory, server, browser, origin;

const fixture = `
import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import ChatArea from './src/features/messaging/components/ChatArea';
import { SocketContext } from './src/shared/context/socketContextState';
import { connectDialogHost } from './src/shared/feedback/dialog';
import { connectToastHost } from './src/shared/feedback/toast';

connectDialogHost();
connectToastHost();
const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
const handlers = new Map();
const socket = {
    connected: true,
    on(name, fn) {
        if (!handlers.has(name)) handlers.set(name, new Set());
        handlers.get(name).add(fn);
    },
    off(name, fn) {
        handlers.get(name)?.delete(fn);
    },
    emit(name, ...args) {
        window.socketEmits.push(name);
        const acknowledge = args[args.length - 1];
        if (name === 'join_thread' && typeof acknowledge === 'function') {
            setTimeout(() => acknowledge({ ok: true }), 0);
        }
    },
};
window.trigger = (name, data) => handlers.get(name)?.forEach((fn) => fn(data));

function App() {
    return (
        <QueryClientProvider client={client}>
            <SocketContext value={{ socket, onlineUsers: new Map(), realtimeStatus: 'connected' }}>
                <div className="chat-fixture" style={{ height: '650px' }}>
                    <ChatArea threadId="101" />
                </div>
            </SocketContext>
        </QueryClientProvider>
    );
}
createRoot(document.getElementById('root')).render(<App />);
`;

// The page's visibility and focus are set by the test, before the bundle runs.
const viewScript = (view) => `
window.socketEmits = [];
const view = ${JSON.stringify(view)};
Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => view.visibility });
document.hasFocus = () => view.focused;
window.setView = (next) => {
    Object.assign(view, next);
    document.dispatchEvent(new Event('visibilitychange'));
    if (view.focused) window.dispatchEvent(new Event('focus'));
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
    messages: [1, 2, 3].map((index) => ({
        id: 1000 + index,
        thread_id: 101,
        sender_id: (index % 2) + 1,
        type: 'text',
        message: { rendered: `Message ${index}` },
        date: `2026-12-25T08:0${index}:00Z`,
        iarf_likes: [],
        attachments: [],
    })),
};

const incoming = {
    id: 1004,
    thread_id: 101,
    sender_id: 2,
    type: 'text',
    message: { rendered: 'Arrived while the tab was hidden' },
    date: '2026-12-25T09:00:00Z',
    iarf_likes: [],
    attachments: [],
};

async function open(view) {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    const calls = [];
    const unexpected = [];
    await page.addInitScript(viewScript(view));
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
            await route.fulfill({ json: thread });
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
    await page.getByText('Message 3', { exact: true }).waitFor();
    return {
        page,
        reads: () => calls.filter((call) => call.method === 'POST' && call.path === READ),
        threadGets: () => calls.filter((call) => call.method === 'GET' && call.path === THREAD),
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
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-read-'));
    await build({
        stdin: {
            contents: fixture,
            resolveDir: root,
            sourcefile: 'chat-read-fixture.tsx',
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

test('a conversation opened in a hidden tab is not marked read', async () => {
    const session = await open({ visibility: 'hidden', focused: false });
    await session.page.waitForTimeout(1500);
    assert.deepEqual(session.reads(), []);
    assert.ok(session.threadGets().length > 0);
    for (const call of session.threadGets()) {
        assert.equal(new URLSearchParams(call.query).get('mark_read'), '0');
    }
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('a conversation opened in view is marked read once, through the read route', async () => {
    const session = await open({ visibility: 'visible', focused: true });
    await waitFor(() => session.reads().length > 0, 'the open conversation was never marked read');
    await session.page.waitForTimeout(1200);
    assert.equal(session.reads().length, 1);
    for (const call of session.threadGets()) {
        assert.equal(new URLSearchParams(call.query).get('mark_read'), '0');
    }
    assert.deepEqual(session.unexpected, []);
    await session.page.close();
});

test('a conversation that comes into view is marked read', async () => {
    const session = await open({ visibility: 'hidden', focused: false });
    await session.page.waitForTimeout(300);
    assert.equal(session.reads().length, 0);
    await session.page.evaluate(() => window.setView({ visibility: 'visible', focused: true }));
    await waitFor(
        () => session.reads().length === 1,
        'the conversation was not marked read in view',
    );
    await session.page.close();
});

test('a message that arrives while the conversation is hidden leaves it unread', async () => {
    const session = await open({ visibility: 'visible', focused: true });
    await waitFor(() => session.reads().length > 0, 'the open conversation was never marked read');
    await session.page.evaluate(() => window.setView({ visibility: 'hidden', focused: false }));
    await session.page.evaluate((message) => window.trigger('new_message', message), incoming);
    await session.page.getByText('Arrived while the tab was hidden', { exact: true }).waitFor();
    await session.page.waitForTimeout(1500);
    assert.equal(session.reads().length, 1);
    await session.page.close();
});
