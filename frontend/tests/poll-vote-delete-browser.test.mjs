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

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-poll-vote-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import { connectToastHost } from './src/shared/feedback/toast';
                import PollVote from './src/features/polls/components/PollVote';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                window.toasts = [];
                window.addEventListener('iarf-toast-show', (event) => window.toasts.push(event.detail));
                connectToastHost();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <PollVote pollId={21} canAdmin />
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'poll-vote-fixture.tsx',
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

const SLOT_ONE = '2026-12-30T10:00:00Z';
const SLOT_TWO = '2026-12-31T10:00:00Z';

const pollFixture = {
    id: 21,
    poll_id: 21,
    title: 'Team call',
    description: '',
    poll_options: [
        {
            value: SLOT_ONE,
            label: 'Wed 30 Dec, 10:00',
            start_at: SLOT_ONE,
            timezone: 'UTC',
            date_only: false,
        },
        {
            value: SLOT_TWO,
            label: 'Thu 31 Dec, 10:00',
            start_at: SLOT_TWO,
            timezone: 'UTC',
            date_only: false,
        },
    ],
    settings: { require_login: true, allow_vote_editing: true },
    responses: [
        {
            response_id: 5,
            user_id: 2,
            participant_name: 'Ada Fixture',
            selected_options: [SLOT_ONE],
            none_available: false,
            created_at: '2026-12-20 10:00:00',
        },
    ],
    current_user_response: null,
    timezone: 'UTC',
    status: 'open',
    created_by: 1,
    created_at: '2026-12-20 09:00:00',
    updated_at: '2026-12-20 09:00:00',
    response_count: 1,
};

const refusal = (message) => ({
    status: 500,
    json: { code: 'scheduler_delete_failed', message, data: { status: 500 } },
});

async function openPoll(deleteRefusal) {
    const page = await browser.newPage({ viewport: { width: 1100, height: 800 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) {
            await route.abort();
            return;
        }
        if (url.pathname === '/wp-json/iarf-polls/v1/polls/21' && request.method() === 'GET') {
            await route.fulfill({ json: pollFixture });
            return;
        }
        if (
            url.pathname === '/wp-json/iarf-polls/v1/polls/21' ||
            url.pathname === '/wp-json/iarf-polls/v1/polls/21/responses/5'
        ) {
            await route.fulfill(deleteRefusal);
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
    const loaded = page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/wp-json/iarf-polls/v1/polls/21',
    );
    await page.goto(origin + '/');
    await loaded;
    return { page, errors };
}

async function errorToasts(page) {
    await page.waitForFunction(() => window.toasts.some((toast) => toast.kind === 'error'));
    return page.evaluate(() =>
        window.toasts.filter((toast) => toast.kind === 'error').map((toast) => toast.message),
    );
}

test('a scheduling poll that cannot be deleted says why', async () => {
    const { page, errors } = await openPoll(refusal('The poll could not be deleted right now.'));
    await page.getByRole('button', { name: 'Delete Poll' }).click();
    const refused = page.waitForResponse((response) => response.request().method() === 'DELETE');
    await page.getByRole('button', { name: 'Delete poll', exact: true }).click();
    assert.equal((await refused).status(), 500);

    assert.deepEqual(await errorToasts(page), ['The poll could not be deleted right now.']);
    assert.deepEqual(errors, []);
    await page.close();
});

test('a response that cannot be deleted says why', async () => {
    const { page, errors } = await openPoll(
        refusal('The response could not be deleted right now.'),
    );
    await page.getByRole('button', { name: 'Delete response from Ada Fixture' }).click();
    const refused = page.waitForResponse((response) => response.request().method() === 'DELETE');
    await page.getByRole('button', { name: 'Delete', exact: true }).click();
    assert.equal((await refused).status(), 500);

    assert.deepEqual(await errorToasts(page), ['The response could not be deleted right now.']);
    assert.deepEqual(errors, []);
    await page.close();
});
