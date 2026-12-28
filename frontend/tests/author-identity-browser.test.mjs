import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, readdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
const discovery = {
    authors: [
        {
            library_author_id: 182,
            name: 'Ben Example',
            author_type: 'network',
            entity_type: 'person',
            network_user_id: 828,
        },
    ],
    network_candidates: [
        {
            network_user_id: 900,
            display_name: 'First-time Contributor',
            library_author_id: null,
            mapping_status: 'unlinked',
            match_basis: 'display_name',
        },
        {
            network_user_id: 901,
            display_name: 'Conflicting Contributor',
            library_author_id: null,
            mapping_status: 'conflict',
            match_basis: 'display_name',
        },
    ],
};
let calls = [],
    fail = false;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-author-browser-'));
    const api = `export const discoverLibraryAuthors=async()=>fetch('/fixture/search').then(r=>r.json());
export const ensureNetworkAuthor=async(userId,courseId)=>{const r=await fetch('/fixture/ensure',{method:'POST',body:JSON.stringify({userId,courseId})});if(!r.ok)throw Error('Identity unavailable');return r.json()};
export const saveLibraryAuthor=async()=>{throw Error('Unexpected generic creation')};`;
    await build({
        stdin: {
            contents: `import React from 'react';import{createRoot}from'react-dom/client';import{useForm,useWatch}from'react-hook-form';import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import Editor from './src/features/lms/pages/CourseWizard/components/CourseIdentityEditor.tsx';
function App(){const f=useForm({defaultValues:{contributors:[],organisers:[],manager_user_id:7}});const value=useWatch({control:f.control,name:'contributors'});return <><Editor control={f.control} register={f.register} isAdmin={false} onManagerSearch={()=>{}} courseType="course" libraryConnected/><output hidden aria-label="Selected contributor data">{JSON.stringify(value)}</output></>};createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}})}><App/></QueryClientProvider>);`,
            resolveDir: root,
            sourcefile: 'author-identity-entry.tsx',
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
                name: 'fixture',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/components\/Icon$/ }, () => ({
                        path: 'icon',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => ({
                        contents:
                            p === 'api'
                                ? api
                                : p === 'feedback'
                                  ? `export const toast={success:message=>{document.getElementById('notice').textContent=message},error:message=>{document.getElementById('notice').textContent=message}};`
                                  : 'export default function Icon(){return null}',
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            if (req.url === '/fixture/search') {
                res.setHeader('Content-Type', 'application/json');
                res.end(JSON.stringify(discovery));
                return;
            }
            if (req.url === '/fixture/ensure') {
                let body = '';
                for await (const chunk of req) body += chunk;
                calls.push(JSON.parse(body));
                res.statusCode = fail ? 503 : 200;
                res.setHeader('Content-Type', 'application/json');
                res.end(
                    JSON.stringify({
                        created: true,
                        identity: { library_author_id: 190, network_user_id: 900, linked: true },
                        author: {
                            id: 190,
                            name: 'Canonical Contributor',
                            author_type: 'network',
                            entity_type: 'person',
                            network_user_id: 900,
                        },
                    }),
                );
                return;
            }
            if (req.url === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (req.url.startsWith('/css/') && names.includes(path.basename(req.url))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(req.url))));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css'))
                    .map((n) => `<link rel="stylesheet" href="/css/${n}">`)
                    .join(
                        '',
                    )}</head><body><div id="notice" role="status"></div><main id="root" class="iarf-network iarf-app--network" style="--iarf-color-primary:#246fbd;max-width:900px;margin:auto;padding:16px"></main><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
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
async function open() {
    calls = [];
    fail = false;
    const page = await browser.newPage({ viewport: { width: 430, height: 900 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto(origin);
    await page
        .getByRole('textbox', { name: 'Search Library authors and Network users' })
        .fill('Contributor');
    await page.getByRole('button', { name: /First-time Contributor/ }).waitFor();
    return { page, errors };
}
test('canonical author 182 is selectable without materialising another identity', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: /Ben Example/ }).click();
        const data = page.getByLabel('Selected contributor data');
        await data.filter({ hasText: 'Ben Example' }).waitFor({ state: 'attached' });
        const selected = JSON.parse(await data.textContent());
        assert.equal(selected[0].library_author_id, 182);
        assert.equal(selected[0].network_user_id, 828);
        assert.equal(selected[0].grant_access, false);
        assert.deepEqual(calls, []);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
test('first-time Network selection resolves canonical attribution without granting access', async () => {
    const { page, errors } = await open();
    try {
        if (process.env.IARF_AUTHOR_SCREENSHOT)
            await page.screenshot({
                path: process.env.IARF_AUTHOR_SCREENSHOT.replace('.png', '-candidates.png'),
                fullPage: true,
            });
        await page.getByRole('button', { name: /First-time Contributor/ }).click();
        await page.getByText('Canonical Contributor', { exact: true }).waitFor();
        const selected = JSON.parse(
            await page.getByLabel('Selected contributor data').textContent(),
        );
        assert.equal(selected[0].library_author_id, 190);
        assert.equal(selected[0].network_user_id, 900);
        assert.equal(selected[0].grant_access, false);
        assert.equal(selected[0].receive_notifications, false);
        assert.deepEqual(calls, [{ userId: 900 }]);
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            true,
        );
        assert.deepEqual(errors, []);
        if (process.env.IARF_AUTHOR_SCREENSHOT)
            await page.screenshot({ path: process.env.IARF_AUTHOR_SCREENSHOT, fullPage: true });
    } finally {
        await page.close();
    }
});
test('failed ensure is visible and never retried automatically; conflicts cannot be selected', async () => {
    const { page, errors } = await open();
    try {
        assert.equal(
            await page.getByRole('button', { name: /Conflicting Contributor/ }).isDisabled(),
            true,
        );
        fail = true;
        await page.getByRole('button', { name: /First-time Contributor/ }).click();
        await page.getByText('Identity unavailable', { exact: true }).waitFor();
        assert.deepEqual(
            JSON.parse(await page.getByLabel('Selected contributor data').textContent()),
            [],
        );
        assert.equal(calls.length, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
