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

const NOTICE = 'Nobody else is left in this conversation. You can read it, but not reply.';

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-closed-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import ChatArea from './src/features/messaging/components/ChatArea';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <ChatArea threadId="101" onThreadCreated={() => {}} />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'chat-conversation-closed-fixture.tsx',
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

/** A conversation whose recipients are the given members; the reader is user 1. */
async function openConversation(recipients) {
    const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages/thread/101' && request.method() === 'GET') {
            await route.fulfill({
                json: {
                    id: 101,
                    subject: '',
                    type: 'private',
                    recipients,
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
    await page.getByText('Earlier message').waitFor();
    return { page, errors };
}

const me = {
    user_id: 1,
    name: 'Fixture User',
    slug: 'fixture-user',
    last_read_at: '1970-01-01T00:00:00Z',
    user_avatars: { thumb: '' },
};
const other = {
    user_id: 2,
    name: 'Other User',
    slug: 'other-user',
    last_read_at: '1970-01-01T00:00:00Z',
    user_avatars: { thumb: '' },
};

test('a conversation whose other members have left says so instead of offering a composer', async () => {
    const { page, errors } = await openConversation([me]);
    await page.getByRole('status').filter({ hasText: NOTICE }).waitFor();
    assert.equal(await page.getByPlaceholder('Type a message...').count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a conversation with another member still has its composer', async () => {
    const { page, errors } = await openConversation([me, other]);
    await page.getByPlaceholder('Type a message...').waitFor();
    assert.equal(await page.getByRole('status').filter({ hasText: NOTICE }).count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
});
