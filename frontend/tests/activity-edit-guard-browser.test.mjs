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

// An inline edit with changes asks before it is closed; an edit without changes closes at once.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-activity-edit-guard-'));
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{useForm}from'react-hook-form';import ActivityEditModal from'@/features/activity/components/ActivityEditModal';
const item={id:5,type:'activity_update',content:{rendered:'<p>Saved text</p>'},iarf_attachments:[],iarf_topic_title:'',iarf_theme:''};
const start={content:'<p>Saved text</p>',videoUrls:[''],topic:'',theme:'',tags:''};
window.saves=[];window.confirms=[];window.confirmAnswer=true;
function Harness(){const[editing,setEditing]=useState(true);const[attachments,setAttachments]=useState(item.iarf_attachments);const form=useForm({defaultValues:start});return <><button type="button" onClick={()=>{form.reset(start);setAttachments(item.iarf_attachments);setEditing(true)}}>Start editing</button>{editing&&<ActivityEditModal item={item} editForm={form} onEdit={async()=>{window.saves.push(attachments.length)}} setIsEditing={setEditing} canAdmin={false} isAuthor={true} availableThemes={[]} editAttachments={attachments} setEditAttachments={setAttachments} removeAttachment={()=>{}}/>}</>}
createRoot(document.getElementById('root')).render(<Harness/>);`,
            sourcefile: 'activity-edit-guard-entry.tsx',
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
                name: 'activity-edit-guard-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        {
                            filter: /\/(RichTextEditor|MediaLibraryModal|ActivityFileAttachmentEditor|VideoField)$/,
                        },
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
                                ? `const unused=()=>{throw Error('Unexpected fixture API')};export const uploadMedia=()=>new Promise(resolve=>{window.finishUpload=()=>resolve({id:901,source_url:'/one.png',mime_type:'image/png'})});`
                                : name === 'feedback'
                                  ? `export const toast={error:()=>{},warning:()=>{},success:()=>{},info:()=>{},dismiss:()=>{}};export const confirmDialog=async options=>{window.confirms.push(options.title);return window.confirmAnswer!==false};`
                                  : name === 'RichTextEditor'
                                    ? `export default function Editor({value,onChange}){return <textarea aria-label="Edit content" value={value||''} onChange={e=>onChange(e.target.value)}/>}`
                                    : `export default function Stub(){return null}`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_ACTIVITY_EDIT_DIST || path.join(root, 'dist'),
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
                    )}</head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1};</script><script type="module" src="/main.js"></script></body></html>`,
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
    await page.getByRole('textbox', { name: 'Edit content' }).waitFor();
    return { page, errors };
}

const editor = (page) => page.getByRole('textbox', { name: 'Edit content' });
const button = (page, name) => page.getByRole('button', { name, exact: true });
const confirms = (page) => page.evaluate(() => window.confirms.length);

for (const width of [1280, 390]) {
    test(`an edit without changes closes at once (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await button(page, 'Cancel').click();
            await editor(page).waitFor({ state: 'detached' });
            assert.equal(await confirms(page), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`an edit with changes asks, and a refusal keeps the edit open (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await editor(page).fill('Changed text');
            await page.evaluate(() => (window.confirmAnswer = false));
            await button(page, 'Cancel').click();
            await page.waitForFunction(() => window.confirms.length === 1);
            assert.equal(await editor(page).inputValue(), 'Changed text');
            await page.evaluate(() => (window.confirmAnswer = true));
            await button(page, 'Close editor').click();
            await editor(page).waitFor({ state: 'detached' });
            assert.equal(await confirms(page), 2);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
    test(`a closed edit leaves no unsaved work behind (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await editor(page).fill('Changed then left');
            await page.evaluate(() => (window.confirmAnswer = true));
            await button(page, 'Cancel').click();
            await editor(page).waitFor({ state: 'detached' });
            assert.equal(await confirms(page), 1);
            await button(page, 'Start editing').click();
            await editor(page).waitFor();
            assert.equal(await editor(page).inputValue(), '<p>Saved text</p>');
            await button(page, 'Cancel').click();
            await editor(page).waitFor({ state: 'detached' });
            assert.equal(await confirms(page), 1);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}

test('an edit is saved with the picture that was dropped into it', async () => {
    const { page, errors } = await fixture(1280);
    await page.evaluate(() => {
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(new File(['x'], 'one.png', { type: 'image/png' }));
        document
            .querySelector('form')
            .dispatchEvent(
                new DragEvent('drop', { dataTransfer, bubbles: true, cancelable: true }),
            );
    });
    const save = button(page, 'Save Changes');
    await page.getByText('Uploading...').waitFor();
    assert.equal(await save.isDisabled(), true);
    await page.evaluate(() => window.finishUpload());
    await save.click();
    await page.waitForFunction(() => window.saves.length === 1);
    assert.deepEqual(await page.evaluate(() => window.saves), [1]);
    assert.deepEqual(errors, []);
    await page.close();
});
