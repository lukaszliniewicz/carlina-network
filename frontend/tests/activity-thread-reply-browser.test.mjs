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

// The real post card with its thread: the reply form under the post and Focus view share one
// kept reply, the form steps aside while Focus view is open, and a sent reply leaves nothing behind.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

const rootItem = {
    id: 5,
    user_id: 2,
    user_name: 'Ann',
    user_avatar: '',
    content: { rendered: '<p>Root post</p>' },
    date: '2026-12-01T10:00:00Z',
    date_gmt: '2026-12-01T10:00:00Z',
    component: 'activity',
    type: 'activity_update',
    iarf_topic_title: '',
    iarf_attachments: [],
    attachments: [],
    comments: [],
};

const stubModules = [
    'ActivityHeader',
    'ActivityActions',
    'ActivityActionButton',
    'ActivityMoveModal',
    'ActivityEditModal',
    'ActivityContent',
    'ActivityTranslationNotice',
    'ShareModal',
    'PostUpdateModal',
    'Lightbox',
    'MediaLibraryModal',
    'ActivityFileAttachmentEditor',
];

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-activity-thread-reply-'));
    await build({
        stdin: {
            contents: `import React from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import ActivityItem from'@/features/activity/components/ActivityItem';
window.posts=[];window.pending=[];
window.settleReply=ok=>{const p=window.pending.shift();if(!p)throw Error('No pending reply');ok?p.resolve({data:{id:91,success:true}}):p.reject(Object.assign(new Error('The request timed out'),{code:'ECONNABORTED'}))};
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><ActivityItem item={window.rootItem} invalidationKey={['activity']} level={0} showGroupInfo={false} canPin={false}/></QueryClientProvider>);`,
            sourcefile: 'activity-thread-reply-entry.tsx',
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
                name: 'activity-thread-reply-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api(\/.*)?$/ }, ({ path: name }) => ({
                        path: name,
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        {
                            filter: new RegExp(
                                `/(${stubModules.join('|')}|useActivityCardAssets|useActivityTranslationLanguage|useImpressions)$`,
                            ),
                        },
                        ({ path: name }) => ({ path: name.split('/').at(-1), namespace: 'stub' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'stub' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === 'useActivityCardAssets'
                                ? `export default function useActivityCardAssets(){return {};}`
                                : name === 'useActivityTranslationLanguage'
                                  ? `export default function useActivityTranslationLanguage(){return null;}`
                                  : name === 'useImpressions'
                                    ? `export default function useImpressions(){}`
                                    : `export default function Stub(){return null;}`,
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        resolveDir: root,
                        loader: 'jsx',
                        contents:
                            name === '@/api'
                                ? `const unused=async()=>{throw Error('Unexpected fixture API')};export const getSharedGroupTopicThread=async()=>null;const api={get:async()=>({data:[]}),post:(url,body,config)=>{window.posts.push({url,body:structuredClone(body),headers:config?.headers?structuredClone(config.headers):null});return new Promise((resolve,reject)=>window.pending.push({resolve,reject}))},put:unused,patch:unused,delete:async()=>({data:{}})};export default api;export const getActivityPoll=async()=>({});export const getActivityTopics=async()=>[];export const getNotificationPrefs=async()=>({comment_view_mode:'flat'});export const updateNotificationPrefs=async()=>({});export const moveFlattenActivity=async()=>({});export const setPinnedActivity=async()=>({});export const toggleActivitySubscription=async()=>({});export const uploadMedia=unused;export const getTags=async()=>[];export const deleteActivity=unused;export const deleteMedia=unused;export const getMedia=unused;export const updateMedia=unused;export const getDirectorySchema=async()=>({});export const getDirectoryMembers=async()=>[];export const getMemberMentions=async()=>[];`
                                : name.startsWith('@/api/')
                                  ? `const unavailable=async()=>{throw Error('Unexpected fixture API')};export const getGroupMembersPage=unavailable,getGroupsWithReadableMembers=unavailable;export const getDirectorySchema=async()=>({});export const getDirectoryMembers=async()=>[];export const getMemberMentions=async()=>[];export const sendReport=async()=>({});export const getApiFailure=()=>({kind:'unknown',status:0,requestId:'',retryable:false});`
                                  : `export const toast={error:m=>{document.getElementById('notice').textContent=m},warning:()=>{},success:()=>{},info:()=>{},dismiss:()=>{}};export const confirmDialog=async()=>true;export const promptDialog=async()=>null;`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_ACTIVITY_THREAD_DIST || path.join(root, 'dist'),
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
                    )}</head><body><div id="notice" role="status"></div><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:1,user_name:'Test member',user_avatar:''};window.rootItem=${JSON.stringify(rootItem)};</script><script type="module" src="/main.js"></script></body></html>`,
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
    await page.getByText('Write a reply...', { exact: true }).waitFor();
    return { page, errors };
}

const button = (page, name) => page.getByRole('button', { name, exact: true });
const placeholder = (page) => page.getByText('Write a reply...', { exact: true });
const threadEditor = (page) => page.locator('.ProseMirror').first();
const focusDialog = (page) => page.getByRole('dialog', { name: 'Your Reply' });
const focusEditor = (page) => focusDialog(page).locator('.ProseMirror');
const sentText = (body) => body.content.replace(/<[^>]*>/g, '');
const draftKeys = (page) =>
    page.evaluate(() => Object.keys(localStorage).filter((key) => key.startsWith('iarf-draft:')));
const storedText = (page) =>
    page.evaluate(() =>
        Object.keys(localStorage)
            .map((key) => localStorage.getItem(key))
            .join('\n'),
    );

for (const width of [1280, 390]) {
    test(`a reply written under the post is carried through Focus view and back, and sent once (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await placeholder(page).click();
            await threadEditor(page).waitFor();
            await threadEditor(page).click();
            await page.keyboard.type('First words');
            await button(page, 'Focus View').click();
            await focusDialog(page).waitFor();
            await page.waitForFunction(
                () =>
                    document.querySelector('[role="dialog"] .ProseMirror')?.textContent ===
                    'First words',
            );
            await focusEditor(page).click();
            await page.keyboard.press('End');
            await page.keyboard.type(' and more');
            await focusDialog(page).getByRole('button', { name: 'Cancel', exact: true }).click();
            await focusDialog(page).waitFor({ state: 'detached' });
            await page.waitForFunction(
                () =>
                    document.querySelector('.ProseMirror')?.textContent === 'First words and more',
            );
            await button(page, 'Reply').click();
            await page.waitForFunction(() => window.posts.length === 1);
            const [post] = await page.evaluate(() => window.posts);
            assert.equal(sentText(post.body), 'First words and more');
            await page.evaluate(() => window.settleReply(true));
            await placeholder(page).waitFor();
            await page.waitForTimeout(600);
            assert.deepEqual(await draftKeys(page), []);
            await placeholder(page).click();
            await threadEditor(page).waitFor();
            assert.equal(await threadEditor(page).textContent(), '');
            assert.equal(await page.getByText('Kept on this device').count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`after a reply is sent from Focus view, no form writes the old text back (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await placeholder(page).click();
            await threadEditor(page).waitFor();
            await threadEditor(page).click();
            await page.keyboard.type('Second words');
            await button(page, 'Focus View').click();
            await focusDialog(page).waitFor();
            await page.waitForFunction(
                () =>
                    document.querySelector('[role="dialog"] .ProseMirror')?.textContent ===
                    'Second words',
            );
            await focusDialog(page)
                .getByRole('button', { name: 'Post Reply', exact: true })
                .click();
            await page.waitForFunction(() => window.posts.length === 1);
            const [post] = await page.evaluate(() => window.posts);
            assert.equal(sentText(post.body), 'Second words');
            await page.evaluate(() => window.settleReply(true));
            await focusDialog(page).waitFor({ state: 'detached' });
            await placeholder(page).waitFor();
            await page.waitForTimeout(700);
            assert.deepEqual(await draftKeys(page), []);
            assert.equal((await storedText(page)).includes('Second words'), false);
            await placeholder(page).click();
            await threadEditor(page).waitFor();
            assert.equal(await threadEditor(page).textContent(), '');
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
