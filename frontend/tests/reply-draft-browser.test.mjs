import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// A reply is kept on this device until the server has it, and the reply form and the Focus view
// share it. A send that failed goes again under the same Idempotency-Key.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const rootItem = {
    id: 5,
    user_id: 2,
    user_name: 'Ann',
    content: '<p>Root post</p>',
    date: '2026-12-01T10:00:00Z',
    component: 'activity',
    iarf_topic_title: 'Topic',
    comments: [],
};
const commentItem = {
    id: 7,
    user_id: 3,
    user_name: 'Ben',
    content: '<p>Earlier comment</p>',
    date: '2026-12-01T11:00:00Z',
    component: 'activity',
    comments: [],
};
rootItem.comments = [commentItem];

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-reply-draft-'));
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider,useMutation}from'@tanstack/react-query';import{MemoryRouter}from'react-router';import{toast}from'@/shared/feedback';import ActivityReplyForm from'@/features/activity/components/ActivityReplyForm';import FocusReplyModal from'@/shared/components/FocusReplyModal';import api from'@/api';import{postActivityReply}from'@/features/activity/utils/activityCreateRequest';
window.posts=[];window.pending=[];window.uploads=[];window.warnings=[];
window.apiPost=(url,body,config)=>{window.posts.push({url,body:structuredClone(body),headers:config?.headers?structuredClone(config.headers):null});return new Promise((resolve,reject)=>window.pending.push({resolve,reject}))};
window.settle=ok=>{const p=window.pending.shift();if(!p)throw Error('No pending send');ok?p.resolve({data:{id:91,success:true}}):p.reject(Object.assign(new Error('The request timed out'),{code:'ECONNABORTED'}))};
function Harness(){const[replying,setReplying]=useState(true);const[focusOpen,setFocusOpen]=useState(false);const focusMutation=useMutation({mutationFn:request=>postActivityReply(api,request),onSuccess:()=>{setFocusOpen(false);setReplying(false)},onError:error=>toast.error(error.message)});return <><button type="button" onClick={()=>setReplying(true)}>Open reply</button>{replying&&<><button type="button" onClick={()=>setFocusOpen(true)}>Focus View</button>{!focusOpen&&<ActivityReplyForm rootItem={window.rootItem} replyToItem={window.commentItem} onCancel={()=>setReplying(false)} onSuccess={()=>setReplying(false)} editorMinHeight="min-h-[80px]"/>}</>}{focusOpen&&<FocusReplyModal isOpen onClose={()=>setFocusOpen(false)} rootItem={window.rootItem} replyingToItem={window.commentItem} onReplySubmit={request=>focusMutation.mutateAsync(request)} isSending={false}/>}</>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><MemoryRouter><Harness/></MemoryRouter></QueryClientProvider>);`,
            sourcefile: 'reply-draft-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'reply-draft-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api(\/.*)?$/ }, ({ path: name }) => ({
                        path: name,
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === '@/api'
                                ? `const unused=async()=>{throw Error('Unexpected fixture API')};export const getSharedGroupTopicThread=async()=>null;export default{get:unused,put:unused,patch:unused,delete:unused,post:(...args)=>window.apiPost(...args)};export const deleteActivity=unused;export const getTags=async()=>[];export const deleteMedia=unused;export const getMedia=unused;export const uploadMedia=file=>new Promise(resolve=>window.uploads.push(()=>resolve({id:900+Number(file.name[0]),source_url:'/'+file.name,mime_type:'image/png',title:file.name})));export const updateMedia=unused;`
                                : name.startsWith('@/api/')
                                  ? `const unavailable=async()=>{throw Error('Unexpected fixture API')};export const getGroupMembersPage=unavailable,getGroupsWithReadableMembers=unavailable;export const getDirectorySchema=async()=>({});export const getDirectoryMembers=async()=>[];export const getMemberMentions=async()=>[];export const getApiFailure=()=>({kind:'unknown',status:0,requestId:'',retryable:false});`
                                  : `export const toast={error:m=>{document.getElementById('notice').textContent=m},warning:m=>window.warnings.push(m),success:()=>{},info:()=>{},dismiss:()=>{}};export const confirmDialog=async()=>true;export const promptDialog=async()=>null;`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_REPLY_DRAFT_DIST || path.join(root, 'dist'),
        'assets',
    );
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (
                /^\/(css|assets)\//.test(url.pathname) &&
                names.includes(path.basename(url.pathname))
            ) {
                res.setHeader(
                    'Content-Type',
                    url.pathname.endsWith('.css') ? 'text/css' : 'font/woff2',
                );
                res.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css') && !n.startsWith('shell-'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member'};window.rootItem=${JSON.stringify(rootItem)};window.commentItem=${JSON.stringify(commentItem)};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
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

async function fixture(width) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(origin + '/');
    await page.locator('.ProseMirror').first().waitFor();
    return { page, errors };
}

const inlineEditor = (page) => page.locator('.ProseMirror').first();
const focusEditor = (page) =>
    page.getByRole('dialog', { name: 'Your Reply' }).locator('.ProseMirror');
const notice = (page) => page.getByText('Kept on this device');
const sent = (page) => page.evaluate(() => window.posts);

for (const width of [1280, 390]) {
    test(`a reply written in the form is kept when the form closes (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await inlineEditor(page).click();
            await page.keyboard.type('Keep this reply');
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await page
                .getByRole('button', { name: 'Reply', exact: true })
                .waitFor({ state: 'detached' });
            await page.getByRole('button', { name: 'Open reply', exact: true }).click();
            await inlineEditor(page).waitFor();
            await page.waitForFunction(() =>
                document.querySelector('.ProseMirror')?.textContent.includes('Keep this reply'),
            );
            await notice(page).waitFor();
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`the Focus view and the reply form hold one reply (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await inlineEditor(page).click();
            await page.keyboard.type('Shared text');
            await page.getByRole('button', { name: 'Focus View', exact: true }).click();
            await page.getByRole('dialog', { name: 'Your Reply' }).waitFor();
            await page.waitForFunction(
                () => document.querySelectorAll('.ProseMirror').length === 1,
            );
            await page.waitForFunction(
                () =>
                    document.querySelector('[aria-labelledby="focus-reply-title"] .ProseMirror')
                        ?.textContent === 'Shared text',
            );
            await focusEditor(page).click();
            await page.keyboard.press('End');
            await page.keyboard.type(' and more');
            await page
                .getByRole('dialog', { name: 'Your Reply' })
                .getByRole('button', { name: 'Cancel', exact: true })
                .click();
            await page.getByRole('dialog', { name: 'Your Reply' }).waitFor({ state: 'detached' });
            await page.getByRole('button', { name: 'Open reply', exact: true }).click();
            await page.waitForFunction(() =>
                document
                    .querySelector('.ProseMirror')
                    ?.textContent.includes('Shared text and more'),
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`a reply that failed to send goes again under the same key (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await inlineEditor(page).click();
            await page.keyboard.type('Please publish once');
            await page.getByRole('button', { name: 'Reply', exact: true }).click();
            await page.waitForFunction(() => window.posts.length === 1);
            await page.evaluate(() => window.settle(false));
            await page.waitForFunction(
                () => document.getElementById('notice')?.textContent.length > 0,
            );
            assert.equal(await inlineEditor(page).textContent(), 'Please publish once');
            await page.getByRole('button', { name: 'Reply', exact: true }).click();
            await page.waitForFunction(() => window.posts.length === 2);
            const [first, second] = await sent(page);
            assert.ok(first.headers?.['Idempotency-Key'], 'the first send carries a key');
            assert.equal(second.headers['Idempotency-Key'], first.headers['Idempotency-Key']);
            assert.equal(second.body.content, first.body.content);
            await page.evaluate(() => window.settle(true));
            await page
                .getByRole('button', { name: 'Reply', exact: true })
                .waitFor({ state: 'detached' });
            await page.getByRole('button', { name: 'Open reply', exact: true }).click();
            await inlineEditor(page).waitFor();
            await page.waitForTimeout(100);
            assert.equal(await notice(page).count(), 0, 'nothing is kept once the reply is sent');
            assert.equal(await inlineEditor(page).textContent(), '');
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`a changed reply is sent under a new key (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await inlineEditor(page).click();
            await page.keyboard.type('First version');
            await page.getByRole('button', { name: 'Reply', exact: true }).click();
            await page.waitForFunction(() => window.posts.length === 1);
            await page.evaluate(() => window.settle(false));
            await page.waitForFunction(
                () => document.getElementById('notice')?.textContent.length > 0,
            );
            await inlineEditor(page).click();
            await page.keyboard.press('End');
            await page.keyboard.type(' changed');
            await page.getByRole('button', { name: 'Reply', exact: true }).click();
            await page.waitForFunction(() => window.posts.length === 2);
            const [first, second] = await sent(page);
            assert.ok(first.headers?.['Idempotency-Key']);
            assert.notEqual(second.headers['Idempotency-Key'], first.headers['Idempotency-Key']);
            await page.evaluate(() => window.settle(true));
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`a reply sent from the Focus view keeps its text and key after a failed send (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await inlineEditor(page).click();
            await page.keyboard.type('From focus');
            await page.getByRole('button', { name: 'Focus View', exact: true }).click();
            await page.getByRole('dialog', { name: 'Your Reply' }).waitFor();
            await page.waitForFunction(
                () => document.querySelectorAll('.ProseMirror').length === 1,
            );
            await page.waitForFunction(
                () =>
                    document.querySelector('[aria-labelledby="focus-reply-title"] .ProseMirror')
                        ?.textContent === 'From focus',
            );
            const post = page
                .getByRole('dialog', { name: 'Your Reply' })
                .getByRole('button', { name: 'Post Reply', exact: true });
            await post.click();
            await page.waitForFunction(() => window.posts.length === 1);
            await page.evaluate(() => window.settle(false));
            await page.waitForFunction(
                () => document.getElementById('notice')?.textContent.length > 0,
            );
            assert.equal(await focusEditor(page).textContent(), 'From focus');
            await post.click();
            await page.waitForFunction(() => window.posts.length === 2);
            const [first, second] = await sent(page);
            assert.ok(first.headers?.['Idempotency-Key']);
            assert.equal(second.headers['Idempotency-Key'], first.headers['Idempotency-Key']);
            await page.evaluate(() => window.settle(true));
            await page.getByRole('dialog', { name: 'Your Reply' }).waitFor({ state: 'detached' });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}

/** Pastes a picture into the reply form. Its upload ends with `arrive`, called in any order. */
const pastePicture = (page, name) =>
    page.evaluate((file) => {
        const clipboardData = new DataTransfer();
        clipboardData.items.add(new File(['x'], file, { type: 'image/png' }));
        document
            .querySelector('.ProseMirror')
            .dispatchEvent(
                new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }),
            );
    }, name);
