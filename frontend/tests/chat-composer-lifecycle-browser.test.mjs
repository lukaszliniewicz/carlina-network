import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { existsSync } from 'node:fs';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_CHAT_SOURCE_ROOT || root;
const receipts = [];
const renamedStore = existsSync(path.join(sourceRoot, 'src/features/messaging/chatDraftStore.ts'));
const storeImport = renamedStore
    ? "import {createChatDraftStore as createChatComposerStore} from './src/features/messaging/chatDraftStore';"
    : "import {createChatComposerStore} from './src/features/messaging/chatComposerStore';";
const qaDir = process.env.IARF_CHAT_QA_DIR;
let qaCss = '';
let directory, server, browser, origin;
before(async () => {
    if (qaDir) {
        const manifest = JSON.parse(
            await readFile(path.join(qaDir, '.vite/manifest.json'), 'utf8'),
        );
        const visited = new Set(),
            css = new Set();
        const visit = (key) => {
            if (visited.has(key)) return;
            visited.add(key);
            const entry = manifest[key];
            for (const file of entry.css || []) css.add(file);
            for (const dependency of entry.imports || []) visit(dependency);
        };
        visit('index.html');
        visit('src/features/messaging/components/ChatArea.tsx');
        qaCss = (
            await Promise.all([...css].map((file) => readFile(path.join(qaDir, file), 'utf8')))
        ).join('\n');
    }
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-composer-'));
    await build({
        stdin: {
            contents: `
                import React from 'react'; import {createRoot} from 'react-dom/client';
                import {connectToastHost} from './src/shared/feedback/toast';
                import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
                import ChatArea from './src/features/messaging/components/ChatArea';
                ${process.env.IARF_CHAT_CHARACTERIZE ? 'const createChatComposerStore=()=>({});' : storeImport}
                const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
                window.client=client; window.created=[]; window.metrics={formats:0,commits:[]};
                window.toasts=[]; window.addEventListener('iarf-toast-show',(event)=>window.toasts.push(event.detail)); connectToastHost();
                const format=Date.prototype.toLocaleTimeString;
                Date.prototype.toLocaleTimeString=function(...args){window.metrics.formats++;return format.apply(this,args);};
                const cancel=client.cancelQueries.bind(client);
                client.cancelQueries=async (...args)=>{if(window.holdCancel){window.cancelStarted=true;await new Promise(resolve=>window.releaseCancel=resolve);}return cancel(...args);};
                window.incoming=()=>client.setQueryData(['messages','101'],old=>({...old,pages:old.pages.map((page,i)=>i? page:{...page,messages:[...page.messages,{id:999,thread_id:101,sender_id:2,type:'text',message:{rendered:'Arrived while pending'},date:'2026-10-05T10:00:00Z'}]})}));
                function Fixture(){const [thread,setThread]=React.useState('101'),[draft,setDraft]=React.useState(null),[mounted,setMounted]=React.useState(true);
                    return <QueryClientProvider client={client}>
                      <button onClick={()=>setThread('101')}>Thread A</button><button onClick={()=>setThread('202')}>Thread B</button>
                      <button onClick={()=>{setThread(null);setDraft('2');}}>Draft A</button><button onClick={()=>{setThread(null);setDraft('3');}}>Draft B</button>
                      <button onClick={()=>{setThread(null);setDraft('2,3');}}>Draft pair</button><button onClick={()=>{setThread(null);setDraft('3,2,3');}}>Same recipients reordered</button>
                      <button onClick={()=>{setThread(null);setDraft(null);}}>No selection</button>
                      <button onClick={()=>setMounted(false)}>Unmount chat</button><button onClick={()=>setMounted(true)}>Mount chat</button>
                      <React.Profiler id="chat" onRender={(...args)=>window.metrics.commits.push(args[2])}>
                      <div style={{height:'650px'}}>{mounted && <ChatArea threadId={thread} newToId={draft} onThreadCreated={id=>{window.created.push(id);setThread(String(id));setDraft(null);}}/>}</div>
                      </React.Profiler>
                    </QueryClientProvider>;
                }
                createRoot(document.getElementById('root')).render(<Fixture/>);`,
            resolveDir: sourceRoot,
            sourcefile: 'chat-composer-fixture.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src'), 'react-dom/client': 'react-dom/profiling' },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        if (request.url === '/fixture.css') {
            response.setHeader('Content-Type', 'text/css');
            response.end(qaCss);
        } else if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/') {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">${qaDir ? '<link rel="stylesheet" href="/fixture.css">' : ''}</head><body style="--wp--preset--color--primary:#246fbd;--wp--preset--color--primary-dark:#1a5494;--wp--preset--color--background-alt:#f8f9fa;--wp--preset--color--border:#dee2e6;--wp--preset--color--foreground:#343a40;--wp--preset--color--text-muted:#6c757d"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,user_name:'Fixture User',app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (process.env.IARF_CHAT_COMPOSER_REPORT)
        await writeFile(
            process.env.IARF_CHAT_COMPOSER_REPORT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function fixture(width, history = 2, attachmentInMessage = false) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    const apiCalls = [];
    const sends = [],
        updates = [],
        lookups = [],
        errors = [],
        unexpected = [];
    let holdLookups = false;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/*', async (route) => {
        const request = route.request(),
            url = new URL(request.url()),
            method = request.method();
        if (url.origin !== origin) {
            unexpected.push(url.origin + url.pathname);
            await route.abort();
            return;
        }
        if (url.pathname.startsWith('/wp-json/')) apiCalls.push({ method, path: url.pathname });
        if (!url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/messages' && method === 'POST') {
            sends.push(route);
            return;
        }
        if (/^\/wp-json\/iarf\/v1\/messages\/\d+$/.test(url.pathname) && method === 'POST') {
            updates.push(route);
            return;
        }
        if (url.pathname.includes('/messages/thread-with/')) {
            if (holdLookups) lookups.push(route);
            else await route.fulfill({ json: {} });
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/media/upload') {
            await route.fulfill({
                json: {
                    attachment_id: 71,
                    url: origin + '/file.pdf',
                    type: 'application/pdf',
                    name: 'draft.pdf',
                },
            });
            return;
        }
        if (url.pathname === '/wp-json/buddypress/v1/members') {
            await route.fulfill({
                json: [{ id: Number(url.searchParams.get('include')), name: 'Draft Recipient' }],
            });
            return;
        }
        const match = url.pathname.match(/^\/wp-json\/iarf\/v1\/messages\/thread\/(101|202|303)$/);
        if (match && method === 'GET') {
            const id = Number(match[1]);
            await route.fulfill({
                json: {
                    id,
                    subject: `Conversation ${id}`,
                    type: 'thread',
                    recipients: [
                        { id: 1, user_id: 1, name: 'Fixture User' },
                        { id: 2, user_id: 2, name: 'Other User' },
                    ],
                    messages: Array.from({ length: history }, (_, i) => ({
                        id: id * 10 + i,
                        thread_id: id,
                        sender_id: (i % 2) + 1,
                        type: 'text',
                        message: { rendered: `Message ${id}-${i}` },
                        date: '2026-10-05T10:00:00Z',
                        iarf_likes: [],
                        attachments:
                            attachmentInMessage && i === 0
                                ? [
                                      {
                                          attachment_id: 71,
                                          name: 'existing.pdf',
                                          mime_type: 'application/pdf',
                                          media_type: 'file',
                                          status: 'ready',
                                          url: origin + '/existing.pdf',
                                      },
                                  ]
                                : [],
                    })),
                },
            });
            return;
        }
        if (method === 'POST' && /\/messages\/thread\/\d+\/read$/.test(url.pathname)) {
            await route.fulfill({ json: { success: true } });
            return;
        }
        unexpected.push({ method, path: url.pathname });
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page.getByPlaceholder('Type a message...').waitFor();
    await page.getByText('Message 101-0', { exact: true }).waitFor();
    return {
        page,
        sends,
        apiCalls,
        updates,
        lookups,
        holdLookups: () => (holdLookups = true),
        errors,
        unexpected,
    };
}
/** Waits until the open has sent its read, so a count taken after it starts from that read. */
async function waitForRead(f) {
    const deadline = Date.now() + 3000;
    while (!f.apiCalls.some((call) => call.path.endsWith('/read')) && Date.now() < deadline)
        await new Promise((resolve) => setTimeout(resolve, 15));
}

async function waitCount(list, count) {
    const deadline = Date.now() + 3000;
    while (list.length < count && Date.now() < deadline)
        await new Promise((resolve) => setTimeout(resolve, 15));
    assert.equal(list.length, count);
}
async function settle(route, status = 200, body = { success: true, id: 301, thread_id: 101 }) {
    await route.fulfill({ status, json: body });
}
async function finish(f, name, width) {
    assert.deepEqual(f.errors, []);
    assert.deepEqual(f.unexpected, []);
    receipts.push({ name, width, passed: true });
    await f.page.close();
}
const input = (page) => page.getByPlaceholder('Type a message...');
const send = (page) => page.getByRole('button', { name: 'Send message', exact: true });
/** The rows of sends not yet confirmed: each bubble has a red border, and its row holds its actions. */
const unsentRows = (page) => page.locator('div.border-red-300').locator('xpath=../..');
const unsentRow = (page) => unsentRows(page).first();
for (const width of [390, 1280]) {
    test(`draft text and reply survive navigation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Draft A');
        await p.getByRole('button', { name: 'Reply to message', exact: true }).first().click();
        await p.getByRole('button', { name: 'Thread B', exact: true }).click();
        assert.equal(await input(p).inputValue(), '');
        await input(p).fill('Draft B');
        await p.getByRole('button', { name: 'No selection', exact: true }).click();
        await p.getByRole('button', { name: 'Thread A', exact: true }).click();
        assert.equal(await input(p).inputValue(), 'Draft A');
        await p.getByText('Replying to Fixture User', { exact: true }).waitFor();
        await finish(f, 'draft navigation', width);
    });
    test(`send captures destination before cache cancellation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.evaluate(() => (window.holdCancel = true));
        await input(p).fill('Captured A');
        await send(p).click();
        await p.waitForFunction(() => window.cancelStarted);
        await p.getByRole('button', { name: 'Thread B', exact: true }).click();
        await input(p).fill('Later B');
        await p.evaluate(() => {
            window.holdCancel = false;
            window.releaseCancel();
        });
        await waitCount(f.sends, 1);
        assert.equal(f.sends[0].request().postDataJSON().id, 101);
        assert.equal(await input(p).inputValue(), 'Later B');
        await settle(f.sends[0]);
        await send(p).waitFor({ state: 'visible' });
        await finish(f, 'captured destination', width);
    });
    test(`failed send removes only its optimistic message and stays as not sent (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Failed A');
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.evaluate(() => window.incoming());
        await settle(f.sends[0], 500, { message: 'Fixture rejection' });
        await unsentRow(p).getByText('Failed A', { exact: true }).waitFor();
        const cache = await p.evaluate(() => window.client.getQueryData(['messages', '101']));
        const ids = cache.pages.flatMap((page) => page.messages.map((m) => String(m.id)));
        assert.ok(ids.includes('999'));
        assert.ok(!ids.some((id) => id.startsWith('temp-')));
        assert.equal(await input(p).inputValue(), '');
        await p.waitForFunction(() => window.toasts.length === 1);
        assert.match(JSON.stringify(await p.evaluate(() => window.toasts[0])), /Conversation 101/);
        await finish(f, 'owned rollback', width);
    });
    test(`two failed sends stay in the order they were made (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('First failed');
        await send(p).click();
        await waitCount(f.sends, 1);
        await settle(f.sends[0], 500, { message: 'First rejection' });
        await unsentRow(p).getByText('First failed', { exact: true }).waitFor();
        await input(p).fill('Second failed');
        await send(p).click();
        await waitCount(f.sends, 2);
        await settle(f.sends[1], 500, { message: 'Second rejection' });
        await unsentRows(p).nth(1).getByText('Second failed', { exact: true }).waitFor();
        assert.deepEqual(await p.locator('div.border-red-300 p').allTextContents(), [
            'First failed',
            'Second failed',
        ]);
        await finish(f, 'failed send order', width);
    });
    test(`late new-conversation success preserves the selected draft (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await input(p).fill('New A');
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.getByRole('button', { name: 'Draft B', exact: true }).click();
        await input(p).fill('New B');
        await settle(f.sends[0], 200, { success: true, id: 304, thread_id: 303 });
        await p.waitForFunction(
            () => !document.querySelector('[aria-label="Send message"]').disabled,
        );
        assert.deepEqual(await p.evaluate(() => window.created), []);
        assert.equal(await input(p).inputValue(), 'New B');
        await finish(f, 'late draft success', width);
    });
    test(`late existing-thread lookup cannot redirect another draft (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        f.holdLookups();
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await waitCount(f.lookups, 1);
        await p.getByRole('button', { name: 'Draft B', exact: true }).click();
        await waitCount(f.lookups, 2);
        await input(p).fill('Lookup B');
        await settle(f.lookups[0], 200, { thread_id: 303 });
        await settle(f.lookups[1], 200, {});
        await p.waitForTimeout(100);
        assert.deepEqual(await p.evaluate(() => window.created), []);
        assert.equal(await input(p).inputValue(), 'Lookup B');
        await finish(f, 'obsolete lookup', width);
    });
    test(`edits acquire a same-tick lock and preserve later input (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Edit message', exact: true }).first().click();
        await input(p).fill('Edited A');
        await input(p).evaluate((el) => {
            const form = el.closest('form');
            form.requestSubmit();
            form.requestSubmit();
        });
        await waitCount(f.updates, 1);
        await input(p).fill('Later text');
        await settle(f.updates[0], 200, { success: true, message: { rendered: 'Edited A' } });
        await p.waitForFunction(
            () => !document.querySelector('[aria-label="Send message"]').disabled,
        );
        assert.equal(await input(p).inputValue(), 'Later text');
        await finish(f, 'edit lock', width);
    });
    test(`a resend keeps its key, and changed text gets a new key (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Retry');
        await send(p).click();
        await waitCount(f.sends, 1);
        await settle(f.sends[0], 500, { message: 'Retry fixture' });
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).click();
        await waitCount(f.sends, 2);
        const one = f.sends[0].request().postDataJSON(),
            two = f.sends[1].request().postDataJSON();
        assert.equal(one.idempotency_key, two.idempotency_key);
        assert.equal(two.idempotency_key, f.sends[1].request().headers()['idempotency-key']);
        await settle(f.sends[1], 500, { message: 'Retry fixture' });
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).waitFor();
        await input(p).fill('Changed retry');
        await send(p).click();
        await waitCount(f.sends, 3);
        assert.notEqual(two.idempotency_key, f.sends[2].request().postDataJSON().idempotency_key);
        await settle(f.sends[2]);
        await finish(f, 'retry identity', width);
    });

    test(`a send on its way survives a reload as not sent, and its retry keeps the key (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Reload me');
        await send(p).click();
        await waitCount(f.sends, 1);
        const firstKey = f.sends[0].request().postDataJSON().idempotency_key;
        // The server never answers: the page is reloaded while the send is still on its way.
        await p.reload();
        await p.getByPlaceholder('Type a message...').waitFor();
        await unsentRow(p).getByText('Reload me', { exact: true }).waitFor();
        await unsentRow(p).getByText('Not sent', { exact: true }).waitFor();
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).click();
        await waitCount(f.sends, 2);
        assert.equal(f.sends[1].request().postDataJSON().idempotency_key, firstKey);
        await settle(f.sends[1]);
        await p.waitForFunction(() => !document.querySelector('div.border-red-300'));
        await finish(f, 'reload keeps a send', width);
    });

    test(`a resend on its way survives a reload, and its next retry keeps the key (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Resent once');
        await send(p).click();
        await waitCount(f.sends, 1);
        await settle(f.sends[0], 500, { message: 'Resend fixture' });
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).click();
        await waitCount(f.sends, 2);
        const key = f.sends[1].request().postDataJSON().idempotency_key;
        await p.reload();
        await p.getByPlaceholder('Type a message...').waitFor();
        await unsentRow(p).getByText('Resent once', { exact: true }).waitFor();
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).click();
        await waitCount(f.sends, 3);
        assert.equal(f.sends[2].request().postDataJSON().idempotency_key, key);
        await settle(f.sends[2]);
        await p.waitForFunction(() => !document.querySelector('div.border-red-300'));
        await finish(f, 'reload keeps a resend', width);
    });

    test(`a send on its way shows one row, its own, until the server answers (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('One row');
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.getByText('One row', { exact: true }).waitFor();
        assert.equal(await unsentRows(p).count(), 0);
        assert.equal(await p.getByText('One row', { exact: true }).count(), 1);
        await settle(f.sends[0]);
        await p.waitForFunction(() => !document.querySelector('div.border-red-300'));
        assert.equal(await p.getByText('One row', { exact: true }).count(), 1);
        await finish(f, 'one row on its way', width);
    });

    test(`a message that was not sent can be discarded, and stays discarded (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Discard me');
        await send(p).click();
        await waitCount(f.sends, 1);
        await settle(f.sends[0], 500, { message: 'Discard fixture' });
        await unsentRow(p).getByText('Discard me', { exact: true }).waitFor();
        await unsentRow(p).getByRole('button', { name: 'Discard draft', exact: true }).click();
        await p.waitForFunction(() => !document.querySelector('div.border-red-300'));
        await p.reload();
        await p.getByText('Message 101-0', { exact: true }).waitFor();
        assert.equal(await unsentRows(p).count(), 0);
        await finish(f, 'discard', width);
    });

    test(`a failed send stays in its conversation with its file and reply until it is put back (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Failed attachment reply');
        await p.getByRole('button', { name: 'Reply to message', exact: true }).first().click();
        await p.locator('input[type=file]').setInputFiles({
            name: 'draft.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from('fixture'),
        });
        await p.getByText('draft.pdf', { exact: true }).waitFor();
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.getByRole('button', { name: 'Thread B', exact: true }).click();
        await input(p).fill('Keep B');
        await settle(f.sends[0], 500, { message: 'Failure after navigation' });
        await p.waitForFunction(() => window.toasts.length === 1);
        assert.match(JSON.stringify(await p.evaluate(() => window.toasts[0])), /Conversation 101/);
        assert.equal(await input(p).inputValue(), 'Keep B');
        await p.getByRole('button', { name: 'Thread A', exact: true }).click();
        assert.equal(await input(p).inputValue(), '');
        await unsentRow(p).getByText('Failed attachment reply', { exact: true }).waitFor();
        await unsentRow(p).getByText('draft.pdf', { exact: true }).waitFor();
        await unsentRow(p).getByText('Replying to Fixture User', { exact: true }).waitFor();
        await unsentRow(p).getByRole('button', { name: 'Edit message', exact: true }).click();
        assert.equal(await input(p).inputValue(), 'Failed attachment reply');
        await p.getByText('draft.pdf', { exact: true }).waitFor();
        await p.getByText('Replying to Fixture User', { exact: true }).waitFor();
        await finish(f, 'full failed draft', width);
    });
    test(`new thread adoption carries input typed during the send (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await input(p).fill('First message');
        await send(p).click();
        await waitCount(f.sends, 1);
        assert.equal(await input(p).inputValue(), '');
        await input(p).fill('Next message');
        await settle(f.sends[0], 200, { success: true, id: 304, thread_id: 303 });
        await p.getByText('Message 303-0', { exact: true }).waitFor();
        assert.equal(await input(p).inputValue(), 'Next message');
        assert.deepEqual(await p.evaluate(() => window.created), [303]);
        await finish(f, 'thread adoption', width);
    });
    test(`returning to a draft cannot revive an old navigation callback (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await input(p).fill('Old A');
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.getByRole('button', { name: 'Draft B', exact: true }).click();
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await input(p).fill('Returned A');
        await settle(f.sends[0], 200, { success: true, id: 304, thread_id: 303 });
        await p.waitForFunction(
            () => !document.querySelector('[aria-label="Send message"]').disabled,
        );
        assert.deepEqual(await p.evaluate(() => window.created), []);
        assert.equal(await input(p).inputValue(), 'Returned A');
        await finish(f, 'return lifetime', width);
    });
    test(`same-tick sends issue one command and success retires its key (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Repeat');
        await input(p).evaluate((el) => {
            el.closest('form').requestSubmit();
            el.closest('form').requestSubmit();
        });
        await waitCount(f.sends, 1);
        const key = f.sends[0].request().postDataJSON().idempotency_key;
        await settle(f.sends[0]);
        await p.waitForFunction(
            () => !document.querySelector('[aria-label="Send message"]').disabled,
        );
        await input(p).fill('Repeat');
        await send(p).click();
        await waitCount(f.sends, 2);
        assert.notEqual(key, f.sends[1].request().postDataJSON().idempotency_key);
        await settle(f.sends[1]);
        await finish(f, 'send lock and key retirement', width);
    });
    test(`completion after unmount cannot touch a remounted chat (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Draft A', exact: true }).click();
        await input(p).fill('Unmounted send');
        await send(p).click();
        await waitCount(f.sends, 1);
        await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
        await p.getByRole('button', { name: 'Draft B', exact: true }).click();
        await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
        await input(p).fill('Remounted B');
        await settle(f.sends[0], 200, { success: true, id: 304, thread_id: 303 });
        await p.waitForTimeout(80);
        assert.deepEqual(await p.evaluate(() => window.created), []);
        assert.equal(await input(p).inputValue(), 'Remounted B');
        await finish(f, 'unmounted completion', width);
    });

    test(`editing structured attachments keeps stable IDs and supports removal (${width})`, async () => {
        const f = await fixture(width, 2, true),
            p = f.page;
        await p.getByRole('button', { name: 'Edit message', exact: true }).first().click();
        await input(p).fill('With original attachment');
        await send(p).click();
        await waitCount(f.updates, 1);
        assert.equal(f.updates[0].request().postDataJSON().attachment_id, 71);
        await settle(f.updates[0], 500, { message: 'Edit rejected' });
        await p.waitForFunction(
            () => !document.querySelector('[aria-label="Send message"]').disabled,
        );
        await p.getByRole('button', { name: 'Remove attachment', exact: true }).click();
        await send(p).click();
        await waitCount(f.updates, 2);
        assert.equal(f.updates[1].request().postDataJSON().attachment_id, null);
        await settle(f.updates[1], 200, {
            success: true,
            message: { rendered: 'With original attachment' },
        });
        await finish(f, 'structured edit attachment', width);
    });
    test(`slash-time input remains local to its draft and renders semantic markup (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('/time 05-10-2026 12:30 UTC');
        await send(p).click();
        await waitCount(f.sends, 1);
        const html = f.sends[0].request().postDataJSON().message;
        assert.match(html, /<time/);
        assert.match(html, /data-iarf-source-timezone="UTC"/);
        await settle(f.sends[0]);
        await finish(f, 'semantic local time', width);
    });

    test(`widget-owned drafts survive conversation-view unmount (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Widget draft');
        await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
        await p.getByRole('button', { name: 'Thread B', exact: true }).click();
        await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
        assert.equal(await input(p).inputValue(), '');
        await input(p).fill('Other widget draft');
        await p.getByRole('button', { name: 'Thread A', exact: true }).click();
        assert.equal(await input(p).inputValue(), 'Widget draft');
        await finish(f, 'widget draft lifetime', width);
    });

    test(`clearing the box does not hide a failed send, which stays as not sent (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await input(p).fill('Old failed send');
        await send(p).click();
        await waitCount(f.sends, 1);
        await input(p).fill('Changed mind');
        await input(p).fill('');
        await settle(f.sends[0], 500, { message: 'Rejected after deliberate clear' });
        await unsentRow(p).getByText('Old failed send', { exact: true }).waitFor();
        assert.equal(await input(p).inputValue(), '');
        await finish(f, 'deliberate draft clear', width);
    });

    test(`recipient order and duplicates preserve an equivalent retry key (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Draft pair', exact: true }).click();
        await input(p).fill('Equivalent recipients');
        await send(p).click();
        await waitCount(f.sends, 1);
        await settle(f.sends[0], 500, { message: 'Recipient retry' });
        await unsentRow(p).getByText('Equivalent recipients', { exact: true }).waitFor();
        await p.getByRole('button', { name: 'Same recipients reordered', exact: true }).click();
        await unsentRow(p).getByText('Equivalent recipients', { exact: true }).waitFor();
        await unsentRow(p).getByRole('button', { name: 'Retry', exact: true }).click();
        await waitCount(f.sends, 2);
        const first = f.sends[0].request().postDataJSON(),
            retry = f.sends[1].request().postDataJSON();
        assert.deepEqual(first.recipients, [2, 3]);
        assert.deepEqual(retry.recipients, [2, 3]);
        assert.equal(first.idempotency_key, retry.idempotency_key);
        await settle(f.sends[1], 200, { success: true, id: 304, thread_id: 303 });
        await finish(f, 'canonical recipient retry', width);
    });
    test(`100-message composer updates do not repaint history (${width})`, async () => {
        const trials = [];
        for (let trial = 0; trial < 5; trial++) {
            const f = await fixture(width, 100),
                p = f.page;
            // Opening sends its read a second after the history loads; the baseline comes after it.
            await waitForRead(f);
            const apiCount = f.apiCalls.length;
            await p.evaluate(() => (window.metrics = { formats: 0, commits: [] }));
            await input(p).pressSequentially('twenty characters!!!');
            const typing = await p.evaluate(() => window.metrics);
            assert.equal(typing.formats, 0);
            await p.evaluate(() => (window.metrics = { formats: 0, commits: [] }));
            await p.getByRole('button', { name: 'Reply to message', exact: true }).first().click();
            const reply = await p.evaluate(() => window.metrics);
            assert.equal(f.apiCalls.length, apiCount);
            trials.push({ typing, reply, composerApiRequests: f.apiCalls.length - apiCount });
            if (!process.env.IARF_CHAT_CHARACTERIZE) assert.equal(reply.formats, 0);
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
            await p.close();
        }
        receipts.push({
            name: '100-message render work',
            width,
            trials,
            passed: true,
            limitations:
                'Production React profiling fixture, no application CSS or field INP; local JS render evidence only.',
        });
    });
}

if (qaDir)
    for (const width of [390, 1280])
        test(`styled composer visual acceptance (${width})`, async () => {
            const f = await fixture(width),
                p = f.page;
            await input(p).fill('Saved draft with a reply and an attachment.');
            await p.getByRole('button', { name: 'Reply to message', exact: true }).first().click();
            await p.locator('input[type=file]').setInputFiles({
                name: 'draft.pdf',
                mimeType: 'application/pdf',
                buffer: Buffer.from('fixture'),
            });
            await p.getByText('draft.pdf', { exact: true }).waitFor();
            await p.evaluate(async () => {
                await Promise.all(
                    document
                        .getAnimations()
                        .filter((animation) =>
                            Number.isFinite(animation.effect.getComputedTiming().iterations),
                        )
                        .map((animation) => animation.finished.catch(() => {})),
                );
            });
            const overflow = await p.evaluate(
                () => document.documentElement.scrollWidth > innerWidth,
            );
            assert.equal(overflow, false);
            await p.screenshot({
                path: process.env.IARF_CHAT_SCREENSHOT_PREFIX + '-' + width + '.png',
                fullPage: true,
            });
            await finish(f, 'styled composer', width);
        });
