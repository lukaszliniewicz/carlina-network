import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { compile } from '@tailwindcss/node';
import { chromium } from 'playwright';

// Reading back in one conversation and then opening another. The chat area stays mounted between
// conversations, so its scroll state belongs to the conversation: the next one opens at its newest
// message, and a message offered in the last one is not offered in the next. The second conversation
// is visited first, so that its messages are cached when the reader comes back to it, as they are in use.

const root = path.resolve(import.meta.dirname, '..');
const THREAD_PATH = /^\/wp-json\/iarf\/v1\/messages\/thread\/(\d+)$/;
const READ_PATH = /^\/wp-json\/iarf\/v1\/messages\/thread\/(\d+)\/read$/;
let directory, server, browser, origin;
let stylesheet = '';

const fixture = `
import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import ChatArea from './src/features/messaging/components/ChatArea';
import RealtimeBridge from './src/shared/realtime/RealtimeBridge';
import { SocketContext } from './src/shared/context/socketContextState';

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
        const acknowledge = args[args.length - 1];
        if (name === 'join_thread' && typeof acknowledge === 'function') {
            Promise.resolve().then(() => acknowledge({ ok: true }));
        }
    },
};
window.trigger = (name, data) => handlers.get(name)?.forEach((fn) => fn(data));

// The conversation is chosen from outside, as a reader would choose it in the list.
function Conversations() {
    const [threadId, setThreadId] = useState('101');
    window.openThread = setThreadId;
    return (
        <div className="chat-fixture" style={{ height: '650px' }}>
            <RealtimeBridge surface="app" />
            <ChatArea threadId={threadId} />
        </div>
    );
}

const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}>
        <SocketContext value={{ socket, onlineUsers: new Map(), realtimeStatus: 'connected' }}>
            <Conversations />
        </SocketContext>
    </QueryClientProvider>,
);
`;

const threadBody = (id, subject) => ({
    id,
    subject,
    type: 'private',
    recipients: [1, 2].map((user) => ({
        user_id: user,
        name: `User ${user}`,
        slug: `user-${user}`,
        last_read_at: '1970-01-01T00:00:00Z',
        user_avatars: { thumb: '' },
    })),
});

// Twenty long messages, so that the history scrolls and a full first page asks for older ones.
const history = (threadId, label, firstId) =>
    Array.from({ length: 20 }, (_, index) => ({
        id: firstId + index,
        thread_id: threadId,
        sender_id: (index % 2) + 1,
        type: 'text',
        message: { rendered: `${label} message ${index} ${'word '.repeat(60)}` },
        date: `2026-12-25T08:${String(index).padStart(2, '0')}:00Z`,
        iarf_likes: [],
        attachments: [],
    }));

const bodies = {
    101: {
        ...threadBody(101, 'Conversation 101'),
        messages: history(101, 'Conversation 101', 1000),
    },
    102: {
        ...threadBody(102, 'Conversation 102'),
        messages: history(102, 'Conversation 102', 3000),
    },
};

const incomingTo101 = {
    id: 2001,
    thread_id: 101,
    sender_id: 2,
    type: 'text',
    message: { rendered: 'Written while you were reading back' },
    date: '2026-12-25T09:00:00Z',
    iarf_likes: [],
    attachments: [],
};

async function open() {
    const page = await browser.newPage({ viewport: { width: 1000, height: 800 } });
    page.setDefaultTimeout(5000);
    const errors = [];
    const unexpected = [];
    page.on('pageerror', (error) => errors.push(error.message));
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
        const thread = THREAD_PATH.exec(url.pathname);
        if (thread && request.method() === 'GET' && bodies[thread[1]]) {
            // The newest page asks with before_id=0. Nothing lies before the first message, so an
            // older page comes back empty.
            const beforeId = url.searchParams.get('before_id') || '0';
            const body = bodies[thread[1]];
            await route.fulfill({
                json: { ...body, messages: beforeId === '0' ? body.messages : [] },
            });
            return;
        }
        const read = READ_PATH.exec(url.pathname);
        if (read && request.method() === 'POST') {
            await route.fulfill({ json: { success: true, thread_id: Number(read[1]) } });
            return;
        }
        unexpected.push(`${request.method()} ${url.pathname}`);
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page
        .getByText('Conversation 101 message 19', { exact: false })
        .first()
        .waitFor({ state: 'attached' });
    // The history's own scroller: the element that scrolls and is taller than its view.
    await page.waitForFunction(() => {
        const scroller = [...document.querySelectorAll('div')].find(
            (element) =>
                /auto|scroll/.test(getComputedStyle(element).overflowY) &&
                element.scrollHeight > element.clientHeight + 40,
        );
        window.historyScroller = scroller ?? null;
        return Boolean(scroller);
    });
    await settleAtBottom(page);
    return { page, errors, unexpected };
}

