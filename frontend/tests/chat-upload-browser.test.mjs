import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_CHAT_SOURCE_ROOT || root;
const receipts = [];
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-upload-'));
    await build({
        stdin: {
            contents: `
                import React from 'react'; import {createRoot} from 'react-dom/client';
                import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
                import ChatArea from './src/features/messaging/components/ChatArea';
                import {connectToastHost} from './src/shared/feedback/toast';
                const client = new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
                window.notices=[]; connectToastHost();
                window.addEventListener('iarf-toast-show', event=>window.notices.push(event.detail.message));
                function Fixture(){const [thread,setThread]=React.useState('101'); const [draft,setDraft]=React.useState(null); const [mounted,setMounted]=React.useState(true);
                    return <QueryClientProvider client={client}>
                        <button onClick={()=>setThread('101')}>Thread A</button>
                        <button onClick={()=>setThread('202')}>Thread B</button>
                        <button onClick={()=>{setThread(null);setDraft('2');}}>Draft A</button>
                        <button onClick={()=>{setThread(null);setDraft('3');}}>Draft B</button>
                        <button onClick={()=>setMounted(false)}>Unmount chat</button>
                        <button onClick={()=>setMounted(true)}>Mount chat</button>
                        <div style={{height:'650px'}}>{mounted && <ChatArea threadId={thread} newToId={draft}/>}</div>
                    </QueryClientProvider>;
                }
                createRoot(document.getElementById('root')).render(<Fixture/>);
            `,
            resolveDir: sourceRoot,
            sourcefile: 'chat-upload-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src') },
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
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,user_name:'Fixture User',app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (process.env.IARF_CHAT_REPORT) {
        await writeFile(process.env.IARF_CHAT_REPORT, JSON.stringify(receipts, null, 2) + '\n');
    }
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function fixture(width) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    const uploads = [],
        sends = [],
        errors = [],
        unexpected = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== origin) {
            unexpected.push({ method: route.request().method(), path: url.origin + url.pathname });
            await route.abort();
            return;
        }
        if (!url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/media/upload') {
            uploads.push(route);
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages' && route.request().method() === 'POST') {
            sends.push({
                payload: route.request().postDataJSON(),
                headers: route.request().headers(),
            });
            await route.fulfill({ json: { success: true, id: 301, thread_id: 101 } });
            return;
        }
        if (url.pathname.startsWith('/wp-json/iarf/v1/messages/thread-with/')) {
            await route.fulfill({ json: {} });
            return;
        }
        if (url.pathname === '/wp-json/buddypress/v1/members') {
            await route.fulfill({
                json: [{ id: Number(url.searchParams.get('include')), name: 'Draft Recipient' }],
            });
            return;
        }
        const match = url.pathname.match(/^\/wp-json\/iarf\/v1\/messages\/thread\/(101|202)$/);
        if (match && route.request().method() === 'GET') {
            const id = Number(match[1]);
            await route.fulfill({
                json: {
                    id,
                    subject: id === 101 ? 'Conversation A' : 'Conversation B',
                    type: 'thread',
                    messages: [],
                    recipients: [
                        { id: 1, user_id: 1, name: 'Fixture User' },
                        { id: 2, user_id: 2, name: 'Other User' },
                    ],
                },
            });
            return;
        }
        unexpected.push({ method: route.request().method(), path: url.pathname });
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page.getByPlaceholder('Type a message...').waitFor();
    return { page, uploads, sends, errors, unexpected };
}

async function upload(page, name = 'draft.pdf') {
    await page.locator('input[type=file]').setInputFiles({
        name,
        mimeType: 'application/pdf',
        buffer: Buffer.from('fixture document'),
    });
}

async function waitForUploads(uploads, count) {
    const deadline = Date.now() + 3000;
    while (uploads.length < count && Date.now() < deadline) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
    assert.equal(uploads.length, count, 'expected upload transport call count');
}

async function settle(page, route, { id = 71, error, malformed = false } = {}) {
    const response = page.waitForResponse((res) =>
        new URL(res.url()).pathname.endsWith('/wp-json/iarf/v1/media/upload'),
    );
    await route.fulfill({
        status: error ? 500 : 200,
        json: error
            ? { message: error }
            : {
                  id: malformed ? 0 : id,
                  attachment_id: malformed ? 0 : id,
                  source_url: '/fixture.pdf',
                  mime_type: 'application/pdf',
              },
    });
    await (await response).finished();
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
}

