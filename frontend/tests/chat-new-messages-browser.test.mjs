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

// The conversation view with a reader who has scrolled back through the history. A message from
// someone else must not move that reader. It is offered as "New messages" above the composer, and
// the button takes the reader to the newest message. A reader already at the end is moved down to
// the new message, as before.

const root = path.resolve(import.meta.dirname, '..');
const THREAD = '/wp-json/iarf/v1/messages/thread/101';
const READ = `${THREAD}/read`;
let directory, server, browser, origin;
let stylesheet = '';

const fixture = `
import React from 'react';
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
const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}>
        <SocketContext value={{ socket, onlineUsers: new Map(), realtimeStatus: 'connected' }}>
            <div className="chat-fixture" style={{ height: '650px' }}>
                <RealtimeBridge surface="app" />
                <ChatArea threadId="101" />
            </div>
        </SocketContext>
    </QueryClientProvider>,
);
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
// Twenty long messages, so that the history scrolls and a full first page asks for older ones.
const history = Array.from({ length: 20 }, (_, index) => ({
    id: 1000 + index,
    thread_id: 101,
    sender_id: (index % 2) + 1,
    type: 'text',
    message: { rendered: `Message ${index} ${'word '.repeat(60)}` },
    date: `2026-12-25T08:${String(index).padStart(2, '0')}:00Z`,
    iarf_likes: [],
    attachments: [],
}));
const incoming = {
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
    const olderRequests = [];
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
        if (url.pathname === THREAD && request.method() === 'GET') {
            // The newest page asks with before_id=0. Nothing lies before the first message, so an
            // older page comes back empty.
            const beforeId = url.searchParams.get('before_id') || '0';
            if (beforeId !== '0') {
                olderRequests.push(beforeId);
                await route.fulfill({ json: { ...thread, messages: [] } });
                return;
            }
            await route.fulfill({ json: { ...thread, messages: history } });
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
    await page.getByText('Message 19', { exact: false }).first().waitFor();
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
    await waitForBottom(page);
    return { page, errors, unexpected, olderRequests };
}

async function waitForBottom(page) {
    await page.waitForFunction(() => {
        const element = window.historyScroller;
        return element.scrollTop + element.clientHeight >= element.scrollHeight - 5;
    });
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
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-new-messages-'));
    const bundle = await build({
        stdin: {
            contents: fixture,
            resolveDir: root,
            sourcefile: 'chat-new-messages-fixture.tsx',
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

test('a reader who scrolled back to the start is not moved by a new message, and is offered it', async () => {
    const { page, errors, unexpected, olderRequests } = await open();
    await page.evaluate(() => {
        window.historyScroller.scrollTop = 0;
    });
    await waitFor(() => olderRequests.length === 1, 'the older page was not asked for');
    // Let the older page land before the new message, as it would for a reader.
    await page.waitForTimeout(300);

    await page.evaluate((message) => window.trigger('new_message', message), incoming);
    await page
        .getByText('Written while you were reading back')
        .first()
        .waitFor({ state: 'attached' });

    const scrollTop = await page.evaluate(() => window.historyScroller.scrollTop);
    assert.ok(
        scrollTop < 50,
        `the reader was moved to the newest message (scrollTop ${scrollTop})`,
    );
    const offer = page.getByRole('button', { name: 'New messages' });
    await offer.waitFor();

    await offer.click();
    await waitForBottom(page);
    await page.getByRole('button', { name: 'New messages' }).waitFor({ state: 'detached' });
    assert.deepEqual(errors, []);
    assert.deepEqual(unexpected, []);
    await page.close();
});

test('a reader at the newest message is moved to the message that arrives', async () => {
    const { page, errors, unexpected } = await open();
    await page.evaluate((message) => window.trigger('new_message', message), incoming);
    await page
        .getByText('Written while you were reading back')
        .first()
        .waitFor({ state: 'attached' });

    await waitForBottom(page);
    assert.equal(await page.getByRole('button', { name: 'New messages' }).count(), 0);
    assert.deepEqual(errors, []);
    assert.deepEqual(unexpected, []);
    await page.close();
});