/** Where the reader is in the history: the distance in pixels from the newest message. */
const distanceFromNewest = (page) =>
    page.evaluate(() => {
        const element = window.historyScroller;
        return element.scrollHeight - element.clientHeight - element.scrollTop;
    });

/** Waits until the history has settled at its newest message, or gives up after three seconds. */
async function settleAtBottom(page) {
    const deadline = Date.now() + 3000;
    let distance = await distanceFromNewest(page);
    while (distance >= 5 && Date.now() < deadline) {
        await page.waitForTimeout(100);
        distance = await distanceFromNewest(page);
    }
    return distance;
}

/** Moves the reader back into the history, away from the newest message and clear of the top. */
async function readBack(page) {
    await page.evaluate(() => {
        window.historyScroller.scrollTop = 200;
    });
    await page.waitForTimeout(200);
    const distance = await distanceFromNewest(page);
    assert.ok(
        distance > 100,
        `the reader is not back in the history (${Math.round(distance)}px from the end)`,
    );
}

/** Opens a conversation and waits for its newest message to be on the page. */
async function openConversation(page, threadId, label) {
    await page.evaluate((id) => window.openThread(id), threadId);
    await page
        .getByText(`${label} message 19`, { exact: false })
        .first()
        .waitFor({ state: 'attached' });
}

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-conversation-switch-'));
    const bundle = await build({
        stdin: {
            contents: fixture,
            resolveDir: root,
            sourcefile: 'chat-conversation-switch-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        absWorkingDir: root,
        metafile: true,
    });
    // The layout needs the app's own utilities, or the history would not scroll. The candidates are
    // the words in the source files the bundle was built from, as Tailwind scans its sources.
    const words = new Set();
    for (const file of Object.keys(bundle.metafile.inputs)) {
        if (!file.startsWith('src/')) continue;
        for (const word of (await readFile(path.join(root, file), 'utf8')).split(
            /[\s"'`{}<>;,=]+/,
        )) {
            words.add(word);
        }
    }
    const compiler = await compile(await readFile(path.join(root, 'src/index.css'), 'utf8'), {
        base: path.join(root, 'src'),
        onDependency() {},
    });
    stylesheet = compiler.build([...words]);
    server = createServer(async (request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/') {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>${stylesheet}</style></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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

test('a conversation opened after reading back in another starts at its newest message', async () => {
    const { page, errors, unexpected } = await open();
    // Visit the second conversation and return, so that both are cached as they are in use.
    await openConversation(page, '102', 'Conversation 102');
    await settleAtBottom(page);
    await openConversation(page, '101', 'Conversation 101');
    await settleAtBottom(page);

    await readBack(page);
    await openConversation(page, '102', 'Conversation 102');
    const distance = await settleAtBottom(page);
    assert.ok(
        distance < 5,
        `the conversation opened above its newest message (${Math.round(distance)}px from the end)`,
    );
    assert.equal(await page.getByRole('button', { name: 'New messages' }).count(), 0);
    assert.deepEqual(errors, []);
    assert.deepEqual(unexpected, []);
    await page.close();
});

test('a message offered in one conversation is not offered in the next', async () => {
    const { page, errors, unexpected } = await open();
    await openConversation(page, '102', 'Conversation 102');
    await settleAtBottom(page);
    await openConversation(page, '101', 'Conversation 101');
    await settleAtBottom(page);

    await readBack(page);
    await page.evaluate((message) => window.trigger('new_message', message), incomingTo101);
    await page.getByRole('button', { name: 'New messages' }).waitFor();

    await openConversation(page, '102', 'Conversation 102');
    await settleAtBottom(page);
    assert.equal(
        await page.getByRole('button', { name: 'New messages' }).count(),
        0,
        'the next conversation offers the message of the last one',
    );
    assert.deepEqual(errors, []);
    assert.deepEqual(unexpected, []);
    await page.close();
});