const arrive = (page, index) => page.evaluate((i) => window.uploads[i](), index);
const attachmentsShown = (page) => page.locator('form img').count();

test('a reply waits for every picture that was pasted into it', async () => {
    const { page, errors } = await fixture(1280);
    const reply = page.getByRole('button', { name: 'Reply', exact: true });
    await inlineEditor(page).click();
    await page.keyboard.type('Two pictures');
    await pastePicture(page, '1.png');
    await pastePicture(page, '2.png');
    await arrive(page, 1);
    await page.waitForFunction(() => document.querySelectorAll('form img').length === 1);
    assert.equal(await reply.isDisabled(), true, 'the first picture is still on its way');
    await arrive(page, 0);
    await page.waitForFunction(() => document.querySelectorAll('form img').length === 2);
    await reply.click();
    await page.waitForFunction(() => window.posts.length === 1);
    const [{ body }] = await sent(page);
    assert.deepEqual(
        body.attachments.map((item) => item.attachment_id),
        [902, 901],
    );
    assert.deepEqual(errors, []);
    await page.close();
});

test('a picture that arrives after the reply was emptied or closed does not join the next', async () => {
    for (const leave of ['Discard', 'Cancel']) {
        const { page, errors } = await fixture(1280);
        await inlineEditor(page).click();
        await page.keyboard.type('Something');
        if (leave === 'Discard') {
            // A kept reply can be thrown away once it has come back.
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await page.getByRole('button', { name: 'Open reply', exact: true }).click();
            await notice(page).waitFor();
        }
        await pastePicture(page, '1.png');
        await page.getByRole('button', { name: leave }).click();
        await arrive(page, 0);
        await page.waitForFunction(() => window.warnings.length === 1);
        assert.equal(await attachmentsShown(page), 0);
        assert.deepEqual(errors, []);
        await page.close();
    }
});
