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
const qaDir = process.env.IARF_CHAT_QA_DIR;
let qaCss = '';
const renamedStore = existsSync(path.join(sourceRoot, 'src/features/messaging/chatDraftStore.ts'));
const storeImport = renamedStore
    ? "import {createChatDraftStore as createStore} from './src/features/messaging/chatDraftStore';"
    : "import {createChatComposerStore as createStore} from './src/features/messaging/chatComposerStore';";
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
            for (const key of entry.imports || []) visit(key);
        };
        visit('index.html');
        visit('src/features/messaging/components/ChatArea.tsx');
        qaCss = (
            await Promise.all([...css].map((file) => readFile(path.join(qaDir, file), 'utf8')))
        ).join('\n');
    }
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-chat-header-'));
    await build({
        stdin: {
            contents: `
                import React from 'react'; import {createRoot} from 'react-dom/client';
                import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
                import ChatArea from './src/features/messaging/components/ChatArea';
                ${storeImport}
                import {SocketContext} from './src/shared/context/socketContextState';
                import {connectDialogHost} from './src/shared/feedback/dialog';
                import {connectToastHost} from './src/shared/feedback/toast';
                connectDialogHost();connectToastHost();window.dialogs=[];window.toasts=[];
                window.addEventListener('iarf-dialog-request',e=>window.dialogs.push(e.detail));
                window.addEventListener('iarf-toast-show',e=>window.toasts.push(e.detail));
                const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});
                window.client=client;window.deleted=[];window.draftChanges=[];window.joins=[];window.socketCalls=[];window.metrics={formats:0,commits:[]};
                const format=Date.prototype.toLocaleTimeString;Date.prototype.toLocaleTimeString=function(...args){window.metrics.formats++;return format.apply(this,args);};
                const handlers=new Map();const socket={connected:true,on:(name,fn)=>{if(!handlers.has(name))handlers.set(name,new Set());handlers.get(name).add(fn);},off:(name,fn)=>handlers.get(name)?.delete(fn),emit:(name,...args)=>{window.socketCalls.push({name,args:args.filter(arg=>typeof arg!=='function')});if(name==='join_thread')window.joins.push({id:args[0],ack:args[1]});}};
                window.trigger=(name,data)=>handlers.get(name)?.forEach(fn=>fn(data));
                const cancel=client.cancelQueries.bind(client);
                client.cancelQueries=async (...args)=>{if(window.holdCancel){window.cancelStarted=true;await new Promise(resolve=>window.releaseCancel=resolve);}return cancel(...args);};
                window.incoming=()=>client.setQueryData(['messages','101'],old=>({...old,pages:old.pages.map((page,i)=>i?page:{...page,messages:[...page.messages,{id:999,thread_id:101,sender_id:2,type:'text',message:{rendered:'Arrived while pending'},date:'2026-10-05T10:01:00Z',iarf_likes:[]}]})}));
                function Fixture(){const [store]=React.useState(createStore),[thread,setThread]=React.useState('101'),[newTo,setNewTo]=React.useState(null),[mounted,setMounted]=React.useState(true),[online,setOnline]=React.useState(new Map());window.presence=status=>setOnline(new Map([[2,status]]));return <QueryClientProvider client={client}><SocketContext value={{socket:window.fixtureSocket?socket:null,onlineUsers:online,realtimeStatus:'connected'}}>
                    <button onClick={()=>{setThread('101');setNewTo(null);}}>Thread A</button><button onClick={()=>{setThread('202');setNewTo(null);}}>Thread B</button>
                    <button onClick={()=>{setThread(null);setNewTo('2,3,4');}}>Draft recipients</button>
                    <button onClick={()=>setMounted(false)}>Unmount chat</button><button onClick={()=>setMounted(true)}>Mount chat</button>
                    <React.Profiler id="chat" onRender={(...args)=>window.metrics.commits.push(args[2])}><div className="chat-fixture" style={{height:'650px'}}>{mounted&&<ChatArea draftStore={store} threadId={thread} newToId={newTo} onDraftChange={ids=>{window.draftChanges.push(ids);setThread(null);setNewTo(ids);}} onThreadDeleted={()=>{window.deleted.push(thread);if(!window.keepView)setThread(null);}}/>}</div></React.Profiler>
                </SocketContext></QueryClientProvider>;}createRoot(document.getElementById('root')).render(<Fixture/>);`,
            resolveDir: sourceRoot,
            sourcefile: 'chat-actions-fixture.tsx',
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
        } else if (request.url.startsWith('/asset/')) {
            response.setHeader('Content-Type', 'image/png');
            response.end(
                Buffer.from(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF1sAAAAASUVORK5CYII=',
                    'base64',
                ),
            );
        } else if (request.url === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
        } else if (request.url === '/') {
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">${qaDir ? '<link rel="stylesheet" href="/fixture.css">' : ''}</head><body style="--wp--preset--color--primary:#246fbd;--wp--preset--color--primary-dark:#1a5494;--wp--preset--color--background-alt:#f8f9fa;--wp--preset--color--border:#dee2e6;--wp--preset--color--foreground:#343a40;--wp--preset--color--text-muted:#6c757d"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',user_id:1,app_root:'/network'};</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (process.env.IARF_CHAT_HISTORY_REPORT)
        await writeFile(
            process.env.IARF_CHAT_HISTORY_REPORT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function fixture(
    width,
    {
        group = true,
        socket = false,
        history = 2,
        attachment = false,
        legacy = false,
        midnight = false,
    } = {},
) {
    const page = await browser.newPage({
        viewport: { width, height: 800 },
        ...(midnight ? { timezoneId: 'UTC' } : {}),
    });
    page.setDefaultTimeout(5000);
    if (midnight) await page.clock.install({ time: new Date('2026-10-05T23:00:00Z') });
    await page.addInitScript((enabled) => (window.fixtureSocket = enabled), socket);
    let holdReads = false;
    const reads = [],
        abortedReads = [];
    const actions = [],
        calls = [],
        errors = [],
        unexpected = [],
        hidden = new Set();
    const users = [1, 2, 3, 4].map((id) => ({
        id,
        user_id: id,
        name: `User ${id}`,
        slug: `user-${id}`,
    }));
    const threads = new Map(
        [101, 202].map((id) => [
            id,
            {
                id,
                subject: `Conversation ${id}`,
                type: group ? 'group' : 'thread',
                recipients: users.slice(0, group ? 3 : 2),
                messages: Array.from({ length: history }, (_, i) => ({
                    id: id * 1000 + i,
                    thread_id: id,
                    sender_id: (i % 2) + 1,
                    type: 'text',
                    message: {
                        rendered:
                            `Message ${id}-${i}` +
                            (legacy && i === 1
                                ? '<img src="/asset/legacy.png" alt="Legacy image">'
                                : ''),
                    },
                    attachments:
                        attachment && i === 0
                            ? [
                                  {
                                      attachment_id: 7,
                                      uuid: 'fixture-image',
                                      status: 'ready',
                                      media_type: 'image',
                                      mime_type: 'image/png',
                                      name: 'First image',
                                      url: origin + '/asset/first.png?expires=1',
                                  },
                              ]
                            : [],
                    date: '2026-10-05T10:00:00Z',
                    iarf_likes: [],
                })),
            },
        ]),
    );
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('requestfailed', (request) => {
        if (request.url().includes('/messages/thread/')) abortedReads.push(request.url());
    });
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
        const match = url.pathname.match(
            /^\/wp-json\/iarf\/v1\/messages\/thread\/(101|202)(\/(subject|leave))?$/,
        );
        if (match && method === 'GET') {
            if (holdReads && Number(match[1]) === 101) {
                reads.push(route);
                return;
            }
            hidden.delete(Number(match[1]));
            await route.fulfill({ json: threads.get(Number(match[1])) });
            return;
        }
        if (
            (match ||
                /^\/wp-json\/iarf\/v1\/messages(?:\/[^/]+(?:\/like)?)?$/.test(url.pathname)) &&
            ['POST', 'DELETE'].includes(method)
        ) {
            actions.push(route);
            return;
        }
        if (url.pathname === '/wp-json/buddypress/v1/members') {
            const ids = (url.searchParams.get('include') || '').split(',').map(Number);
            await route.fulfill({
                json: ids.some(Boolean) ? users.filter((u) => ids.includes(u.id)) : users.slice(1),
                headers: { 'x-wp-totalpages': '1' },
            });
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/directory/schema') {
            await route.fulfill({
                json: {
                    schema_version: 1,
                    revision: 'fixture',
                    filters: [],
                    details: [],
                    member_types: [],
                    defaults: { sort: 'active', view: 'grid' },
                },
            });
            return;
        }
        if (url.pathname === '/wp-json/iarf/v1/directory/members') {
            await route.fulfill({
                json: { items: users.slice(1), total: 1, page: 1, per_page: 20, total_pages: 1 },
            });
            return;
        }
        if (url.pathname.includes('/messages/thread-with/')) {
            await route.fulfill({ json: {} });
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
    await page.getByText('Message 101-0', { exact: true }).waitFor();
    return {
        page,
        actions,
        calls,
        errors,
        unexpected,
        threads,
        hidden,
        reads,
        abortedReads,
        holdReads: () => (holdReads = true),
    };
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

/** Waits until the open has sent its read, so a count taken after it starts from that read. */
async function waitForRead(f) {
    const deadline = Date.now() + 3000;
    while (!f.calls.some((call) => call.path.endsWith('/read')) && Date.now() < deadline)
        await new Promise((resolve) => setTimeout(resolve, 15));
}

const select = async (p, id) => {
    await p
        .getByRole('button', { name: id === 101 ? 'Thread A' : 'Thread B', exact: true })
        .click();
    await p.getByText('Message ' + id + '-0', { exact: true }).waitFor();
};
const row = (p, text) =>
    p
        .getByText(text, { exact: true })
        .locator('xpath=ancestor::div[contains(@class,"group/message")]');
const image = (p) => p.getByRole('button', { name: 'Open image First image', exact: true });
const viewer = (p) => p.getByRole('dialog', { name: 'Image viewer', exact: true });
const refresh = async (f, thread = 101, patch = {}) => {
    const original = f.threads.get(thread).messages[0].attachments[0];
    f.threads.get(thread).messages[0].attachments = [
        { ...original, url: origin + '/asset/fresh.png?expires=9999999999', ...patch },
    ];
    await f.reads[0].fulfill({ json: f.threads.get(thread) });
    await f.page.waitForFunction(() =>
        window.client
            .getQueryCache()
            .findAll({ queryKey: ['messages', '101'], exact: true })
            .every((q) => q.state.fetchStatus === 'idle'),
    );
};
for (const width of [390, 1280]) {
    test(
        'structured attachments replace legacy markup and retain their edit identity (' +
            width +
            ')',
        async () => {
            const f = await fixture(width, { attachment: true }),
                p = f.page;
            f.threads.get(101).messages[0].message.rendered +=
                '<img src="/wp-json/iarf/v1/assets/fixture-image/original" alt="Duplicate attachment">';
            await p.evaluate(() =>
                window.client.invalidateQueries({ queryKey: ['messages', '101'], exact: true }),
            );
            assert.equal(
                await p.getByRole('img', { name: 'Duplicate attachment', exact: true }).count(),
                0,
            );
            assert.equal(
                await p
                    .getByRole('button', { name: 'Open image First image', exact: true })
                    .count(),
                1,
            );
            await row(p, 'Message 101-0')
                .getByRole('button', { name: 'Edit message', exact: true })
                .click();
            assert.equal(
                await p.getByPlaceholder('Type a message...').inputValue(),
                'Message 101-0',
            );
            await p.getByRole('button', { name: 'Send message', exact: true }).click();
            await count(f.actions, 1);
            const payload = f.actions[0].request().postDataJSON();
            assert.equal(payload.attachment_id, 7);
            assert.ok(!payload.message.includes('/assets/fixture-image/'));
            await f.actions[0].fulfill({ json: { success: true } });
            await finish(f, 'structured attachment edit identity', width);
        },
    );
    test('calendar labels remain current across a day change (' + width + ')', async () => {
        const f = await fixture(width, { midnight: true }),
            p = f.page;
        await p.clock.pauseAt(new Date('2026-10-05T23:59:59Z'));
        await p.getByText('Today', { exact: true }).waitFor();
        await p.clock.runFor(1500);
        await p.getByText('Yesterday', { exact: true }).waitFor();
        assert.equal(await p.getByText('Today', { exact: true }).count(), 0);
        await finish(f, 'calendar-day input', width);
    });
    test(
        'pending message actions wait for a confirmed server identity (' + width + ')',
        async () => {
            const f = await fixture(width),
                p = f.page;
            await p.getByPlaceholder('Type a message...').fill('Pending hello');
            await p.getByRole('button', { name: 'Send message', exact: true }).click();
            await count(f.actions, 1);
            const pending = row(p, 'Pending hello');
            for (const label of [
                'Like message',
                'Reply to message',
                'Edit message',
                'Delete message',
            ])
                assert.equal(
                    await pending.getByRole('button', { name: label, exact: true }).isDisabled(),
                    true,
                    label,
                );
            assert.equal(await pending.getByTitle('Sending').count(), 1);
            const payload = f.actions[0].request().postDataJSON();
            f.threads.get(101).messages.push({
                id: 501,
                thread_id: 101,
                sender_id: 1,
                type: 'text',
                message: { rendered: payload.message },
                date: '2026-10-05T10:01:00Z',
                iarf_likes: [],
            });
            await f.actions[0].fulfill({ json: { success: true, id: 501, thread_id: 101 } });
            await p.waitForFunction(() =>
                window.client
                    .getMutationCache()
                    .getAll()
                    .every((m) => m.state.status !== 'pending'),
            );
            await pending.getByRole('button', { name: 'Reply to message', exact: true }).click();
            await p.getByText('Replying to User 1', { exact: true }).waitFor();
            assert.equal(f.actions.length, 1);
            await finish(f, 'optimistic identity boundary', width);
        },
    );
    for (const transition of ['other thread', 'leave and return', 'unmount and remount']) {
        test(
            'late attachment refresh cannot reopen after ' + transition + ' (' + width + ')',
            async () => {
                const f = await fixture(width, { attachment: true }),
                    p = f.page;
                f.holdReads();
                await image(p).click();
                await count(f.reads, 1);
                if (transition === 'unmount and remount') {
                    await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
                    await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
                } else {
                    await select(p, 202);
                    if (transition === 'leave and return') await select(p, 101);
                }
                await refresh(f);
                assert.equal(await viewer(p).count(), 0);
                assert.equal(await p.evaluate(() => window.toasts.length), 0);
                await finish(f, 'obsolete attachment ' + transition, width);
            },
        );
    }
    test('an open attachment closes when the conversation changes (' + width + ')', async () => {
        const f = await fixture(width, { attachment: true }),
            p = f.page;
        f.threads.get(101).messages[0].attachments[0].url = origin + '/asset/current.png';
        await p.evaluate(() =>
            window.client.invalidateQueries({ queryKey: ['messages', '101'], exact: true }),
        );
        await image(p).click();
        await viewer(p).waitFor();
        await select(p, 202);
        assert.equal(await viewer(p).count(), 0);
        await finish(f, 'viewer scope reset', width);
    });
    test(
        'a newer legacy image open wins over a pending attachment refresh (' + width + ')',
        async () => {
            const f = await fixture(width, { attachment: true, legacy: true }),
                p = f.page;
            f.holdReads();
            await image(p).click();
            await count(f.reads, 1);
            await p.getByRole('img', { name: 'Legacy image', exact: true }).click();
            await viewer(p).waitFor();
            await refresh(f);
            assert.ok(
                (
                    await viewer(p)
                        .getByRole('img', { name: 'Legacy image', exact: true })
                        .getAttribute('src')
                ).includes('/legacy.png'),
            );
            await finish(f, 'latest attachment intent', width);
        },
    );
    for (const failure of ['forbidden', 'missing']) {
        test(
            'attachment refresh ' + failure + ' never opens the stale URL (' + width + ')',
            async () => {
                const f = await fixture(width, { attachment: true }),
                    p = f.page;
                f.holdReads();
                await image(p).click();
                await count(f.reads, 1);
                if (failure === 'forbidden')
                    await f.reads[0].fulfill({ status: 403, json: { message: 'Not allowed' } });
                else {
                    if (failure === 'missing') f.threads.get(101).messages[0].attachments = [];
                    await f.reads[0].fulfill({ json: f.threads.get(101) });
                }
                await p.waitForFunction(() => window.toasts.length === 1);
                assert.equal(await viewer(p).count(), 0);
                assert.equal(f.reads.length, 1);
                await finish(f, 'attachment refresh ' + failure, width);
            },
        );
    }
    for (const response of ['ready signed projection', 'temporary network failure']) {
        test('cached attachment viewing preserves ' + response + ' (' + width + ')', async () => {
            const f = await fixture(width, { attachment: true }),
                p = f.page;
            f.holdReads();
            await image(p).click();
            await count(f.reads, 1);
            if (response === 'temporary network failure') await f.reads[0].abort('failed');
            else await f.reads[0].fulfill({ json: f.threads.get(101) });
            await viewer(p).waitFor();
            assert.ok(
                (
                    await viewer(p)
                        .getByRole('img', { name: 'First image', exact: true })
                        .getAttribute('src')
                ).includes('/first.png?expires=1'),
            );
            assert.equal(await p.evaluate(() => window.toasts.length), 0);
            assert.equal(f.reads.length, 1);
            await finish(f, 'attachment ' + response, width);
        });
    }
    test('successful attachment refresh opens its new projection (' + width + ')', async () => {
        const f = await fixture(width, { attachment: true }),
            p = f.page;
        f.holdReads();
        await image(p).click();
        await count(f.reads, 1);
        await refresh(f);
        await viewer(p).waitFor();
        assert.ok(
            (
                await viewer(p)
                    .getByRole('img', { name: 'First image', exact: true })
                    .getAttribute('src')
            ).includes('/fresh.png'),
        );
        assert.equal(f.reads.length, 1);
        await finish(f, 'refreshed attachment projection', width);
    });
    test(
        'history still receives messages, read receipts and deletion (' + width + ')',
        async () => {
            const f = await fixture(width, { socket: true, group: false }),
                p = f.page;
            await p.evaluate(() =>
                window.trigger('message_read', { userId: 2, time: '2030-10-05T10:01:00Z' }),
            );
            await row(p, 'Message 101-0').getByTitle('Read', { exact: true }).waitFor();
            await p.evaluate(() =>
                window.trigger('new_message', {
                    id: 999,
                    thread_id: 101,
                    sender_id: 2,
                    type: 'text',
                    message: { rendered: 'Realtime arrival' },
                    date: '2026-10-05T10:01:00Z',
                    iarf_likes: [],
                }),
            );
            await p.getByText('Realtime arrival', { exact: true }).waitFor();
            await p.evaluate(() =>
                window.trigger('message_deleted', { threadId: 101, messageId: 999 }),
            );
            await p.getByText('Realtime arrival', { exact: true }).waitFor({ state: 'detached' });
            await finish(f, 'history realtime composition', width);
        },
    );
    test('presence avoids reformatting 100 messages (' + width + ')', async () => {
        const trials = [];
        for (let trial = 0; trial < 5; trial++) {
            const f = await fixture(width, { socket: true, history: 100 }),
                p = f.page;
            // Opening sends its read a second after the history loads; the baseline comes after it.
            await waitForRead(f);
            const requests = f.calls.length;
            await p.evaluate(() => (window.metrics = { formats: 0, commits: [] }));
            for (const status of ['online', 'away', 'online', 'away', 'online']) {
                await p.evaluate((status) => window.presence(status), status);
                await p
                    .getByTitle(status === 'online' ? 'Online' : 'Away', { exact: true })
                    .first()
                    .waitFor({ state: 'attached' });
            }
            const presence = await p.evaluate(() => window.metrics);
            if (!process.env.IARF_CHAT_HISTORY_CHARACTERIZE) assert.equal(presence.formats, 0);
            assert.equal(f.calls.length, requests);
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
            trials.push({ presence });
            await p.close();
        }
        receipts.push({ name: '100-message presence', width, passed: true, trials });
    });
}
