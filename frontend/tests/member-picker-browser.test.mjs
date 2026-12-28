import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { tmpdir } from 'node:os';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_PICKER_SOURCE_ROOT || root;
const baseline = process.env.IARF_PICKER_BASELINE === '1';
const owner = baseline
    ? 'features/messaging/components/UserSearchModal.tsx'
    : 'shared/members/UserSearchModal.tsx';
let directory, server, browser, origin;
const receipts = [];
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-member-picker-'));
    await build({
        stdin: {
            contents: `
import React,{useState} from 'react';import {createRoot} from 'react-dom/client';
import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
import Picker from './src/${owner}';
const mode=new URLSearchParams(location.search);window.mode=mode;
window.requests=[];window.notices=[];window.confirmed=[];window.pickerCloseCount=0;window.pending=[];
const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
function App(){const[open,setOpen]=useState(true);window.unmountPicker=()=>setOpen(false);return <>
<button onClick={()=>setOpen(true)}>Reopen fixture</button>
{open&&<Picker title="Pick members" initialSelectedUsers={mode.has('initial')?[{id:'1',name:'Ada',mention_name:'ada'}]:[]}
maxSelections={Number(mode.get('max'))||null} onClose={()=>{window.pickerCloseCount++;setOpen(false)}}
onUserSelected={ids=>window.confirmed.push(['csv',ids])}
onUsersSelected={mode.get('callback')==='csv'?null:users=>window.confirmed.push(['objects',users])}/>}</>}
const app=<QueryClientProvider client={client}><App/></QueryClientProvider>;
createRoot(document.getElementById('root')).render(mode.has('strict')?<React.StrictMode>{app}</React.StrictMode>:app);`,
            sourcefile: 'member-picker-entry.tsx',
            resolveDir: sourceRoot,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src') },
        nodePaths: [path.join(root, 'node_modules')],
        define: { 'process.env.NODE_ENV': '"development"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'inert-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/directory$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => ({
                        contents:
                            p === 'feedback'
                                ? `export const toast={warning:m=>window.notices.push(['warning',m]),error:m=>window.notices.push(['error',m])};`
                                : `
const members=[{id:1,name:'Ada',mention_name:'ada'},{id:2,name:'Ben',mention_name:'ben'},{id:3,name:'Cy',mention_name:'cy'}];
const options=(...values)=>values.map(value=>({value,label:value,count:2}));
export const getDirectorySchema=async()=>({schema_version:1,revision:'r',details:[],defaults:{sort:'active',view:'grid'},member_types:[{slug:'volunteer',label:'Volunteers'}],filters:[
 {field_key:'site.country',label:'Country',url_alias:'country',options:options('Japan','Poland')},
 {field_key:'site.skills',label:'Skills',url_alias:null,options:options(...'ABCDEFGHIJKLM'.split('').map(letter=>'Skill '+letter))}]});
export const getDirectoryMembers=(params,signal)=>{
 const request={params:JSON.parse(JSON.stringify(params)),aborted:signal?.aborted||false};window.requests.push(request);
 signal?.addEventListener('abort',()=>{request.aborted=true},{once:true});
 const page=()=>({items:params.page===1?members.slice(0,2):members.slice(2),total:3,page:params.page,per_page:params.per_page,total_pages:2});
 if(params.per_page===100)return new Promise((resolve,reject)=>window.pending.push({resolve:()=>resolve(page()),reject:()=>reject(Error('Fixture bulk rejection'))}));
 return Promise.resolve(page());
};`,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    let css = await readFile(path.join(directory, 'main.css'), 'utf8');
    if (process.env.IARF_PICKER_CSS_DIR) {
        const cssDir = process.env.IARF_PICKER_CSS_DIR;
        const manifest = JSON.parse(
            await readFile(path.join(cssDir, '../.vite/manifest.json'), 'utf8'),
        );
        const visited = new Set(),
            styles = new Set();
        const visit = (key) => {
            if (visited.has(key)) return;
            visited.add(key);
            for (const dependency of manifest[key].imports || []) visit(dependency);
            for (const file of manifest[key].css || []) styles.add(file);
        };
        visit('index.html');
        for (const file of styles) css += await readFile(path.join(cssDir, '..', file), 'utf8');
    }
    server = createServer(async (req, res) => {
        res.setHeader('Content-Type', req.url === '/main.js' ? 'text/javascript' : 'text/html');
        res.end(
            req.url === '/main.js'
                ? await readFile(path.join(directory, 'main.js'))
                : `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Member picker fixture</title><style>${css}</style></head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={};</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((r) => server.close(r));
    if (process.env.IARF_PICKER_RECEIPT)
        await writeFile(process.env.IARF_PICKER_RECEIPT, JSON.stringify(receipts, null, 2) + '\n');
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function open(query = '', width = 1280) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto(origin + '/?' + query);
    await page
        .getByRole('button', { name: /Ada.*@ada/ })
        .waitFor({ timeout: 5000 })
        .catch(async (error) => {
            console.error({ errors, body: await page.locator('body').innerText() });
            throw error;
        });
    return { page, errors };
}
async function settle(page) {
    await page.evaluate(
        () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
    );
}
const bulk = (page) => page.getByRole('button', { name: 'Select All', exact: true });
const confirm = (page) => page.getByRole('button', { name: 'Continue', exact: true });
async function release(page, reject = false) {
    await page.evaluate(
        (reject) => window.pending.shift()[reject ? 'reject' : 'resolve'](),
        reject,
    );
    await settle(page);
}
async function record(page, name, errors) {
    assert.deepEqual(errors, []);
    const state = await page.evaluate(() => ({
        requests: window.requests,
        confirmed: window.confirmed,
        notices: window.notices,
        closed: window.pickerCloseCount,
    }));
    receipts.push({ name, ...state, errors });
    return state;
}

for (const callback of ['objects', 'csv'])
    test(`paginated selection preserves ${callback} callback`, async () => {
        const { page, errors } = await open('callback=' + callback);
        try {
            await page.getByRole('button', { name: /Ada.*@ada/ }).click();
            await page.getByRole('button', { name: 'Load More Results', exact: true }).click();
            await page.getByRole('button', { name: /Cy.*@cy/ }).click();
            await confirm(page).click();
            const state = await record(page, 'healthy_' + callback, errors);
            assert.equal(state.closed, 1);
            assert.deepEqual(
                state.confirmed,
                callback === 'csv'
                    ? [['csv', '1,3']]
                    : [
                          [
                              'objects',
                              [
                                  { id: 1, name: 'Ada', mention_name: 'ada' },
                                  { id: 3, name: 'Cy', mention_name: 'cy' },
                              ],
                          ],
                      ],
            );
            assert.deepEqual(
                state.requests.map((r) => [r.params.page, r.params.per_page]),
                [
                    [1, 20],
                    [2, 20],
                ],
            );
        } finally {
            await page.close();
        }
    });

test('selection ceiling rejects an extra member', async () => {
    const { page, errors } = await open('max=1');
    try {
        await page.getByRole('button', { name: /Ada.*@ada/ }).click();
        await page.getByRole('button', { name: /Ben.*@ben/ }).click();
        await confirm(page).click();
        const state = await record(page, 'ceiling', errors);
        assert.equal(state.confirmed[0][1].length, 1);
        assert.equal(state.notices.filter((n) => n[0] === 'warning').length, 1);
    } finally {
        await page.close();
    }
});

test('search and the directory’s own filters reach the request together', async () => {
    const { page, errors } = await open();
    try {
        await page.getByPlaceholder('Search by name...').fill('Ada');
        const country = page.getByRole('button', { name: 'Country', exact: true });
        await country.click();
        // A short list needs no search box; a long one has it.
        assert.equal(await page.getByLabel('Search in Country').count(), 0);
        await page.getByRole('checkbox', { name: 'Poland' }).check();
        await page.getByRole('checkbox', { name: 'Japan' }).check();
        await page.keyboard.press('Escape');
        assert.equal(
            await page.evaluate(() => document.activeElement.textContent.startsWith('Country')),
            true,
        );
        await page.getByRole('button', { name: 'Skills', exact: true }).click();
        await page.getByLabel('Search in Skills').fill('skill m');
        assert.equal(await page.getByRole('checkbox').count(), 1);
        await page.getByRole('checkbox', { name: 'Skill M' }).check();
        await page.getByRole('button', { name: 'Member type', exact: true }).click();
        await page.getByRole('radio', { name: 'Volunteers' }).check();
        await page.getByRole('button', { name: 'Remove Japan' }).click();
        await page.waitForFunction(() => {
            const { filters, search } = window.requests.at(-1).params;
            return search === 'Ada' && filters['site.country'].length === 1;
        });
        const state = await record(page, 'filter_bindings', errors);
        assert.deepEqual(state.requests.at(-1).params, {
            page: 1,
            per_page: 20,
            sort: 'alphabetical',
            search: 'Ada',
            member_type: 'volunteer',
            filters: { 'site.country': ['Poland'], 'site.skills': ['Skill M'] },
        });
        await page.getByRole('button', { name: 'Clear All', exact: true }).click();
        await page.waitForFunction(() => !window.requests.at(-1).params.member_type);
        assert.equal(await page.getByRole('button', { name: /^Remove/ }).count(), 0);
    } finally {
        await page.close();
    }
});

test('bulk command owns selection and confirmation until both pages finish', async () => {
    const { page, errors } = await open('initial&strict');
    try {
        await bulk(page).click();
        const clear = page.getByRole('button', { name: 'Clear', exact: true });
        if (baseline) {
            assert.equal(await confirm(page).isDisabled(), false);
            await clear.click();
        } else {
            assert.equal(await confirm(page).isDisabled(), true);
            assert.equal(await clear.isDisabled(), true);
            assert.equal(await page.getByPlaceholder('Search by name...').isDisabled(), true);
            assert.equal(await page.getByRole('button', { name: /Ben.*@ben/ }).isDisabled(), true);
        }
        await release(page);
        await page.waitForFunction(() => window.pending.length === 1);
        await release(page);
        await confirm(page).click();
        const state = await record(
            page,
            baseline ? 'baseline_clear_overwritten' : 'bulk_lifetime',
            errors,
        );
        assert.equal(state.confirmed[0][1].length, baseline ? 4 : 3);
        assert.deepEqual(
            state.requests.filter((r) => r.params.per_page === 100).map((r) => r.params.page),
            [1, 2],
        );
    } finally {
        await page.close();
    }
});

test('closing pending bulk cancels work and suppresses obsolete error feedback', async () => {
    const { page, errors } = await open();
    try {
        await bulk(page).click();
        await page.getByRole('button', { name: 'Cancel', exact: true }).click();
        await release(page, true);
        const state = await record(
            page,
            baseline ? 'baseline_obsolete_error' : 'cancelled_error',
            errors,
        );
        assert.equal(state.notices.length, baseline ? 1 : 0);
        assert.equal(state.requests.find((r) => r.params.per_page === 100).aborted, !baseline);
        assert.deepEqual(state.confirmed, []);
    } finally {
        await page.close();
    }
});

if (!baseline) {
    test('same-frame repeated bulk and confirmation share one command lock', async () => {
        const { page, errors } = await open('initial');
        try {
            // Native clicks deliberately share one browser task, before React paints disabled state.
            await page.evaluate(() => {
                const buttons = Array.from(document.querySelectorAll('button'));
                const select = buttons.find((button) => button.textContent.trim() === 'Select All');
                select.click();
                select.click();
                buttons.find((button) => button.textContent.trim() === 'Continue').click();
            });
            const state = await record(page, 'synchronous_lock', errors);
            assert.equal(state.requests.filter((r) => r.params.per_page === 100).length, 1);
            assert.deepEqual(state.confirmed, []);
            await page.getByRole('button', { name: 'Close member selector' }).click();
            await release(page);
        } finally {
            await page.close();
        }
    });
    test('unmounted bulk cannot request another page or alter a reopened picker', async () => {
        const { page, errors } = await open();
        try {
            await bulk(page).click();
            await page.evaluate(() => window.unmountPicker());
            await settle(page);
            await page.getByRole('button', { name: 'Reopen fixture' }).click();
            await release(page);
            assert.equal(await confirm(page).isDisabled(), true);
            const state = await record(page, 'unmounted_success', errors);
            assert.equal(state.requests.filter((r) => r.params.per_page === 100).length, 1);
            assert.equal(state.requests.find((r) => r.params.per_page === 100).aborted, true);
        } finally {
            await page.close();
        }
    });
    test('bulk failure preserves selection and permits a capped retry', async () => {
        const { page, errors } = await open('initial&max=2');
        try {
            await bulk(page).click();
            await release(page, true);
            await bulk(page).click();
            await release(page);
            await page.waitForFunction(() => window.pending.length === 1);
            await release(page);
            await confirm(page).click();
            const state = await record(page, 'failure_retry', errors);
            assert.equal(state.notices.length, 1);
            assert.deepEqual(
                state.confirmed[0][1].map((u) => u.id),
                [1, 2],
            );
        } finally {
            await page.close();
        }
    });
    test('string initial identity matches numeric search identity', async () => {
        const { page, errors } = await open('initial');
        try {
            await page.getByRole('button', { name: /Ada.*@ada/ }).click();
            assert.equal(await confirm(page).isDisabled(), true);
            await record(page, 'canonical_identity', errors);
        } finally {
            await page.close();
        }
    });
}

if (process.env.IARF_PICKER_CSS_DIR && !baseline) {
    for (const width of [1280, 390])
        test(`styled picker retains reachable controls at ${width}px`, async () => {
            const { page, errors } = await open('', width);
            try {
                const dialog = page.getByRole('dialog', { name: 'Pick members' });
                const before = await dialog.boundingBox();
                await bulk(page).click();
                const after = await dialog.boundingBox();
                assert.deepEqual(after, before);
                for (const control of [
                    page.getByRole('button', { name: 'Close member selector' }),
                    page.getByRole('button', { name: 'Cancel', exact: true }),
                    confirm(page),
                ]) {
                    const box = await control.boundingBox();
                    assert.ok(
                        box &&
                            box.x >= 0 &&
                            box.y >= 0 &&
                            box.x + box.width <= width + 1 &&
                            box.y + box.height <= 901,
                    );
                }
                assert.equal(
                    await page.evaluate(() => document.documentElement.scrollWidth),
                    width,
                );
                if (process.env.IARF_PICKER_SCREENSHOTS)
                    await page.screenshot({
                        path: path.join(process.env.IARF_PICKER_SCREENSHOTS, `picker-${width}.png`),
                    });
                await page.getByRole('button', { name: 'Cancel', exact: true }).click();
                await release(page);
                await record(page, 'styled_' + width, errors);
            } finally {
                await page.close();
            }
        });
}
