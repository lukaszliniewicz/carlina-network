import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The small messages window, used with a real mouse. A click sent from inside the page reaches a
// button that no visitor could press, so only the mouse shows that the window takes clicks.
const root = path.resolve(import.meta.dirname, '..');
const origin = 'http://network.invalid';
let script, browser;

before(async () => {
    const result = await build({
        stdin: {
            contents: `
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import QuickMessagesWidget from './src/features/messaging/components/QuickMessagesWidget';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
                window.closings = 0;
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <QuickMessagesWidget onClose={() => { window.closings += 1; }} />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'quick-messages-mouse-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty' },
        logLevel: 'silent',
    });
    script = result.outputFiles[0].text;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
});

const member = (id, name) => ({
    user_id: id,
    name,
    slug: name.toLowerCase().replace(' ', '-'),
    last_read_at: '1970-01-01T00:00:00Z',
    user_avatars: { thumb: '' },
});
const thread = {
    id: 101,
    subject: '',
    type: 'private',
    unread_count: 1,
    last_message_preview: 'Shall we meet on Monday?',
    date: '2026-10-05T10:00:00Z',
    recipients: [member(1, 'Fixture User'), member(2, 'Other User')],
    messages: [
        {
            id: 1010,
            thread_id: 101,
            sender_id: 2,
            type: 'text',
            message: { rendered: 'The whole message' },
            date: '2026-10-05T10:00:00Z',
            iarf_likes: [],
            attachments: [],
        },
    ],
};

async function openWindow(viewport) {
    const page = await browser.newPage({ viewport });
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        const { pathname } = url;
        if (pathname === '/main.js') {
            await route.fulfill({ contentType: 'text/javascript', body: script });
        } else if (pathname === '/wp-json/iarf/v1/messages/thread/101') {
            await route.fulfill({ json: thread });
        } else if (pathname === '/wp-json/iarf/v1/messages/all') {
            await route.fulfill({ json: [thread] });
        } else if (pathname.startsWith('/wp-json/')) {
            await route.fulfill({ status: 404, json: { code: 'not_found', message: 'No' } });
        } else {
            await route.fulfill({
                contentType: 'text/html',
                body: `<!doctype html><meta name="viewport" content="width=device-width"><style>.fixed{position:fixed}</style><main style="height:100vh">The page underneath</main><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'${origin}/wp-json/',user_id:1,user_name:'Fixture User',app_root:'/network'};</script><script type="module" src="/main.js"></script>`,
            });
        }
    });
    await page.goto(origin + '/');
    return page;
}

for (const [name, viewport] of [
    ['a desktop', { width: 1200, height: 800 }],
    ['a phone', { width: 390, height: 800 }],
]) {
    test(`on ${name} a conversation opens, goes back and the window closes by mouse`, async () => {
        const page = await openWindow(viewport);
        const mouse = { timeout: 5000 };
        await page.getByText('Shall we meet on Monday?').click(mouse);
        await page.getByText('The whole message').waitFor();
        await page.getByRole('button', { name: 'Back', exact: true }).first().click(mouse);
        await page.getByText('Shall we meet on Monday?').waitFor();
        await page.getByRole('button', { name: 'Close', exact: true }).click(mouse);
        assert.equal(await page.evaluate(() => window.closings), 1);
        await page.close();
    });
}
