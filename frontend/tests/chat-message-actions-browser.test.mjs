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
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-actions-'));
    await build({
        stdin: {
            contents: `
                import React from 'react'; import {createRoot} from 'react-dom/client';
                import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
                import ChatArea from './src/features/messaging/components/ChatArea';
                import {connectDialogHost} from './src/shared/feedback/dialog';
                import {connectToastHost} from './src/shared/feedback/toast';
                connectDialogHost();connectToastHost();window.dialogs=[];window.toasts=[];
                window.addEventListener('iarf-dialog-request',e=>window.dialogs.push(e.detail));
                window.addEventListener('iarf-toast-show',e=>window.toasts.push(e.detail));
                const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
                window.client=client;
                const cancel=client.cancelQueries.bind(client);
                client.cancelQueries=async (...args)=>{if(window.holdCancel){window.cancelStarted=true;await new Promise(resolve=>window.releaseCancel=resolve);}return cancel(...args);};
                window.incoming=()=>client.setQueryData(['messages','101'],old=>({...old,pages:old.pages.map((page,i)=>i?page:{...page,messages:[...page.messages,{id:999,thread_id:101,sender_id:2,type:'text',message:{rendered:'Arrived while pending'},date:'2026-10-05T10:01:00Z',iarf_likes:[]}]})}));
                function Fixture(){const [thread,setThread]=React.useState('101'),[mounted,setMounted]=React.useState(true);return <QueryClientProvider client={client}>
                    <button onClick={()=>setThread('101')}>Thread A</button><button onClick={()=>setThread('202')}>Thread B</button>
                    <button onClick={()=>setMounted(false)}>Unmount chat</button><button onClick={()=>setMounted(true)}>Mount chat</button>
                    <div style={{height:'650px'}}>{mounted&&<ChatArea threadId={thread}/>}</div>
                </QueryClientProvider>;}createRoot(document.getElementById('root')).render(<Fixture/>);`,
            resolveDir: sourceRoot,
            sourcefile: 'chat-actions-fixture.tsx',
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
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (process.env.IARF_CHAT_ACTIONS_REPORT)
        await writeFile(
            process.env.IARF_CHAT_ACTIONS_REPORT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function fixture(width, initiallyLiked = false) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    const actions = [],
        calls = [],
        errors = [],
        unexpected = [];
    const threads = new Map(
        [101, 202].map((id) => [
            id,
            {
                id,
                subject: `Conversation ${id}`,
                recipients: [
                    { user_id: 1, name: 'Fixture User' },
                    { user_id: 2, name: 'Other User' },
                ],
                messages: [0, 1].map((i) => ({
                    id: id * 10 + i,
                    thread_id: id,
                    sender_id: i + 1,
                    type: 'text',
                    message: { rendered: `Message ${id}-${i}` },
                    date: '2026-10-05T10:00:00Z',
                    iarf_likes: [],
                })),
            },
        ]),
    );
    if (initiallyLiked) threads.get(101).messages[0].iarf_likes = [1, 3];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.route('**/*', async (route) => {
        const request = route.request(),
            url = new URL(request.url()),
            method = request.method();
        if (url.origin !== origin) {
            unexpected.push(url.origin + url.pathname);
            await route.abort();
            return;
        }
        if (!url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        calls.push({ method, path: url.pathname });
        const thread = url.pathname.match(/^\/wp-json\/iarf\/v1\/messages\/thread\/(101|202)$/);
        if (thread && method === 'GET') {
            await route.fulfill({ json: threads.get(Number(thread[1])) });
            return;
        }
        if (
            /^\/wp-json\/iarf\/v1\/messages\/\d+(\/like)?$/.test(url.pathname) &&
            ['POST', 'DELETE'].includes(method)
        ) {
            actions.push(route);
            return;
        }
        unexpected.push({ method, path: url.pathname });
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page.getByText('Message 101-0', { exact: true }).waitFor();
    return { page, actions, calls, errors, unexpected, threads };
}
async function count(list, n) {
    const deadline = Date.now() + 3000;
    while (list.length < n && Date.now() < deadline)
        await new Promise((resolve) => setTimeout(resolve, 15));
    assert.equal(list.length, n);
}
async function finish(f, name, width) {
    assert.deepEqual(f.errors, []);
    assert.deepEqual(f.unexpected, []);
    receipts.push({ name, width, passed: true, calls: f.calls });
    await f.page.close();
}
const like = (p) => p.getByRole('button', { name: /^(Un)?[Ll]ike message$/ }).first();
const remove = (p) => p.getByRole('button', { name: 'Delete message', exact: true }).first();
const threadB = async (p) => {
    await p.getByRole('button', { name: 'Thread B', exact: true }).click();
    await p.getByText('Message 202-0', { exact: true }).waitFor();
};
for (const width of [390, 1280]) {
    test(`same-tick likes submit once (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).evaluate((el) => {
            el.click();
            el.click();
        });
        await count(f.actions, 1);
        await f.actions[0].fulfill({ json: { success: true, likes: [1] } });
        f.threads.get(101).messages[0].iarf_likes = [1];
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        assert.equal(f.actions.length, 1);
        await finish(f, 'same-tick likes', width);
    });
    test(`like failure preserves incoming messages (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await p.evaluate(() => window.incoming());
        f.threads.get(101).messages.push({
            id: 999,
            thread_id: 101,
            sender_id: 2,
            type: 'text',
            message: { rendered: 'Arrived while pending' },
            date: '2026-10-05T10:01:00Z',
            iarf_likes: [],
        });
        await threadB(p);
        await f.actions[0].fulfill({ status: 500, json: { message: 'Fixture failure' } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .some((m) => m.state.status === 'error'),
        );
        const cache = await p.evaluate(() => ({
            a: window.client.getQueryData(['messages', '101']),
            b: window.client.getQueryData(['messages', '202']),
            toasts: window.toasts,
        }));
        assert.ok(cache.a.pages[0].messages.some((m) => m.id === 999));
        assert.equal(cache.b.pages[0].id, 202);
        assert.deepEqual(cache.a.pages[0].messages.find((m) => m.id === 1010).iarf_likes, []);
        assert.equal(cache.toasts.length, 0);
        await finish(f, 'owned like rollback', width);
    });
    test(`like response applies authoritative likes to captured conversation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await threadB(p);
        f.threads.get(101).messages[0].iarf_likes = [1, 3];
        await f.actions[0].fulfill({ json: { success: true, likes: [1, 3] } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        const cache = await p.evaluate(() => ({
            a: window.client.getQueryData(['messages', '101']),
            b: window.client.getQueryData(['messages', '202']),
        }));
        assert.deepEqual(cache.a.pages[0].messages[0].iarf_likes, [1, 3]);
        assert.deepEqual(cache.b.pages[0].messages[0].iarf_likes, []);
        await finish(f, 'captured like response', width);
    });
    test(`old deletion confirmation is cancelled after navigation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await threadB(p);
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        // A marker crosses the browser task queue after confirmation continuation.
        await p.evaluate(() => new Promise((resolve) => setTimeout(resolve, 0)));
        assert.equal(f.actions.length, 0);
        await finish(f, 'obsolete delete confirmation', width);
    });
    test(`same-tick deletion opens one confirmation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).evaluate((el) => {
            el.click();
            el.click();
        });
        await p.waitForFunction(() => window.dialogs.length > 0);
        assert.equal(await p.evaluate(() => window.dialogs.length), 1);
        await p.evaluate(() => window.dialogs[0].resolve(false));
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        assert.equal(f.actions.length, 0);
        await finish(f, 'single deletion confirmation', width);
    });
    test(`completed deletion targets captured cache (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await count(f.actions, 1);
        assert.match(new URL(f.actions[0].request().url()).pathname, /\/messages\/1010$/);
        await threadB(p);
        f.threads.get(101).messages = f.threads.get(101).messages.filter((m) => m.id !== 1010);
        await f.actions[0].fulfill({ json: { success: true, id: 1010 } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        const cache = await p.evaluate(() => ({
            a: window.client.getQueryData(['messages', '101']),
            b: window.client.getQueryData(['messages', '202']),
        }));
        assert.ok(cache.a.pages[0].messages.every((m) => m.id !== 1010));
        assert.equal(cache.b.pages[0].messages.length, 2);
        await finish(f, 'captured deletion completion', width);
    });
    test(`pending like remains locked across unmount and remount (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
        await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
        await p.getByText('Message 101-0', { exact: true }).waitFor();
        await like(p).evaluate((el) => el.click());
        await p.evaluate(() => new Promise((resolve) => setTimeout(resolve, 0)));
        assert.equal(f.actions.length, 1);
        f.threads.get(101).messages[0].iarf_likes = [1];
        await f.actions[0].fulfill({ json: { success: true, likes: [1] } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        await finish(f, 'pending resource across remount', width);
    });

    test(`like captures destination before delayed cancellation (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.evaluate(() => (window.holdCancel = true));
        await like(p).click();
        await p.waitForFunction(() => window.cancelStarted);
        await threadB(p);
        await p.evaluate(() => {
            window.holdCancel = false;
            window.releaseCancel();
        });
        await count(f.actions, 1);
        assert.match(new URL(f.actions[0].request().url()).pathname, /\/messages\/1010\/like$/);
        await f.actions[0].fulfill({ status: 500, json: { message: 'Fixture failure' } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .some((m) => m.state.status === 'error'),
        );
        assert.equal(
            await p.evaluate(() =>
                window.client
                    .getQueryData(['messages', '202'])
                    .pages[0].messages.every((m) => m.iarf_likes.length === 0),
            ),
            true,
        );
        await finish(f, 'destination before cancellation await', width);
    });
    test(`like rollback preserves replacement likes and edited content (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await threadB(p);
        await p.evaluate(() =>
            window.client.setQueryData(['messages', '101'], (old) => ({
                ...old,
                pages: old.pages.map((page) => ({
                    ...page,
                    messages: page.messages.map((m) =>
                        m.id === 1010
                            ? {
                                  ...m,
                                  iarf_likes: [1, 9],
                                  message: { rendered: 'Edited while pending' },
                              }
                            : m,
                    ),
                })),
            })),
        );
        await f.actions[0].fulfill({ status: 500, json: { message: 'Fixture failure' } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .some((m) => m.state.status === 'error'),
        );
        const message = await p.evaluate(
            () => window.client.getQueryData(['messages', '101']).pages[0].messages[0],
        );
        assert.deepEqual(message.iarf_likes, [1, 9]);
        assert.equal(message.message.rendered, 'Edited while pending');
        await finish(f, 'preserve authoritative replacement', width);
    });
    test(`false like acknowledgement restores optimistic state and allows deliberate retry (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await f.actions[0].fulfill({ json: { success: false, likes: [] } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .some((m) => m.state.status === 'error'),
        );
        await p.waitForFunction(() => window.toasts.length === 1);
        assert.equal(await like(p).getAttribute('aria-label'), 'Like message');
        assert.equal(f.actions.length, 1);
        await like(p).click();
        await count(f.actions, 2);
        f.threads.get(101).messages[0].iarf_likes = [1];
        await f.actions[1].fulfill({ json: { success: true, likes: [1] } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        assert.equal(f.actions.length, 2);
        await finish(f, 'acknowledgement and explicit retry', width);
    });
    test(`deletion confirmation stays obsolete after leaving and returning (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await threadB(p);
        await p.getByRole('button', { name: 'Thread A', exact: true }).click();
        await p.getByText('Message 101-0', { exact: true }).waitFor();
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await p.evaluate(() => new Promise((resolve) => setTimeout(resolve, 0)));
        assert.equal(f.actions.length, 0);
        await finish(f, 'obsolete confirmation after return', width);
    });
    test(`unmounted deletion confirmation cannot dispatch or block a later deliberate deletion (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
        await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
        await p.getByText('Message 101-0', { exact: true }).waitFor();
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .every((m) => m.state.status !== 'pending'),
        );
        assert.equal(f.actions.length, 0);
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 2);
        await p.evaluate(() => window.dialogs[1].resolve(true));
        await count(f.actions, 1);
        f.threads.get(101).messages = f.threads.get(101).messages.filter((m) => m.id !== 1010);
        await f.actions[0].fulfill({ json: { success: true, id: 1010 } });
        await p.getByText('Message 101-0', { exact: true }).waitFor({ state: 'hidden' });
        await finish(f, 'unmount and subsequent delete', width);
    });

    test(`failed unlike restores actor without rolling back an edited message (${width})`, async () => {
        const f = await fixture(width, true),
            p = f.page;
        await like(p).click();
        await count(f.actions, 1);
        await threadB(p);
        await p.evaluate(() =>
            window.client.setQueryData(['messages', '101'], (old) => ({
                ...old,
                pages: old.pages.map((page) => ({
                    ...page,
                    messages: page.messages.map((m) =>
                        m.id === 1010 ? { ...m, message: { rendered: 'Edited while pending' } } : m,
                    ),
                })),
            })),
        );
        await f.actions[0].fulfill({ status: 500, json: { message: 'Fixture failure' } });
        await p.waitForFunction(() =>
            window.client
                .getMutationCache()
                .getAll()
                .some((m) => m.state.status === 'error'),
        );
        const message = await p.evaluate(
            () => window.client.getQueryData(['messages', '101']).pages[0].messages[0],
        );
        assert.deepEqual([...message.iarf_likes].sort(), [1, 3]);
        assert.equal(message.message.rendered, 'Edited while pending');
        await finish(f, 'unlike rollback preserves content', width);
    });
    test(`wrong deletion acknowledgement retains message and reports failure (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await remove(p).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await count(f.actions, 1);
        await f.actions[0].fulfill({ json: { success: true, id: 2020 } });
        await p.waitForFunction(() => window.toasts.length === 1);
        assert.equal(await p.getByText('Message 101-0', { exact: true }).count(), 1);
        assert.equal(f.actions.length, 1);
        await finish(f, 'reject wrong deletion identity', width);
    });
}
