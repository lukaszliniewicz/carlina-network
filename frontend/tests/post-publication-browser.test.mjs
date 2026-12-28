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

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-post-publication-'));
    const modalSource = process.env.IARF_POST_PUBLICATION_SOURCE;
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Modal from'@/shared/components/PostUpdateModal';import{UndoContext}from'@/shared/context/undoContextState';import{useUnsavedWork}from'@/shared/unsaved/useUnsavedWork';
function Holder(){useUnsavedWork(true);return null}
const first={content:'<p>Original</p>',iarf_attachments:[],theme:'',topic:'',poll:{question:'Which day?',options:[{text:'Monday'},{text:'Friday'}],is_anonymous:false,is_multiple:false}};const second={content:'<p>Second draft</p>',iarf_attachments:[],theme:'',topic:''};
function Harness(){const params=new URLSearchParams(location.search);const[open,setOpen]=useState(true),[type,setType]=useState(params.get('type')||'text'),[edit,setEdit]=useState(params.get('mode')==='edit'?first:null),[mounted,setMounted]=useState(true),[restored,setRestored]=useState(null),[holding,setHolding]=useState(false);return <><nav><button onClick={()=>setHolding(true)}>Hold another editor</button><button onClick={()=>setRestored({type:'post',payload:{content:'Restored draft',tags:[]},snapshot:{origin:location.pathname+location.search,type:'image',values:{content:'Restored draft',image_url:[{id:902,source_url:'/restored.svg',selectedUrl:'/restored.svg',mime_type:'image/svg+xml'}],video_url:'',uploaded_video_url:'',link_url:'',link_title:'',title:'',theme:'',tags:''},attachments:[],notificationAudience:null,notificationSubject:'',isAnnouncement:false,selectedBook:null,recommendationKind:'book',manualEntry:false,libraryDestination:'public',linkPreview:null,showBulkAdd:false,bulkAddText:''}})}>Restore draft</button><button onClick={()=>setOpen(true)}>Open composer</button><button onClick={()=>{const e=window.undoCalls.at(-1);setRestored({type:'post',payload:e.payload,snapshot:e.snapshot})}}>Undo last post</button><button onClick={()=>setType(t=>t==='image'?'text':'image')}>Switch type</button><button onClick={()=>setEdit(e=>e===first?second:first)}>Switch edited post</button><button onClick={()=>setMounted(false)}>Unmount composer</button><button onClick={()=>{setMounted(true);setOpen(true)}}>Remount composer</button></nav>{holding&&<Holder/>}{mounted&&<UndoContext.Provider value={{restoredDraft:restored,clearRestoredDraft:()=>setRestored(null),publishWithUndo:async(payload,execute,snapshot)=>{const entry={payload:structuredClone(payload),snapshot:structuredClone(snapshot)};window.undoCalls.push(entry);try{await execute(payload)}finally{entry.finalSnapshot=structuredClone(snapshot)}},cancelAndRestore:async()=>{}}}><Modal isOpen={open} type={type} draftPlace={params.get('place')||''} initialData={edit} onClose={()=>setOpen(false)} onPost={payload=>{window.posts.push(structuredClone(payload));return new Promise((resolve,reject)=>window.pending.push({resolve,reject}))}}/></UndoContext.Provider>}</>};window.posts=[];window.notices=[];window.confirms=[];window.confirmAnswer=true;window.undoCalls=[];window.libraryCalls=[];window.pending=[];window.settlePost=ok=>{const p=window.pending.shift();if(!p)throw Error('No pending post');ok?p.resolve({id:91}):p.reject(new Error('Post rejected'))};createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><Harness/></QueryClientProvider>);`,
            sourcefile: 'post-media-entry.tsx',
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
                name: 'post-media-boundaries',
                setup(b) {
                    if (modalSource) {
                        assert.ok(path.isAbsolute(modalSource));
                        b.onResolve({ filter: /^@\/shared\/components\/PostUpdateModal$/ }, () => ({
                            path: modalSource,
                            namespace: 'frozen-modal',
                        }));
                        b.onLoad(
                            { filter: /.*/, namespace: 'frozen-modal' },
                            async ({ path: filename }) => ({
                                contents: await readFile(filename, 'utf8'),
                                loader: 'tsx',
                                resolveDir: path.join(root, 'src/shared/components'),
                            }),
                        );
                    }
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        { filter: /\/(RichTextEditor|MediaLibraryModal|PostPreview)$/ },
                        ({ path: name }) => ({
                            path: name.split('/').at(-1),
                            namespace: 'fixture',
                        }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === 'api'
                                ? `export const getTags=async()=>[];export const createLibraryItem=async payload=>{window.libraryCalls.push({kind:'create',payload:structuredClone(payload)});return{id:501,content_revision:7}};export const updateLibraryRecommendation=async(id,payload)=>{window.libraryCalls.push({kind:'update',id,payload:structuredClone(payload)});return{id,content_revision:8}};const unused=()=>{throw Error('Unexpected fixture API')};export const getLinkPreview=unused,copyLinkPreviewPicture=unused,uploadMedia=unused,searchBooks=unused,searchLibraryCatalogue=unused,importBookMetadata=unused,getGroupLibraryCollections=unused,createGroupLibraryCollection=unused;`
                                : name === 'feedback'
                                  ? `const notice=(level,message)=>{window.notices.push({level,message});document.getElementById('notice').textContent=message};export const toast={error:m=>notice('error',m),warning:m=>notice('warning',m),success:m=>notice('success',m)};export const confirmDialog=async options=>{window.confirms.push(options.title);return window.confirmAnswer!==false};`
                                  : name === 'RichTextEditor'
                                    ? `export default function Editor({value,onChange}){return <textarea aria-label="Post content" value={value||''} onChange={e=>onChange(e.target.value)}/>}`
                                    : name === 'MediaLibraryModal'
                                      ? `export default function Library({onSelect,onClose}){return <div role="dialog" aria-label="Fixture library"><button onClick={()=>onSelect([{id:901,source_url:'/library.svg',selectedUrl:'/library.svg',mime_type:'image/svg+xml',iarf_media_kind:'diagram',title:'Library diagram'}])}>Select fixture image</button><button onClick={onClose}>Close fixture library</button></div>}`
                                      : `export default function Preview({payload}){return <div data-testid="post-review">{payload.content}</div>}`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_POST_PUBLICATION_DIST || path.join(root, 'dist'),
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
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1};</script><script type="module" src="/main.js"></script></body></html>`,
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
async function fixture(width, query = '') {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.setDefaultTimeout(5000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(origin + '/' + query);
    if (query.includes('type=recommend')) await button(page, 'Close post dialog').waitFor();
    else if (query.includes('type=poll')) await question(page).waitFor();
    else await page.getByRole('textbox', { name: 'Post content' }).waitFor();
    return { page, errors };
}
const content = (page) => page.getByRole('textbox', { name: 'Post content' });
const question = (page) => page.locator('[name="poll.question"]');
const button = (page, name) => page.getByRole('button', { name, exact: true });
// The open composer covers the harness controls, so the control is pressed from the page.
const holdAnother = (page) =>
    page.evaluate(() =>
        [...document.querySelectorAll('button')]
            .find((b) => b.textContent === 'Hold another editor')
            .click(),
    );
async function posted(page, count = 1) {
    await page.waitForFunction((count) => window.posts.length === count, count);
}
async function settle(page, ok) {
    await page.evaluate((ok) => window.settlePost(ok), ok);
}
for (const width of [1280, 390]) {
    test(`review captures one command and locks same-turn publication (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await content(page).fill('A captured draft');
            await button(page, 'Preview post').click();
            await page.getByTestId('post-review').waitFor();
            assert.deepEqual(
                await page.evaluate(() => [window.posts.length, window.undoCalls.length]),
                [0, 0],
            );
            await button(page, 'Post').evaluate((b) => {
                b.click();
                b.click();
            });
            await posted(page);
            for (const name of ['Posting…', 'Cancel', 'Edit draft'])
                assert.equal(await button(page, name).isDisabled(), true);
            const [post, undo] = await page.evaluate(() => [window.posts[0], window.undoCalls[0]]);
            assert.equal(post.content, 'A captured draft');
            assert.deepEqual(undo.payload, post);
            assert.equal(undo.snapshot.values.content, 'A captured draft');
            assert.equal(undo.snapshot.origin, '/');
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            assert.deepEqual(
                await page.evaluate(() => [window.posts.length, window.undoCalls.length]),
                [1, 1],
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`failed immediate publication retains draft and unlocks retry (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await content(page).fill('Keep this draft');
            await button(page, 'Post').click();
            await posted(page);
            await settle(page, false);
            await button(page, 'Post').waitFor();
            assert.equal(await content(page).inputValue(), 'Keep this draft');
            assert.equal(await page.getByRole('status').textContent(), 'Post rejected');
            await button(page, 'Post').click();
            await posted(page, 2);
            assert.deepEqual(
                await page.evaluate(() => window.posts[0]),
                await page.evaluate(() => window.posts[1]),
            );
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            assert.equal(await page.evaluate(() => window.undoCalls.length), 2);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`poll edits bypass Undo and preserve the question after failure (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?mode=edit&type=poll');
        try {
            assert.equal(await question(page).inputValue(), 'Which day?');
            await question(page).fill('Which evening?');
            await button(page, 'Save changes').click();
            await posted(page);
            await settle(page, false);
            await button(page, 'Save changes').waitFor();
            assert.equal(await question(page).inputValue(), 'Which evening?');
            assert.equal(await page.evaluate(() => window.undoCalls.length), 0);
            await button(page, 'Save changes').click();
            await posted(page, 2);
            await settle(page, true);
            await question(page).waitFor({ state: 'hidden' });
            assert.equal(await page.evaluate(() => window.undoCalls.length), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`review returns to editing without a write (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await content(page).fill('First draft');
            await button(page, 'Preview post').click();
            await button(page, 'Edit draft').click();
            await content(page).fill('Second draft');
            await button(page, 'Preview post').click();
            assert.equal(await page.getByTestId('post-review').textContent(), 'Second draft');
            assert.deepEqual(
                await page.evaluate(() => [window.posts.length, window.undoCalls.length]),
                [0, 0],
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`recommendation recovery updates the created Library item on retry (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?type=recommend');
        try {
            await button(page, 'Enter book details manually').click();
            await page.getByRole('textbox', { name: /^Title/ }).fill('Reusable recommendation');
            await page
                .getByRole('textbox', { name: /Where to get it/ })
                .fill('https://example.test/book');
            await content(page).fill('Read this');
            await button(page, 'Post').click();
            await posted(page);
            await settle(page, false);
            await button(page, 'Post').waitFor();
            assert.equal(await content(page).inputValue(), 'Read this');
            await button(page, 'Post').click();
            await posted(page, 2);
            const calls = await page.evaluate(() => window.libraryCalls);
            assert.deepEqual(
                calls.map((call) => [call.kind, call.id]),
                [
                    ['create', undefined],
                    ['update', 501],
                ],
            );
            assert.equal(calls[1].payload.title, 'Reusable recommendation');
            assert.deepEqual(
                await page.evaluate(() => window.undoCalls[0].finalSnapshot.savedRecommendation),
                { id: 501, revision: 7 },
            );
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`a retry of the same post reuses its key, and changed text gets a new one (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await content(page).fill('Retry me');
            await button(page, 'Post').click();
            await posted(page);
            await settle(page, false);
            await button(page, 'Post').waitFor();
            await button(page, 'Post').click();
            await posted(page, 2);
            await settle(page, false);
            await button(page, 'Post').waitFor();
            await content(page).fill('Retry me, changed');
            await button(page, 'Post').click();
            await posted(page, 3);
            const [first, second, third] = await page.evaluate(() => window.posts);
            assert.match(first.idempotencyKey, /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.equal(second.idempotencyKey, first.idempotencyKey);
            assert.match(third.idempotencyKey, /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.notEqual(third.idempotencyKey, first.idempotencyKey);
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`an unsent post stays on this device and comes back when the composer opens again (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?place=feed');
        try {
            await content(page).fill('Kept for later');
            await button(page, 'Close post dialog').click();
            await content(page).waitFor({ state: 'hidden' });
            await button(page, 'Open composer').click();
            await content(page).waitFor();
            assert.equal(await content(page).inputValue(), 'Kept for later');
            await page.getByText('Kept on this device').waitFor();
            assert.equal(await page.evaluate(() => window.posts.length), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`discarding a kept post empties the composer and forgets it (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?place=feed');
        try {
            await content(page).fill('Discard me');
            await button(page, 'Close post dialog').click();
            await content(page).waitFor({ state: 'hidden' });
            await button(page, 'Open composer').click();
            await page.getByText('Kept on this device').waitFor();
            await button(page, 'Discard draft').click();
            await page.getByText('Kept on this device').waitFor({ state: 'detached' });
            assert.equal(await content(page).inputValue(), '');
            await button(page, 'Close post dialog').click();
            await content(page).waitFor({ state: 'hidden' });
            await button(page, 'Open composer').click();
            await content(page).waitFor();
            assert.equal(await content(page).inputValue(), '');
            assert.equal(await page.getByText('Kept on this device').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`a sent post is not kept, and its text sent again is a new post (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?place=feed');
        try {
            await content(page).fill('Sent once');
            await button(page, 'Post').click();
            await posted(page);
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            await button(page, 'Open composer').click();
            await content(page).waitFor();
            assert.equal(await content(page).inputValue(), '');
            assert.equal(await page.getByText('Kept on this device').count(), 0);
            await content(page).fill('Sent once');
            await button(page, 'Post').click();
            await posted(page, 2);
            const [first, second] = await page.evaluate(() => window.posts);
            assert.match(second.idempotencyKey, /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.notEqual(second.idempotencyKey, first.idempotencyKey);
            await settle(page, true);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`an undone post comes back under a new key (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await content(page).fill('Undo this');
            await button(page, 'Post').click();
            await posted(page);
            await settle(page, true);
            await content(page).waitFor({ state: 'hidden' });
            await button(page, 'Undo last post').click();
            await content(page).waitFor();
            assert.equal(await content(page).inputValue(), 'Undo this');
            await button(page, 'Post').click();
            await posted(page, 2);
            const [first, second] = await page.evaluate(() => window.posts);
            assert.match(second.idempotencyKey, /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.notEqual(second.idempotencyKey, first.idempotencyKey);
            await settle(page, true);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`closing an edit with changes asks first, and an edit keeps no draft (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?mode=edit&place=feed');
        try {
            await content(page).fill('Changed in edit');
            await page.evaluate(() => (window.confirmAnswer = false));
            await button(page, 'Cancel').click();
            await content(page).waitFor();
            assert.equal(await page.evaluate(() => window.confirms.length), 1);
            assert.equal(await content(page).inputValue(), 'Changed in edit');
            await page.evaluate(() => (window.confirmAnswer = true));
            await button(page, 'Cancel').click();
            await content(page).waitFor({ state: 'hidden' });
            assert.equal(await page.evaluate(() => window.confirms.length), 2);
            await button(page, 'Open composer').click();
            await content(page).waitFor();
            assert.equal(await page.getByText('Kept on this device').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`closing a new post does not ask about another editor's unsaved work (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await holdAnother(page);
            await content(page).fill('Kept on this device');
            await button(page, 'Close post dialog').click();
            await content(page).waitFor({ state: 'hidden' });
            assert.equal(await page.evaluate(() => window.confirms.length), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`closing an edit without changes does not ask about another editor's unsaved work (${width}px)`, async () => {
        const { page, errors } = await fixture(width, '?mode=edit');
        try {
            await holdAnother(page);
            await button(page, 'Cancel').click();
            await content(page).waitFor({ state: 'hidden' });
            assert.equal(await page.evaluate(() => window.confirms.length), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
