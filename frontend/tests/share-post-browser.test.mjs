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

// A share is a post: a share that failed goes out again under the same key, and a share sent
// after a success, even of the same text, is a new share.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-share-post-'));
    await build({
        stdin: {
            contents: `import React from'react';import{createRoot}from'react-dom/client';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import ShareModal from'@/features/activity/components/ShareModal';
window.posts=[];window.pending=[];
window.settleShare=ok=>{const p=window.pending.shift();if(!p)throw Error('No pending share');ok?p.resolve({data:{id:91}}):p.reject(new Error('Share rejected'))};
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}><ShareModal originalId={42} onClose={()=>{}}/></QueryClientProvider>);`,
            sourcefile: 'share-post-entry.tsx',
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
                name: 'share-post-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/client$/ }, () => ({
                        path: 'client',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/lms$/ }, () => ({
                        path: 'lms',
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
                            name === 'client'
                                ? `const api={get:async()=>({data:[]}),post:(url,body,config)=>{window.posts.push({url,body:structuredClone(body),headers:config?.headers?structuredClone(config.headers):null});return new Promise((resolve,reject)=>window.pending.push({resolve,reject}))}};export const getApiFailure=()=>({kind:'unknown',status:0,requestId:'',retryable:false});export default api;`
                                : name === 'lms'
                                  ? `export const getCourses=async()=>[];`
                                  : `export const toast={error:()=>{},warning:()=>{},success:()=>{},info:()=>{},dismiss:()=>{}};`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(process.env.IARF_SHARE_POST_DIST || path.join(root, 'dist'), 'assets');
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
    await page.getByPlaceholder('Say something about this...').waitFor();
    return { page, errors };
}

const share = (page) => page.getByRole('button', { name: 'Share Now', exact: true });

for (const width of [1280, 390]) {
    test(`a failed share goes again under the same key, and a share after a success is new (${width}px)`, async () => {
        const { page, errors } = await fixture(width);
        try {
            await page.getByPlaceholder('Say something about this...').fill('Look at this');
            await share(page).click();
            await page.waitForFunction(() => window.posts.length === 1);
            await page.evaluate(() => window.settleShare(false));
            await share(page).waitFor();
            await page.waitForFunction(
                () => document.querySelector('button[type="button"]') !== null,
            );
            await share(page).click();
            await page.waitForFunction(() => window.posts.length === 2);
            await page.evaluate(() => window.settleShare(true));
            await share(page).click();
            await page.waitForFunction(() => window.posts.length === 3);
            const [first, second, third] = await page.evaluate(() => window.posts);
            assert.match(first.headers?.['Idempotency-Key'] ?? '', /^[A-Za-z0-9_.:-]{16,128}$/);
            assert.equal(second.headers['Idempotency-Key'], first.headers['Idempotency-Key']);
            assert.equal(third.body.content, first.body.content);
            assert.notEqual(third.headers['Idempotency-Key'], first.headers['Idempotency-Key']);
            await page.evaluate(() => window.settleShare(true));
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
