import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const REFUSAL_MESSAGE = 'You are sending messages too quickly. Please wait a moment and try again.';

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-send-retry-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import { connectToastHost } from './src/shared/feedback/toast';
                import ChatArea from './src/features/messaging/components/ChatArea';
                window.toasts = [];
                window.addEventListener('iarf-toast-show', (event) => window.toasts.push(event.detail));
                connectToastHost();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <ChatArea threadId="101" onThreadCreated={() => {}} />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'chat-send-retry-fixture.tsx',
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
        } else if (request.url.startsWith('/')) {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,user_name:'Fixture User',app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

/** The server refuses the first `refusals` sends, naming a wait of `wait` seconds, and accepts the next one. */
async function openConversation(refusals, wait = 1) {
    const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
    const errors = [];
    const posts = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages' && request.method() === 'POST') {
            const body = request.postDataJSON();
            posts.push({
                idempotency_key: body.idempotency_key,
                header: request.headers()['idempotency-key'],
                message: body.message,
            });
            if (posts.length <= refusals) {
                await route.fulfill({
                    status: 429,
                    json: {
                        code: 'rate_limited',
                        message: REFUSAL_MESSAGE,
                        data: { status: 429, retry_after: wait },
                    },
                });
                return;
            }
            await route.fulfill({ json: { success: true, id: 301, thread_id: 101 } });
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages/thread/101' && request.method() === 'GET') {
            await route.fulfill({
                json: {
                    id: 101,
                    subject: 'Conversation 101',
                    type: 'thread',
                    recipients: [
                        { id: 1, user_id: 1, name: 'Fixture User' },
                        { id: 2, user_id: 2, name: 'Other User' },
                    ],
                    messages: [
                        {
                            id: 1010,
                            thread_id: 101,
                            sender_id: 2,
                            type: 'text',
                            message: { rendered: 'Earlier message' },
                            date: '2026-10-05T10:00:00Z',
                            iarf_likes: [],
                            attachments: [],
                        },
                    ],
                },
            });
            return;
        }
        if (url.pathname.startsWith('/wp-json/')) {
            await route.fulfill({
                status: 404,
                json: {
                    code: 'not_found',
                    message: 'Not part of this fixture',
                    data: { status: 404 },
                },
            });
            return;
        }
        await route.continue();
    });
    await page.goto(origin + '/');
    await page.getByPlaceholder('Type a message...').waitFor();
    return { page, errors, posts };
}

async function waitForPosts(posts, count) {
    const deadline = Date.now() + 8000;
    while (posts.length < count && Date.now() < deadline)
        await new Promise((resolve) => setTimeout(resolve, 15));
}

async function errorToasts(page) {
    return page.evaluate(() =>
        window.toasts.filter((toast) => toast.kind === 'error').map((toast) => toast.message),
    );
}

test('a send the server refuses for its rate goes again quietly, with the same key', async () => {
    const { page, errors, posts } = await openConversation(1);
    await page.getByPlaceholder('Type a message...').fill('Yes.');
    await page.getByRole('button', { name: 'Send message', exact: true }).click();

    await waitForPosts(posts, 2);
    // The accepted answer is handled a moment after the request; the no-error check needs that time.
    await new Promise((resolve) => setTimeout(resolve, 400));
    assert.equal(posts.length, 2, 'the refused send was not sent again');
    assert.equal(posts[1].idempotency_key, posts[0].idempotency_key);
    assert.equal(posts[1].header, posts[0].idempotency_key);
    assert.equal(posts[1].message, 'Yes.');
    assert.deepEqual(await errorToasts(page), [], 'a refusal the app recovers from was reported');
    assert.deepEqual(errors, []);
    await page.close();
});

test('a send refused on every attempt says why and keeps the text as not sent', async () => {
    const { page, errors, posts } = await openConversation(10);
    await page.getByPlaceholder('Type a message...').fill('Yes.');
    await page.getByRole('button', { name: 'Send message', exact: true }).click();

    await page.waitForFunction(() => window.toasts.some((toast) => toast.kind === 'error'));
    assert.equal(posts.length, 2, 'the send was not attempted once and then once more');
    assert.equal(new Set(posts.map((post) => post.idempotency_key)).size, 1);
    const toasts = await errorToasts(page);
    assert.equal(toasts.length, 1);
    assert.ok(toasts[0].includes(REFUSAL_MESSAGE), toasts[0]);
    await page.getByText('Yes.', { exact: true }).first().waitFor();
    assert.deepEqual(errors, []);
    await page.close();
});

test('a longer wait is told at once and leaves the composer open', async () => {
    const { page, errors, posts } = await openConversation(1, 40);
    await page.getByPlaceholder('Type a message...').fill('Yes.');
    await page.getByRole('button', { name: 'Send message', exact: true }).click();

    await page.waitForFunction(() => window.toasts.some((toast) => toast.kind === 'error'));
    assert.equal(posts.length, 1, 'the message went again while the server still refuses it');
    await page.getByText('Yes.', { exact: true }).first().waitFor();
    await page.getByPlaceholder('Type a message...').fill('See you there');
    assert.ok(
        await page.getByRole('button', { name: 'Send message', exact: true }).isEnabled(),
        'the composer stayed closed',
    );
    assert.deepEqual(errors, []);
    await page.close();
});