for (const width of [390, 1280]) {
    test(`uploaded attachment identity reaches the send API at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await upload(f.page);
            await waitForUploads(f.uploads, 1);
            await settle(f.page, f.uploads[0], { id: 73 });
            await f.page.getByText('draft.pdf', { exact: true }).waitFor();
            await f.page.getByPlaceholder('Type a message...').fill('Message with attachment');
            await f.page.getByRole('button', { name: 'Send message', exact: true }).click();
            const deadline = Date.now() + 3000;
            while (!f.sends.length && Date.now() < deadline)
                await new Promise((resolve) => setTimeout(resolve, 10));
            assert.equal(f.sends.length, 1);
            const { payload, headers } = f.sends[0];
            assert.equal(payload.attachment_id, 73);
            assert.equal(payload.id, 101);
            assert.equal(payload.context, 'edit');
            assert.match(payload.message, /Message with attachment/);
            assert.doesNotMatch(payload.message, /fixture\.pdf|draft\.pdf/);
            assert.match(payload.idempotency_key, /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.equal(headers['idempotency-key'], payload.idempotency_key);
            receipts.push({
                case: 'upload_to_send',
                width,
                attachmentId: payload.attachment_id,
                threadId: payload.id,
                uploads: f.uploads.length,
                sends: f.sends.length,
            });
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    test(`same-tick drops start one upload at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await f.page.locator('form').evaluate((form) => {
                for (const name of ['first.pdf', 'second.pdf']) {
                    const transfer = new DataTransfer();
                    transfer.items.add(new File(['fixture'], name, { type: 'application/pdf' }));
                    form.dispatchEvent(
                        new DragEvent('drop', { bubbles: true, dataTransfer: transfer }),
                    );
                }
            });
            await f.page.waitForFunction(() => document.querySelector('textarea').disabled);
            // Await the actual transport calls, then allow the second conversion continuation to run.
            await new Promise((resolve) => setTimeout(resolve, 100));
            const count = f.uploads.length;
            receipts.push({ case: 'same_tick', width, count });
            assert.equal(count, 1);
            await settle(f.page, f.uploads[0]);
            await f.page.getByText('first.pdf', { exact: true }).waitFor();
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    test(`an old upload cannot attach to another conversation at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await upload(f.page);
            await waitForUploads(f.uploads, 1);
            await f.page.getByRole('button', { name: 'Thread B', exact: true }).click();
            await settle(f.page, f.uploads[0]);
            await f.page.waitForFunction(() => !document.querySelector('textarea').disabled);
            await f.page.getByPlaceholder('Type a message...').fill('Draft for B');
            const attached = await f.page.getByText('draft.pdf', { exact: true }).count();
            receipts.push({ case: 'changed_conversation', width, attached });
            assert.equal(attached, 0);
            assert.equal(
                await f.page.getByPlaceholder('Type a message...').inputValue(),
                'Draft for B',
            );
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    for (const malformed of [false, true]) {
        test(`failed ${malformed ? 'identity' : 'transport'} releases upload for retry at ${width}px`, async () => {
            const f = await fixture(width);
            try {
                await f.page.getByPlaceholder('Type a message...').fill('Keep this draft');
                await upload(f.page);
                await waitForUploads(f.uploads, 1);
                await settle(
                    f.page,
                    f.uploads[0],
                    malformed ? { malformed } : { error: 'Fixture upload failure' },
                );
                assert.equal(
                    await f.page.getByPlaceholder('Type a message...').isDisabled(),
                    false,
                );
                assert.equal(
                    await f.page.getByPlaceholder('Type a message...').inputValue(),
                    'Keep this draft',
                );
                assert.equal(await f.page.locator('input[type=file]').inputValue(), '');
                assert.equal(await f.page.getByText('draft.pdf', { exact: true }).count(), 0);
                const notices = await f.page.evaluate(() => window.notices);
                assert.equal(notices.length, 1);
                assert.match(
                    notices[0],
                    malformed ? /usable attachment identity/ : /Fixture upload failure/,
                );
                await upload(f.page);
                await waitForUploads(f.uploads, 2);
                await settle(f.page, f.uploads[1]);
                await f.page.getByText('draft.pdf', { exact: true }).waitFor();
                assert.equal(await f.page.locator('input[type=file]').inputValue(), '');
                receipts.push({
                    case: malformed ? 'invalid_identity_retry' : 'transport_retry',
                    width,
                    uploads: f.uploads.length,
                    notices,
                    draft: await f.page.getByPlaceholder('Type a message...').inputValue(),
                });
                assert.deepEqual(f.errors, []);
                assert.deepEqual(f.unexpected, []);
            } finally {
                await f.page.close();
            }
        });
    }

    test(`old completion cannot unlock or replace B's pending upload at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await upload(f.page, 'from-A.pdf');
            await waitForUploads(f.uploads, 1);
            await f.page.getByRole('button', { name: 'Thread B', exact: true }).click();
            assert.equal(await f.page.getByPlaceholder('Type a message...').isDisabled(), false);
            assert.equal(await f.page.locator('input[type=file]').inputValue(), '');
            await upload(f.page, 'from-B.pdf');
            await waitForUploads(f.uploads, 2);
            await settle(f.page, f.uploads[0], { error: 'Obsolete A failure' });
            assert.equal(await f.page.getByPlaceholder('Type a message...').isDisabled(), true);
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            assert.match(await f.page.locator('input[type=file]').inputValue(), /from-B\.pdf$/);
            await settle(f.page, f.uploads[1], { id: 72 });
            await f.page.getByText('from-B.pdf', { exact: true }).waitFor();
            assert.equal(await f.page.getByText('from-A.pdf', { exact: true }).count(), 0);
            receipts.push({
                case: 'overlapping_conversations',
                width,
                uploads: f.uploads.length,
                notices: await f.page.evaluate(() => window.notices),
            });
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    test(`returning to A does not revive its abandoned upload at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await upload(f.page, 'abandoned.pdf');
            await waitForUploads(f.uploads, 1);
            await f.page.getByRole('button', { name: 'Thread B', exact: true }).click();
            await f.page.getByRole('button', { name: 'Thread A', exact: true }).click();
            await settle(f.page, f.uploads[0]);
            assert.equal(await f.page.getByText('abandoned.pdf', { exact: true }).count(), 0);
            assert.equal(await f.page.getByPlaceholder('Type a message...').isDisabled(), false);
            await upload(f.page, 'current.pdf');
            await waitForUploads(f.uploads, 2);
            await settle(f.page, f.uploads[1]);
            await f.page.getByText('current.pdf', { exact: true }).waitFor();
            receipts.push({ case: 'return_to_scope', width, uploads: f.uploads.length });
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    test(`unmounted chat ignores late upload errors at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await upload(f.page);
            await waitForUploads(f.uploads, 1);
            await f.page.getByRole('button', { name: 'Unmount chat', exact: true }).click();
            await settle(f.page, f.uploads[0], { error: 'Unmounted failure' });
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            await f.page.getByRole('button', { name: 'Mount chat', exact: true }).click();
            await upload(f.page, 'remounted.pdf');
            await waitForUploads(f.uploads, 2);
            await settle(f.page, f.uploads[1]);
            await f.page.getByText('remounted.pdf', { exact: true }).waitFor();
            receipts.push({
                case: 'unmount',
                width,
                uploads: f.uploads.length,
                notices: await f.page.evaluate(() => window.notices),
            });
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });

    test(`recipient draft changes abandon pending attachments at ${width}px`, async () => {
        const f = await fixture(width);
        try {
            await f.page.getByRole('button', { name: 'Draft A', exact: true }).click();
            await upload(f.page, 'recipient-A.pdf');
            await waitForUploads(f.uploads, 1);
            await f.page.getByRole('button', { name: 'Draft B', exact: true }).click();
            await settle(f.page, f.uploads[0]);
            assert.equal(await f.page.getByText('recipient-A.pdf', { exact: true }).count(), 0);
            assert.equal(await f.page.getByPlaceholder('Type a message...').isDisabled(), false);
            await upload(f.page, 'recipient-B.pdf');
            await waitForUploads(f.uploads, 2);
            await settle(f.page, f.uploads[1]);
            await f.page.getByText('recipient-B.pdf', { exact: true }).waitFor();
            receipts.push({ case: 'recipient_scope', width, uploads: f.uploads.length });
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
        } finally {
            await f.page.close();
        }
    });
}
