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

const stamp = (minutes) =>
    new Date(Date.UTC(2026, 11, 20, 10, 0, 0) + minutes * 60000)
        .toISOString()
        .slice(0, 19)
        .replace('T', ' ');

/** Fifty-three conversations, the newest being thread 53. */
const allThreads = Array.from({ length: 53 }, (_, index) => {
    const id = index + 1;
    return {
        id,
        subject: `Thread ${id}`,
        type: 'private',
        excerpt: `Preview ${id}`,
        last_message_preview: `Preview ${id}`,
        last_sender_id: 2,
        unread_count: 0,
        updated_at: stamp(id),
        date: new Date(Date.UTC(2026, 11, 20, 10, 0, 0) + id * 60000).toISOString(),
        recipients: [{ user_id: 2, name: 'Ada Fixture', avatar: { thumb: '' } }],
    };
});

/** The server's answer for one page: newest first, after the cursor, matching the search, fifty at most. */
function inboxPage({ before = '', search = '' }) {
    let list = [...allThreads].sort((a, b) =>
        a.updated_at === b.updated_at ? b.id - a.id : a.updated_at < b.updated_at ? 1 : -1,
    );
    if (search)
        list = list.filter((item) => item.subject.toLowerCase().includes(search.toLowerCase()));
    if (before) {
        const [time, id] = before.split('|');
        list = list.filter(
            (item) => item.updated_at < time || (item.updated_at === time && item.id < Number(id)),
        );
    }
    return list.slice(0, 50);
}

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-inbox-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import { MemoryRouter } from 'react-router';
                import Messages from './src/features/messaging/pages/Messages';
                import { RouteLoadingSessionProvider } from './src/shared/components/RouteLoadingSessionProvider';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <RouteLoadingSessionProvider>
                            <MemoryRouter initialEntries={['/network/messages']}>
                                <Messages />
                            </MemoryRouter>
                        </RouteLoadingSessionProvider>
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'chat-inbox-fixture.tsx',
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

async function openInbox() {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 } });
    const errors = [];
    const requests = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (!url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages/all') {
            const params = Object.fromEntries(url.searchParams);
            requests.push(params);
            await route.fulfill({ json: inboxPage(params) });
            return;
        }
        await route.fulfill({
            status: 404,
            json: { code: 'not_found', message: 'Not part of this fixture', data: { status: 404 } },
        });
    });
    const firstLoad = page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/wp-json/iarf/v1/messages/all',
    );
    await page.goto(origin + '/');
    await firstLoad;
    return { page, errors, requests };
}

test('Refresh in the inbox refetches the lists and keeps the page as it is', async () => {
    const { page, errors } = await openInbox();
    const refresh = page.getByRole('button', { name: 'Refresh' });
    await refresh.waitFor();
    await page.evaluate(() => {
        window.keptAcrossRefresh = 'still here';
    });

    const refetched = page.waitForResponse((response) => response.url().includes('/messages/all'));
    await refresh.click();
    await refetched;

    assert.equal(await page.evaluate(() => window.keptAcrossRefresh), 'still here');
    assert.deepEqual(errors, []);
    await page.close();
});

test('Show older conversations asks for the page that follows the last one shown', async () => {
    const { page, errors, requests } = await openInbox();
    await page.getByText('Thread 4', { exact: true }).waitFor();
    assert.equal(await page.getByText('Thread 3', { exact: true }).count(), 0);

    const older = page.waitForResponse((response) =>
        new URL(response.url()).searchParams.has('before'),
    );
    await page.getByRole('button', { name: 'Show older conversations' }).click();
    await older;

    await page.getByText('Thread 1', { exact: true }).waitFor();
    assert.equal(requests.at(-1).before, '2026-12-20 10:04:00|4');
    assert.equal(await page.getByRole('button', { name: 'Show older conversations' }).count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
});

test('Search asks the server for the conversations that match, not only the ones loaded', async () => {
    const { page, errors, requests } = await openInbox();
    await page.getByText('Thread 4', { exact: true }).waitFor();

    const answered = page.waitForResponse(
        (response) => new URL(response.url()).searchParams.get('search') === 'Thread 2',
    );
    await page.getByPlaceholder('Search messages...').fill('Thread 2');
    await answered;

    await page.getByText('Thread 21', { exact: true }).waitFor();
    assert.equal(requests.at(-1).search, 'Thread 2');
    assert.equal(await page.getByText('Thread 4', { exact: true }).count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
});
