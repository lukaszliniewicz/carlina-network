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
                function Fixture(){const [store]=React.useState(createStore),[thread,setThread]=React.useState('101'),[newTo,setNewTo]=React.useState(null),[mounted,setMounted]=React.useState(true);return <QueryClientProvider client={client}><SocketContext value={{socket:window.fixtureSocket?socket:null,onlineUsers:new Map(),realtimeStatus:'connected'}}>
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
    if (process.env.IARF_CHAT_HEADER_REPORT)
        await writeFile(
            process.env.IARF_CHAT_HEADER_REPORT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function fixture(width, { group = true, socket = false, history = 2 } = {}) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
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
                    message: { rendered: `Message ${id}-${i}` },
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
            if (holdReads) {
                reads.push(route);
                return;
            }
            hidden.delete(Number(match[1]));
            await route.fulfill({ json: threads.get(Number(match[1])) });
            return;
        }
        if (
            (match || url.pathname === '/wp-json/iarf/v1/messages') &&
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
const edit = (p) => p.getByRole('button', { name: 'Name this conversation', exact: true });
const name = (p) => p.getByPlaceholder('Group name (optional)');
const save = (p) => p.getByRole('button', { name: 'Save conversation name', exact: true });
const select = async (p, id) => {
    await p
        .getByRole('button', { name: id === 101 ? 'Thread A' : 'Thread B', exact: true })
        .click();
    await p.getByText(`Message ${id}-0`, { exact: true }).waitFor();
};
const settled = (p) =>
    p.waitForFunction(() =>
        window.client
            .getMutationCache()
            .getAll()
            .every((m) => m.state.status !== 'pending'),
    );
for (const width of [390, 1280]) {
    test(`name drafts are scoped and survive navigation and chat-view remount (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await edit(p).click();
        await name(p).fill('Unsubmitted A');
        await select(p, 202);
        assert.equal(await name(p).count(), 0);
        await edit(p).click();
        await name(p).fill('Unsubmitted B');
        await select(p, 101);
        assert.equal(await name(p).inputValue(), 'Unsubmitted A');
        await p.getByRole('button', { name: 'Unmount chat', exact: true }).click();
        await p.getByRole('button', { name: 'Mount chat', exact: true }).click();
        assert.equal(await name(p).inputValue(), 'Unsubmitted A');
        await select(p, 202);
        assert.equal(await name(p).inputValue(), 'Unsubmitted B');
        assert.equal(f.actions.length, 0);
        await finish(f, 'scoped name drafts', width);
    });
    test(`same-tick name submissions send one command (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await edit(p).click();
        await name(p).fill('New A');
        await save(p).evaluate((el) => {
            el.click();
            el.click();
        });
        await count(f.actions, 1);
        assert.deepEqual(f.actions[0].request().postDataJSON(), { subject: 'New A' });
        f.threads.get(101).subject = 'New A';
        await f.actions[0].fulfill({ json: { success: true, subject: 'New A' } });
        await settled(p);
        assert.equal(f.actions.length, 1);
        await finish(f, 'single rename command', width);
    });
    test(`late rename keeps another conversation's dirty name and cache (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await edit(p).click();
        await name(p).fill('Saved A');
        await save(p).click();
        await count(f.actions, 1);
        await select(p, 202);
        await edit(p).click();
        await name(p).fill('Still editing B');
        f.threads.get(101).subject = 'Saved A';
        await f.actions[0].fulfill({ json: { success: true, subject: 'Saved A' } });
        await settled(p);
        assert.equal(await name(p).inputValue(), 'Still editing B');
        const subjects = await p.evaluate(() =>
            ['101', '202'].map(
                (id) => window.client.getQueryData(['messages', id]).pages[0].subject,
            ),
        );
        assert.deepEqual(subjects, ['Saved A', 'Conversation 202']);
        await finish(f, 'captured rename completion', width);
    });
    test(`rename failure preserves draft after leaving and returning (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await edit(p).click();
        await name(p).fill('Rejected A');
        await save(p).click();
        await count(f.actions, 1);
        await select(p, 202);
        await f.actions[0].fulfill({ status: 500, json: { message: 'Fixture failure' } });
        await settled(p);
        assert.equal(await p.evaluate(() => window.toasts.length), 0);
        await select(p, 101);
        assert.equal(await name(p).inputValue(), 'Rejected A');
        await finish(f, 'rejected name preservation', width);
    });
    for (const kind of ['hide', 'leave']) {
        const options = { group: kind === 'leave' };
        const button = (p) =>
            p.getByRole('button', {
                name: kind === 'hide' ? 'Hide Conversation' : 'Leave Group',
                exact: true,
            });
        test(`obsolete ${kind} confirmation cannot target the new conversation (${width})`, async () => {
            const f = await fixture(width, options),
                p = f.page;
            await button(p).click();
            await p.waitForFunction(() => window.dialogs.length === 1);
            await select(p, 202);
            await p.evaluate(() => window.dialogs[0].resolve(true));
            await p.evaluate(() => new Promise((resolve) => setTimeout(resolve, 0)));
            assert.equal(f.actions.length, 0);
            assert.deepEqual(await p.evaluate(() => window.deleted), []);
            await finish(f, `obsolete ${kind} confirmation`, width);
        });
        test(`same-tick ${kind} opens one confirmation (${width})`, async () => {
            const f = await fixture(width, options),
                p = f.page;
            await button(p).evaluate((el) => {
                el.click();
                el.click();
            });
            await p.waitForFunction(() => window.dialogs.length > 0);
            assert.equal(await p.evaluate(() => window.dialogs.length), 1);
            await p.evaluate(() => window.dialogs[0].resolve(false));
            await settled(p);
            assert.equal(f.actions.length, 0);
            await finish(f, `single ${kind} confirmation`, width);
        });
        test(`late ${kind} completion cannot close a newer conversation (${width})`, async () => {
            const f = await fixture(width, options),
                p = f.page;
            await button(p).click();
            await p.waitForFunction(() => window.dialogs.length === 1);
            await p.evaluate(() => window.dialogs[0].resolve(true));
            await count(f.actions, 1);
            assert.match(
                new URL(f.actions[0].request().url()).pathname,
                kind === 'hide' ? /\/thread\/101$/ : /\/thread\/101\/leave$/,
            );
            await select(p, 202);
            await f.actions[0].fulfill({ json: { success: true } });
            await settled(p);
            assert.deepEqual(await p.evaluate(() => window.deleted), []);
            assert.equal(await p.getByText('Message 202-0', { exact: true }).count(), 1);
            await finish(f, `captured ${kind} completion`, width);
        });
    }
    test(`hide blocks focus, refetch and late join reads until an explicit new view (${width})`, async () => {
        const f = await fixture(width, { group: false, socket: true }),
            p = f.page;
        await p.evaluate(() => (window.keepView = true));
        await p.getByRole('button', { name: 'Hide Conversation', exact: true }).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await count(f.actions, 1);
        const gets = f.calls.filter(
            (c) => c.method === 'GET' && c.path.endsWith('/thread/101'),
        ).length;
        await p.evaluate(async () => {
            window.joins[0].ack({ ok: true });
            window.trigger('thread_authorization_error', { threadId: 101 });
            if (window.toasts.length)
                throw new Error('Removal produced obsolete authorization feedback');
            window.dispatchEvent(new Event('focus'));
            await window.client.refetchQueries({ queryKey: ['messages', '101'] });
            await window.client
                .getQueryCache()
                .find({ queryKey: ['messages', '101'], exact: true })
                .fetch();
            if (window.client.getQueryState(['messages', '101']).fetchStatus !== 'idle')
                throw new Error('Blocked read stayed fetching');
        });
        f.hidden.add(101);
        await f.actions[0].fulfill({ json: { success: true } });
        await settled(p);
        await p.evaluate(async () => {
            window.dispatchEvent(new Event('focus'));
            await window.client.refetchQueries({ queryKey: ['messages', '101'] });
        });
        await p.waitForTimeout(1100);
        assert.equal(
            f.calls.filter((c) => c.method === 'GET' && c.path.endsWith('/thread/101')).length,
            gets,
        );
        assert.ok(f.hidden.has(101));
        const reopened = p.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === '/wp-json/iarf/v1/messages/thread/101',
        );
        await select(p, 202);
        await select(p, 101);
        assert.equal((await reopened).status(), 200);
        assert.ok(!f.hidden.has(101));
        await finish(f, 'hidden view read guard', width);
    });
    test(`old join acknowledgement cannot mark or read a later view (${width})`, async () => {
        const f = await fixture(width, { socket: true }),
            p = f.page;
        await select(p, 202);
        const calls = f.calls.length;
        await p.evaluate(() => window.joins[0].ack({ ok: true }));
        await p.waitForTimeout(1100);
        // Opening 202 sends its own read. Nothing may be sent for 101 after its stale acknowledgement.
        assert.equal(
            f.calls.slice(calls).filter((call) => call.path.includes('/thread/101')).length,
            0,
        );
        assert.ok(
            (await p.evaluate(() => window.socketCalls)).every(
                (call) => call.name !== 'mark_read' || String(call.args[0].threadId) !== '101',
            ),
        );
        await finish(f, 'obsolete join acknowledgement', width);
    });
    test(`name typing does not reformat 100 messages (${width})`, async () => {
        const trials = [];
        for (let trial = 0; trial < 5; trial++) {
            const f = await fixture(width, { history: 100 }),
                p = f.page;
            await edit(p).click();
            await waitForRead(f);
            const requests = f.calls.length;
            await p.evaluate(() => (window.metrics = { formats: 0, commits: [] }));
            await name(p).pressSequentially('twenty characters!!!');
            const metrics = await p.evaluate(() => window.metrics);
            if (!process.env.IARF_CHAT_HEADER_CHARACTERIZE) assert.equal(metrics.formats, 0);
            assert.equal(f.calls.length, requests);
            trials.push(metrics);
            assert.deepEqual(f.errors, []);
            assert.deepEqual(f.unexpected, []);
            await p.close();
        }
        receipts.push({
            name: '100-message name typing',
            width,
            passed: true,
            trials,
            limitations:
                'Production React profiling with inert API fixtures; local render work only, no field latency claim.',
        });
    });

    test(`cancelled removal releases the composer and permits reading again (${width})`, async () => {
        const f = await fixture(width, { group: false }),
            p = f.page;
        await p.getByPlaceholder('Type a message...').fill('Wait for confirmation');
        await p.getByRole('button', { name: 'Hide Conversation', exact: true }).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        assert.equal(
            await p.getByRole('button', { name: 'Send message', exact: true }).isDisabled(),
            true,
        );
        await p.evaluate(() => window.dialogs[0].resolve(false));
        await settled(p);
        await p.waitForFunction(
            () => !document.querySelector('button[aria-label="Send message"]').disabled,
        );
        const calls = f.calls.length;
        await p.evaluate(() => window.client.refetchQueries({ queryKey: ['messages', '101'] }));
        assert.equal(f.calls.length, calls + 1);
        assert.equal(f.actions.length, 0);
        await finish(f, 'cancel removal releases owners', width);
    });
    test(`pending send blocks removal before confirmation (${width})`, async () => {
        const f = await fixture(width, { group: false }),
            p = f.page;
        await p.getByPlaceholder('Type a message...').fill('Sending before hide');
        await p.getByRole('button', { name: 'Send message', exact: true }).click();
        await count(f.actions, 1);
        const hide = p.getByRole('button', { name: 'Hide Conversation', exact: true });
        assert.equal(await hide.isDisabled(), true);
        await hide.evaluate((el) => el.click());
        assert.equal(await p.evaluate(() => window.dialogs.length), 0);
        await f.actions[0].fulfill({ json: { success: true, id: 101005, thread_id: 101 } });
        await p.waitForFunction(
            () => !document.querySelector('button[aria-label="Hide Conversation"]').disabled,
        );
        assert.equal(f.actions.length, 1);
        await finish(f, 'send removal mutual exclusion', width);
    });
    test(`removal stays obsolete after leaving and returning to the same conversation (${width})`, async () => {
        const f = await fixture(width, { group: false }),
            p = f.page;
        await p.getByRole('button', { name: 'Hide Conversation', exact: true }).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await select(p, 202);
        await select(p, 101);
        await p.evaluate(() => window.dialogs[0].resolve(true));
        await settled(p);
        assert.equal(f.actions.length, 0);
        assert.deepEqual(await p.evaluate(() => window.deleted), []);
        await finish(f, 'obsolete removal after return', width);
    });
    test(`member selector and participants close when conversation changes (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByTitle('View Participants', { exact: true }).click();
        await p.getByText('Conversation Members', { exact: true }).waitFor();
        await select(p, 202);
        assert.equal(await p.getByText('Conversation Members', { exact: true }).count(), 0);
        await p.getByRole('button', { name: 'Add Person', exact: true }).click();
        await p.getByRole('button', { name: 'Close member selector', exact: true }).waitFor();
        await select(p, 101);
        assert.equal(
            await p.getByRole('button', { name: 'Close member selector', exact: true }).count(),
            0,
        );
        await finish(f, 'scoped header modals', width);
    });
    test(`hide cancels an already started read transport (${width})`, async () => {
        const f = await fixture(width, { group: false }),
            p = f.page;
        f.holdReads();
        await p.evaluate(() => window.dispatchEvent(new Event('focus')));
        await count(f.reads, 1);
        await p.getByRole('button', { name: 'Hide Conversation', exact: true }).click();
        await p.waitForFunction(() => window.dialogs.length === 1);
        await count(f.abortedReads, 1);
        await p.evaluate(() => window.dialogs[0].resolve(false));
        await settled(p);
        assert.equal(f.actions.length, 0);
        await finish(f, 'read transport cancellation', width);
    });

    test(`false rename acknowledgement preserves its draft without automatic replay (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await edit(p).click();
        await name(p).fill('Unconfirmed A');
        await save(p).click();
        await count(f.actions, 1);
        await f.actions[0].fulfill({ json: { success: false, subject: 'Unconfirmed A' } });
        await settled(p);
        await p.waitForFunction(() => window.toasts.length === 1);
        assert.equal(await name(p).inputValue(), 'Unconfirmed A');
        assert.equal(f.actions.length, 1);
        await finish(f, 'rename acknowledgement boundary', width);
    });
    test(`adding a person creates a recipient draft and supports scoped removal (${width})`, async () => {
        const f = await fixture(width),
            p = f.page;
        await p.getByRole('button', { name: 'Add Person', exact: true }).click();
        await p.getByRole('dialog').getByText('User 2', { exact: true }).click();
        await p.getByText('User 4', { exact: true }).click();
        await p.getByRole('button', { name: 'Continue', exact: true }).click();
        await p.getByRole('button', { name: '+1 more', exact: true }).waitFor();
        assert.deepEqual(await p.evaluate(() => window.draftChanges), ['2,3,4']);
        await p.getByRole('button', { name: '+1 more', exact: true }).click();
        await p.getByRole('button', { name: 'Remove User 4', exact: true }).click();
        assert.deepEqual(await p.evaluate(() => window.draftChanges), ['2,3,4', '2,3']);
        assert.equal(await p.getByText('Conversation Members', { exact: true }).count(), 0);
        assert.equal(f.actions.length, 0);
        await finish(f, 'recipient draft composition', width);
    });
}

if (qaDir)
    for (const width of [390, 1280]) {
        test(`styled group name and recipient states (${width})`, async () => {
            const f = await fixture(width),
                p = f.page;
            await edit(p).click();
            await name(p).fill('An edited conversation name');
            const settleAnimations = async () =>
                p.evaluate(async () => {
                    await Promise.all(
                        document
                            .getAnimations()
                            .filter((animation) =>
                                Number.isFinite(animation.effect.getComputedTiming().iterations),
                            )
                            .map((animation) => animation.finished.catch(() => {})),
                    );
                });
            await settleAnimations();
            for (const label of [
                'Save conversation name',
                'Cancel conversation name edit',
                'Leave Group',
                'Add Person',
            ]) {
                assert.equal(
                    await p.getByRole('button', { name: label, exact: true }).evaluate((button) => {
                        const box = button.getBoundingClientRect();
                        const hit = document.elementFromPoint(
                            box.x + box.width / 2,
                            box.y + box.height / 2,
                        );
                        return box.x >= 0 && box.right <= innerWidth && button.contains(hit);
                    }),
                    true,
                    `${label} must remain visible and unobstructed`,
                );
            }
            assert.equal(
                await p.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            await p.locator('.chat-fixture').screenshot({
                path: process.env.IARF_CHAT_SCREENSHOT_PREFIX + '-name-' + width + '.png',
            });
            await p
                .getByRole('button', { name: 'Cancel conversation name edit', exact: true })
                .click();
            assert.equal(await name(p).count(), 0);
            await p.getByRole('button', { name: 'Draft recipients', exact: true }).click();
            await p.getByRole('button', { name: '+1 more', exact: true }).waitFor();
            await p.getByRole('button', { name: '+1 more', exact: true }).click();
            await settleAnimations();
            assert.equal(
                await p.evaluate(() => document.documentElement.scrollWidth > innerWidth),
                false,
            );
            await p.screenshot({
                path: process.env.IARF_CHAT_SCREENSHOT_PREFIX + '-recipients-' + width + '.png',
                fullPage: true,
            });
            await finish(f, 'styled header states', width);
        });
    }
