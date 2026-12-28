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

// Escape closes the innermost open thing only: the mention list or the formatting menu first,
// then the Focus view. The real Focus view and the real rich text editor run over stub API modules.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-focus-escape-'));
    await build({
        stdin: {
            contents: `import React,{useState}from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import FocusReplyModal from'@/shared/components/FocusReplyModal';
function Harness(){const[open,setOpen]=useState(true);return <><button onClick={()=>setOpen(true)}>Open focus view</button><FocusReplyModal isOpen={open} onClose={()=>{window.closes+=1;setOpen(false)}} rootItem={window.rootItem} replyingToItem={null} onReplySubmit={()=>undefined} isSending={false}/></>}
window.closes=0;createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient()}><Harness/></QueryClientProvider>);`,
            sourcefile: 'focus-escape-entry.tsx',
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
                name: 'focus-escape-boundaries',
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
                                ? `const unused=async()=>{throw Error('Unexpected fixture API')};export const getSharedGroupTopicThread=async()=>null;export default{get:unused,post:unused,put:unused,patch:unused,delete:unused};export const deleteActivity=unused;export const getTags=async()=>[];export const deleteMedia=unused;export const getMedia=unused;export const uploadMedia=unused;export const updateMedia=unused;`
                                : name.startsWith('@/api/')
                                  ? `const unavailable=async()=>{throw Error('Unexpected fixture API')};export const getGroupMembersPage=unavailable,getGroupsWithReadableMembers=unavailable;export const getDirectorySchema=async()=>({});export const getDirectoryMembers=async()=>[];export const getMemberMentions=async()=>[];export const getApiFailure=()=>({kind:'unknown',status:0,requestId:'',retryable:false});`
                                  : `export const toast={error:()=>{},warning:()=>{},success:()=>{},info:()=>{},dismiss:()=>{}};export const confirmDialog=async()=>true;export const promptDialog=async()=>null;`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_FOCUS_ESCAPE_DIST || path.join(root, 'dist'),
        'assets',
    );
    const names = await readdir(assets);
    const rootItem = {
        id: 1,
        user_id: 2,
        user_name: 'Ann',
        content: '<p>Root post</p>',
        date: '2026-12-01T10:00:00Z',
        component: 'activity',
        iarf_topic_title: 'Topic',
        comments: [],
    };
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
                    )}</head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member'};window.rootItem=${JSON.stringify(rootItem)};</script><script type="module" src="/main.js"></script></body></html>`,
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
    await page.goto(origin + '/', { timeout: 30000 });
    await page.getByRole('dialog', { name: 'Your Reply' }).waitFor();
    return { page, errors };
}

const closes = (page) => page.evaluate(() => window.closes);
const focusView = (page) => page.getByRole('dialog', { name: 'Your Reply' });

for (const width of [1280, 390]) {
    test(`Escape closes the formatting menu before the Focus view (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await page.getByRole('button', { name: 'More formatting' }).first().click();
            await page.getByRole('menu').first().waitFor();
            await page.keyboard.press('Escape');
            await page.getByRole('menu').first().waitFor({ state: 'hidden' });
            assert.equal(await focusView(page).isVisible(), true, 'the Focus view stays open');
            assert.equal(await closes(page), 0);
            await page.keyboard.press('Escape');
            await focusView(page).waitFor({ state: 'hidden' });
            assert.equal(await closes(page), 1);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`Escape closes the mention list before the Focus view (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await page.locator('.ProseMirror').first().click();
            await page.keyboard.type('@');
            await page.getByRole('listbox', { name: 'Actions and mentions' }).waitFor();
            await page.keyboard.press('Escape');
            await page
                .getByRole('listbox', { name: 'Actions and mentions' })
                .waitFor({ state: 'hidden' });
            assert.equal(await focusView(page).isVisible(), true, 'the Focus view stays open');
            assert.equal(await closes(page), 0);
            await page.keyboard.press('Escape');
            await focusView(page).waitFor({ state: 'hidden' });
            assert.equal(await closes(page), 1);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
