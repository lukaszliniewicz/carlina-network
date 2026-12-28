import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The member's own copy and erasure requests, with the answers the server gives for them.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const entry = `
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { PrivacyDataSection } from './src/features/directory/components/member-tabs/PrivacyDataSection';
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <PrivacyDataSection />
    </QueryClientProvider>,
);`;
// The server's list and its answers, as the request endpoints give them. Sent emails are recorded.
const api = `
window.posted = [];
window.sentEmails = [];
window.notices = window.notices || [];
const requests = window.initialRequests || [];
export default {
    get: async () => ({ data: { requests, inventory: [], admin_url: '' } }),
    post: async (url, body) => {
        window.posted.push(body);
        const action = body.action === 'erase' ? 'remove_personal_data' : 'export_personal_data';
        const open = requests.find(
            (request) =>
                request.action_name === action &&
                ['request-pending', 'request-confirmed'].includes(request.status),
        );
        if (open) {
            const sent = Boolean(body.resend) && open.status === 'request-pending';
            if (sent) window.sentEmails.push(open.id);
            return { data: { created: false, sent, request: open } };
        }
        const created = { id: 200 + requests.length, action_name: action, status: 'request-pending', created_at: '2026-12-25 09:00:00', updated_at: '2026-12-25 09:00:00' };
        requests.unshift(created);
        window.sentEmails.push(created.id);
        return { data: { created: true, sent: true, request: created } };
    },
};`;
const feedback = `
window.notices = window.notices || [];
const note = (kind) => (message) => window.notices.push([kind, message]);
export const toast = { info: note('info'), success: note('success'), error: note('error') };`;
let server, browser, origin, bundle;

before(async () => {
    const result = await build({
        stdin: { contents: entry, resolveDir: root, loader: 'tsx' },
        bundle: true,
        format: 'esm',
        outdir: '/out',
        write: false,
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(context) {
                    context.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stub',
                    }));
                    context.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stub',
                    }));
                    context.onLoad({ filter: /^api$/, namespace: 'stub' }, () => ({
                        contents: api,
                        loader: 'js',
                    }));
                    context.onLoad({ filter: /^feedback$/, namespace: 'stub' }, () => ({
                        contents: feedback,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    bundle = result.outputFiles[0].text;
    server = createServer((request, response) => {
        if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(bundle);
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

let initialRequests = [];
beforeEach(() => {
    initialRequests = [];
});

async function open() {
    const context = await browser.newContext({ timezoneId: 'UTC' });
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const requests = initialRequests;
    await page.addInitScript((list) => {
        window.initialRequests = list;
    }, requests);
    await page.goto(`${origin}/`);
    await page.getByRole('heading', { name: 'Your personal data' }).waitFor();
    return { page, context };
}

const notices = (page) => page.evaluate(() => window.notices);

test('asking again while a request waits sends nothing new, and the email can be sent again', async () => {
    initialRequests = [
        {
            id: 41,
            action_name: 'export_personal_data',
            status: 'request-pending',
            created_at: '2026-12-20 10:00:00',
            updated_at: '2026-12-20 10:00:00',
        },
    ];
    const { page, context } = await open();
    try {
        await page.getByRole('button', { name: 'Get a copy of my data' }).click();
        await page.waitForFunction(() => window.notices.length === 1);
        assert.deepEqual(await notices(page), [
            [
                'info',
                'Your earlier request is still waiting for you to confirm it by email. If that email did not arrive, send it again from the list below.',
            ],
        ]);
        assert.deepEqual(await page.evaluate(() => window.sentEmails), []);

        await page.getByRole('button', { name: 'Send the email again' }).click();
        await page.waitForFunction(() => window.notices.length === 2);
        assert.deepEqual(await page.evaluate(() => window.sentEmails), [41]);
        assert.deepEqual(await page.evaluate(() => window.posted.at(-1)), {
            action: 'export',
            resend: true,
        });
        assert.equal(
            (await notices(page))[1][1],
            'Check your email to confirm your request for a copy of your data.',
        );
    } finally {
        await context.close();
    }
});

test('each request says in words where it stands and the day it was made', async () => {
    initialRequests = [
        {
            id: 1,
            action_name: 'remove_personal_data',
            status: 'request-confirmed',
            created_at: '2026-12-01 12:00:00',
            updated_at: '2026-12-01 12:00:00',
        },
        {
            id: 2,
            action_name: 'export_personal_data',
            status: 'request-completed',
            created_at: '2026-11-02 12:00:00',
            updated_at: '2026-11-03 12:00:00',
        },
    ];
    const { page, context } = await open();
    try {
        const rows = await page.locator('.iarf-settings-requests li').allInnerTexts();
        assert.equal(rows.length, 2);
        assert.match(rows[0], /Erase my data/);
        assert.match(rows[0], /Confirmed, waiting for an administrator/);
        assert.match(rows[0], /Requested on .*Dec(ember)? 1, 2026/);
        assert.match(rows[1], /Copy of my data/);
        assert.match(rows[1], /Completed/);
        assert.match(rows[1], /Requested on .*Nov(ember)? 2, 2026/);
        assert.doesNotMatch(rows.join('\n'), /request-|request confirmed|request completed/);
        // Only a request still waiting for its confirmation is sent again.
        assert.equal(await page.getByRole('button', { name: 'Send the email again' }).count(), 0);
    } finally {
        await context.close();
    }
});
