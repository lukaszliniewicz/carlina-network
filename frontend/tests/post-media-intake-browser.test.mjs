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
const svg =
    '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#478d69"/></svg>';
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-post-media-'));
    const modalSource = process.env.IARF_POST_MEDIA_SOURCE;
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Modal from'@/shared/components/PostUpdateModal';import{UndoContext}from'@/shared/context/undoContextState';
const first={content:'<p>Original</p>',iarf_attachments:[],theme:'',topic:''};const second={content:'<p>Second draft</p>',iarf_attachments:[],theme:'',topic:''};
function Harness(){const[open,setOpen]=useState(true),[type,setType]=useState('image'),[edit,setEdit]=useState(null),[mounted,setMounted]=useState(true),[restored,setRestored]=useState(null);return <><nav><button onClick={()=>setRestored({type:'post',payload:{content:'Restored draft',tags:[]},snapshot:{origin:location.pathname+location.search,type:'image',values:{content:'Restored draft',image_url:[{id:902,source_url:'/restored.svg',selectedUrl:'/restored.svg',mime_type:'image/svg+xml'}],video_url:'',uploaded_video_url:'',link_url:'',link_title:'',title:'',theme:'',tags:''},attachments:[],notificationAudience:null,notificationSubject:'',isAnnouncement:false,selectedBook:null,recommendationKind:'book',manualEntry:false,libraryDestination:'public',linkPreview:null,showBulkAdd:false,bulkAddText:''}})}>Restore draft</button><button onClick={()=>setOpen(true)}>Open composer</button><button onClick={()=>setType(t=>t==='image'?'text':'image')}>Switch type</button><button onClick={()=>setEdit(e=>e===first?second:first)}>Switch edited post</button><button onClick={()=>setMounted(false)}>Unmount composer</button><button onClick={()=>{setMounted(true);setOpen(true)}}>Remount composer</button></nav>{mounted&&<UndoContext.Provider value={{restoredDraft:restored,clearRestoredDraft:()=>setRestored(null),publishWithUndo:async(payload,execute)=>execute(payload),cancelAndRestore:async()=>{}}}><Modal isOpen={open} type={type} initialData={edit} onClose={()=>setOpen(false)} onPost={payload=>{window.posts.push(payload);}}/></UndoContext.Provider>}</>};window.posts=[];window.notices=[];window.uploadStarts=[];createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><Harness/></QueryClientProvider>);`,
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
                    if (process.env.IARF_POST_MEDIA_API_SOURCE) {
                        b.onLoad({ filter: /\.ts$/ }, async ({ path: filename }) => {
                            if (filename !== process.env.IARF_POST_MEDIA_API_SOURCE) return;
                            return {
                                contents: await readFile(filename, 'utf8'),
                                loader: 'ts',
                                resolveDir: path.join(root, 'src/api'),
                            };
                        });
                    }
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
                                ? `import{uploadMedia as actualUpload}from ${JSON.stringify(process.env.IARF_POST_MEDIA_API_SOURCE || path.join(root, 'src/api/common.ts'))};export const uploadMedia=async(file,options)=>{window.uploadStarts.push(file.name);return actualUpload(file,options)};export const getTags=async()=>[];const unused=()=>{throw Error('Unexpected fixture API')};export const getLinkPreview=unused,copyLinkPreviewPicture=unused,searchBooks=unused,searchLibraryCatalogue=unused,importBookMetadata=unused,createLibraryItem=unused,updateLibraryRecommendation=unused,getGroupLibraryCollections=unused,createGroupLibraryCollection=unused;`
                                : name === 'feedback'
                                  ? `const notice=(level,message)=>{window.notices.push({level,message});document.getElementById('notice').textContent=message};export const confirmDialog=async()=>true;export const toast={error:m=>notice('error',m),warning:m=>notice('warning',m),success:m=>notice('success',m)};`
                                  : name === 'RichTextEditor'
                                    ? `export default function Editor({value,onChange}){return <textarea aria-label="Post content" value={value||''} onChange={e=>onChange(e.target.value)}/>}`
                                    : name === 'MediaLibraryModal'
                                      ? `export default function Library({onSelect,onClose}){return <div role="dialog" aria-label="Fixture library"><button onClick={()=>onSelect([{id:901,source_url:'/library.svg',selectedUrl:'/library.svg',mime_type:'image/svg+xml',iarf_media_kind:'diagram',title:'Library diagram'}])}>Select fixture image</button><button onClick={onClose}>Close fixture library</button></div>}`
                                      : `export default function Preview(){return <div>Fixture post preview</div>}`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(process.env.IARF_POST_MEDIA_DIST || path.join(root, 'dist'), 'assets');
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
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>window.IARF_Settings={root:'/wp-json/',user_id:1};</script><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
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
    const page = await browser.newPage({ viewport: { width, height: 844 } }),
        uploads = [],
        errors = [],
        unexpected = [];
    page.setDefaultTimeout(3000);
    await page.addInitScript(() => {
        window.transportTimeouts = [];
        window.failureEvents = [];
        window.addEventListener('iarf-api-failure', (event) =>
            window.failureEvents.push(event.detail.kind),
        );
        const send = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.send = function (body) {
            window.transportTimeouts.push(this.timeout);
            return send.call(this, body);
        };
    });
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const request = route.request(),
            url = new URL(request.url());
        if (url.pathname === '/wp-json/iarf/v1/media/upload' && request.method() === 'POST') {
            uploads.push({ route, name: request.postData()?.match(/filename="([^"]+)"/)?.[1] });
            return;
        }
        if (request.resourceType() === 'image') {
            await route.fulfill({ contentType: 'image/svg+xml', body: svg });
            return;
        }
        if (url.origin === origin && !url.pathname.startsWith('/wp-json/')) {
            await route.continue();
            return;
        }
        unexpected.push({ method: request.method(), path: url.pathname });
        await route.fulfill({ status: 500, json: { message: 'Unexpected fixture request' } });
    });
    await page.goto(origin);
    await page.getByRole('button', { name: 'Close post dialog' }).waitFor();
    await page.getByRole('textbox', { name: 'Post content' }).fill('A recoverable draft');
    return { page, uploads, errors, unexpected };
}
async function drop(page, names = ['image.png'], times = 1) {
    await page.evaluate(
        ({ names, times }) => {
            const target = document.querySelector('.iarf-modal-scope form').parentElement;
            for (let i = 0; i < times; i++) {
                const transfer = new DataTransfer();
                for (const name of names)
                    transfer.items.add(
                        new File(['fixture'], name, {
                            type: name.endsWith('.png') ? 'image/png' : '',
                        }),
                    );
                target.dispatchEvent(
                    new DragEvent('drop', {
                        bubbles: true,
                        cancelable: true,
                        dataTransfer: transfer,
                    }),
                );
            }
        },
        { names, times },
    );
}
async function waitUploads(f, count) {
    const end = Date.now() + 3000;
    while (f.uploads.length < count && Date.now() < end)
        await new Promise((r) => setTimeout(r, 10));
    assert.equal(f.uploads.length, count);
}
async function settle(f, index, { id = 71, error, malformed = false } = {}) {
    const response = f.page.waitForResponse((res) =>
        new URL(res.url()).pathname.endsWith('/wp-json/iarf/v1/media/upload'),
    );
    await f.uploads[index].route.fulfill({
        status: error ? 503 : 200,
        json: error
            ? { message: error }
            : {
                  id: malformed ? 0 : id,
                  attachment_id: malformed ? 0 : id,
                  source_url: `/original-${id}.svg`,
                  mime_type: 'image/svg+xml',
                  iarf_media_kind: 'diagram',
                  iarf_viewer_url: `/viewer-${id}.svg`,
                  iarf_network_file_url: `/canonical-${id}.svg`,
                  title: `Diagram ${id}`,
                  media_details: { sizes: { large: { source_url: `/raster-${id}.png` } } },
              },
    });
    await (await response).finished();
    await f.page.evaluate(
        () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
    );
}
async function settleName(f, name, result) {
    const index = f.uploads.findIndex((entry) => entry.name === name);
    assert.ok(index >= 0, `Missing upload for ${name}`);
    return settle(f, index, result);
}
async function publish(f) {
    await f.page.getByRole('button', { name: /^(Post|Save changes)$/ }).click();
    await f.page.waitForFunction(() => window.posts.length === 1);
    return f.page.evaluate(() => window.posts[0]);
}
async function check(f) {
    assert.deepEqual(f.errors, []);
    assert.deepEqual(f.unexpected, []);
}
for (const width of [390, 1280]) {
    test(`media transport uses upload timeout policy (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            assert.deepEqual(await f.page.evaluate(() => window.transportTimeouts), [0]);
            await settle(f, 0, { id: 96 });
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [96],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`retired network failure has no draft or global connection toast (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page.getByRole('button', { name: 'Close post dialog' }).click();
            await f.page.getByRole('button', { name: 'Open composer' }).click();
            const failed = f.page.waitForEvent('requestfailed', {
                predicate: (request) =>
                    new URL(request.url()).pathname.endsWith('/wp-json/iarf/v1/media/upload'),
            });
            await f.uploads[0].route.abort('failed');
            await failed;
            await f.page.evaluate(
                () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
            );
            assert.deepEqual(await f.page.evaluate(() => window.failureEvents), []);
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            await check(f);
        } finally {
            await f.page.close();
        }
    });

    test(`current removal survives pending upload (${width})`, async () => {
        const f = await fixture(width);
        try {
            await f.page.locator('.composer-dropzone').click();
            await f.page.getByRole('button', { name: 'Select fixture image' }).click();
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page.locator('.composer-dropzone button').first().click();
            await settle(f, 0, { id: 89 });
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [89],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`Undo restoration retires old upload (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page
                .getByRole('button', { name: 'Restore draft' })
                .evaluate((button) => button.click());
            await f.page.getByRole('textbox', { name: 'Post content' }).waitFor();
            await settle(f, 0, { id: 90 });
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [902],
            );
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`bounded queue drains completely in input order (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['1.png', '2.png', '3.png', '4.png', '5.png']);
            assert.equal(await f.page.evaluate(() => window.uploadStarts.length), 3);
            await waitUploads(f, 3);
            await settleName(f, '2.png', { id: 92 });
            await waitUploads(f, 4);
            await settleName(f, '4.png', { id: 94 });
            await waitUploads(f, 5);
            await settleName(f, '3.png', { id: 93 });
            await settleName(f, '5.png', { id: 95 });
            await settleName(f, '1.png', { id: 91 });
            assert.deepEqual(f.uploads.map((entry) => entry.name).sort(), [
                '1.png',
                '2.png',
                '3.png',
                '4.png',
                '5.png',
            ]);
            const images = f.page.locator('.composer-dropzone img');
            assert.equal(await images.count(), 5);
            assert.equal(
                await images.evaluateAll((items) =>
                    items.every((item) => item.complete && item.naturalWidth > 0),
                ),
                true,
            );
            if (process.env.IARF_POST_MEDIA_SCREENSHOTS) {
                await f.page.screenshot({
                    path: path.join(
                        process.env.IARF_POST_MEDIA_SCREENSHOTS,
                        `post-media-${width}.png`,
                    ),
                });
            }
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [91, 92, 93, 94, 95],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });

    test(`primary diagram payload and synchronous duplicate-drop lock (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['diagram.SVG'], 2);
            assert.equal(await f.page.evaluate(() => window.uploadStarts.length), 1);
            await waitUploads(f, 1);
            assert.equal(f.uploads[0].name, 'diagram.SVG');
            await settle(f, 0, { id: 73 });
            const post = await publish(f);
            assert.deepEqual(
                post.attachments.map((a) => a.attachment_id),
                [73],
            );
            assert.equal(post.attachments[0].url, '/viewer-73.svg');
            assert.equal(post.attachments[0].viewer_url, '/viewer-73.svg');
            assert.equal(post.attachments[0].media_kind, 'diagram');
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`pending upload preserves a newer library selection (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page.getByRole('button', { name: 'Change Selection' }).click();
            await f.page.getByRole('button', { name: 'Select fixture image' }).click();
            await settle(f, 0, { id: 74 });
            const post = await publish(f);
            assert.deepEqual(
                post.attachments.map((a) => a.attachment_id),
                [901, 74],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`close and reopen retire late successful upload (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page.getByRole('button', { name: 'Close post dialog' }).click();
            await f.page.getByRole('button', { name: 'Open composer' }).click();
            await settle(f, 0);
            assert.equal(await f.page.locator('.composer-dropzone img').count(), 0);
            assert.equal(await f.page.getByText('Uploading...', { exact: true }).count(), 0);
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`close and reopen retire late upload failure (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await f.page.getByRole('button', { name: 'Open composer' }).click();
            await settle(f, 0, { error: 'Old draft failure' });
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            assert.equal(await f.page.getByText('Uploading...', { exact: true }).count(), 0);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`switching edited post retires upload and busy state (${width})`, async () => {
        const f = await fixture(width);
        try {
            await f.page
                .getByRole('button', { name: 'Switch edited post' })
                .evaluate((button) => button.click());
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page
                .getByRole('button', { name: 'Switch edited post' })
                .evaluate((button) => button.click());
            assert.equal(await f.page.getByText('Uploading...', { exact: true }).count(), 0);
            await settle(f, 0);
            assert.equal(await f.page.locator('.composer-dropzone img').count(), 0);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`retired batch completion cannot clear a newer draft upload (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['old.png']);
            await waitUploads(f, 1);
            await f.page
                .getByRole('button', { name: 'Switch type' })
                .evaluate((button) => button.click());
            await drop(f.page, ['new.png']);
            await waitUploads(f, 2);
            await settle(f, 0, { id: 75 });
            assert.equal(
                await f.page.getByRole('button', { name: 'Post', exact: true }).isDisabled(),
                true,
            );
            assert.equal(await f.page.getByText('Uploading...', { exact: true }).count(), 1);
            await settle(f, 1, { id: 76 });
            const post = await publish(f);
            assert.deepEqual(
                post.attachments.map((a) => a.attachment_id),
                [76],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`partial batch retains successes in input order and awaits pending work (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['first.png', 'failed.png', 'last.png']);
            await waitUploads(f, 3);
            await settleName(f, 'last.png', { id: 79 });
            await settleName(f, 'failed.png', { error: 'Fixture failure' });
            assert.equal(
                await f.page.getByRole('button', { name: 'Post', exact: true }).isDisabled(),
                true,
            );
            await settleName(f, 'first.png', { id: 77 });
            const post = await publish(f);
            assert.deepEqual(
                post.attachments.map((a) => a.attachment_id),
                [77, 79],
            );
            assert.match(
                (await f.page.evaluate(() => window.notices)).at(-1).message,
                /Fixture failure/,
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`batch concurrency is bounded and queued work retires on close (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['1.png', '2.png', '3.png', '4.png', '5.png']);
            await waitUploads(f, 3);
            await f.page.getByRole('button', { name: 'Close post dialog' }).click();
            await f.page.getByRole('button', { name: 'Open composer' }).click();
            for (let i = 0; i < 3; i++) await settle(f, i, { id: 80 + i });
            assert.equal(f.uploads.length, 3);
            assert.equal(await f.page.locator('.composer-dropzone img').count(), 0);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`invalid response is rejected and the next upload can retry (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await settle(f, 0, { malformed: true });
            assert.equal(await f.page.locator('.composer-dropzone img').count(), 0);
            assert.match(
                (await f.page.evaluate(() => window.notices)).at(-1).message,
                /usable attachment/,
            );
            await drop(f.page, ['retry.png']);
            await waitUploads(f, 2);
            await settle(f, 1, { id: 85 });
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [85],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`native form submission cannot publish while upload is pending (${width})`, async () => {
        const f = await fixture(width);
        try {
            await f.page.locator('.composer-dropzone').click();
            await f.page.getByRole('button', { name: 'Select fixture image' }).click();
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page
                .locator('form')
                .evaluate((form) =>
                    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })),
                );
            await f.page.evaluate(
                () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
            );
            assert.equal(await f.page.evaluate(() => window.posts.length), 0);
            await settle(f, 0, { id: 86 });
            assert.deepEqual(
                (await publish(f)).attachments.map((a) => a.attachment_id),
                [901, 86],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`unmount retires old completion without affecting remount (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page);
            await waitUploads(f, 1);
            await f.page
                .getByRole('button', { name: 'Unmount composer' })
                .evaluate((button) => button.click());
            await f.page
                .getByRole('button', { name: 'Remount composer' })
                .evaluate((button) => button.click());
            await settle(f, 0, { id: 87 });
            assert.equal(await f.page.locator('.composer-dropzone img').count(), 0);
            assert.deepEqual(await f.page.evaluate(() => window.notices), []);
            await check(f);
        } finally {
            await f.page.close();
        }
    });
    test(`non-image drop does not upload; duplicate identities attach once (${width})`, async () => {
        const f = await fixture(width);
        try {
            await drop(f.page, ['notes.pdf']);
            assert.equal(f.uploads.length, 0);
            await f.page
                .getByRole('button', { name: 'Switch type' })
                .evaluate((button) => button.click());
            await drop(f.page, ['one.png', 'two.png']);
            await waitUploads(f, 2);
            await settle(f, 0, { id: 88 });
            await settle(f, 1, { id: 88 });
            const post = await publish(f);
            assert.deepEqual(
                post.attachments.map((a) => a.attachment_id),
                [88],
            );
            await check(f);
        } finally {
            await f.page.close();
        }
    });
}
