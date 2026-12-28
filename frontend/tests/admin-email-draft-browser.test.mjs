import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_ADMIN_EMAIL_SOURCE_ROOT || root;
let directory, server, browser, origin;
const receipts = [];
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-admin-email-draft-'));
    await build({
        stdin: {
            contents: `
   import React from 'react';import {createRoot} from 'react-dom/client';
   import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
   import Editor from './src/features/directory/pages/AdminEmail.tsx';
   const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
   const identities=Object.fromEntries(['account','notifications','updates','newsletter'].map(key=>[key,{from_name:key,from_address:key+'@example.test',fixed_reply_to:'',list_id:''}]));
   const streams=Object.fromEntries(['account','security','conversation','activity','reminder','scheduling_poll','digest','calendar_subscription','newsletter','operational_roster'].map(key=>[key,{identity:'account',transport:'wp_mail',enabled:true}]));
   window.response={settings:{revision:'a'.repeat(64),schema_version:1,brand:{organisation_name:'Original organisation',legal_name:'Example legal',support_email:'support@example.test',logo_url:'',preference_center_url:'https://example.test/preferences',postal_address:'Example address'},identities,streams,locks:{'brand.support_email':'protected_brand'}},diagnostics:{healthy:true,transport:{wp_mail_available:true,wp_mail_smtp_detected:false},schema:{suppression_ready:true,unsubscribe_enabled:true},reply:{issuance_configured:true},alignment_warnings:[],last_test:null}};
   window.gets=0;window.saves=[];window.tests=[];window.notices=[];window.client=client;
   const refresh=()=>client.setQueryData(['admin-email-settings'],structuredClone(window.response));
   function App(){return <>
     <button onClick={()=>{window.response.settings.brand.organisation_name='Server organisation';window.response.settings.revision='b'.repeat(64);refresh()}}>Refresh settings fixture</button>
     <button onClick={()=>{window.response.diagnostics.healthy=false;refresh()}}>Refresh diagnostics fixture</button>
     <button onClick={()=>{window.response.settings.brand=Object.fromEntries(Object.entries(window.response.settings.brand).reverse());refresh()}}>Reorder settings fixture</button>
     <button onClick={()=>{window.response.settings.locks['brand.organisation_name']='protected_brand';refresh()}}>Lock name fixture</button>
     <button onClick={()=>{window.response.settings.revision='b'.repeat(64);refresh()}}>Refresh revision fixture</button>
     <button onClick={()=>{window.response.settings.brand.organisation_name='Server organisation';window.response.settings.revision='b'.repeat(64);window.rejectConflict?.()}}>Conflict save fixture</button>
     <button onClick={()=>window.resolveSave?.()}>Complete save fixture</button>
     <button onClick={()=>window.rejectSave?.()}>Reject save fixture</button>
     <button onClick={()=>window.resolveTest?.()}>Complete transport fixture</button>
     <Editor/>
   </>}
   createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><App/></QueryClientProvider>);`,
            resolveDir: sourceRoot,
            sourcefile: 'admin-email-draft-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'inert-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => ({
                        contents:
                            p === 'api'
                                ? `
     export const getAdminEmailSettings=async()=>{window.gets++;return structuredClone(window.response)};
     export const updateAdminEmailSettings=payload=>{window.saves.push(structuredClone(payload));return new Promise((resolve,reject)=>{
       window.rejectSave=()=>reject(Error('Settings rejected'));
       window.rejectConflict=()=>reject(Object.assign(Error('Email settings changed'),{isAxiosError:true,response:{status:409,data:{message:'Email settings changed'}}}));
       window.resolveSave=()=>{const {expected_revision,revision,...values}=payload;const saved={...window.response,settings:{...values,revision:'c'.repeat(64),locks:window.response.settings.locks}};if(!window.response.settings.revision || window.response.settings.revision==='a'.repeat(64))window.response=saved;resolve(structuredClone(saved))};
     })};
     export const sendAdminEmailTest=stream=>{window.tests.push(stream);return new Promise(resolve=>{window.resolveTest=()=>{window.response.diagnostics.last_test={status:'accepted',code:'fixture',stream,at:'2026-10-04'};resolve({message:'Test transport accepted'})}})};`
                                : `export const toast={success:m=>window.notices.push(['success',m]),error:m=>window.notices.push(['error',m])};`,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        res.setHeader('Content-Type', req.url === '/main.js' ? 'text/javascript' : 'text/html');
        res.end(
            req.url === '/main.js'
                ? await readFile(path.join(directory, 'main.js'))
                : '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Email draft fixture</title></head><body><div id="root"></div><script>window.IARF_Settings={};</script><script type="module" src="/main.js"></script></body></html>',
        );
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((r) => server.close(r));
    if (process.env.IARF_ADMIN_EMAIL_RECEIPT)
        await writeFile(
            process.env.IARF_ADMIN_EMAIL_RECEIPT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    if (directory) await rm(directory, { recursive: true, force: true });
});
const nameInput = (page) => page.getByRole('textbox', { name: 'Organisation name', exact: true });
const save = (page) => page.getByRole('button', { name: 'Save email settings', exact: true });
async function open() {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.addInitScript({ content: wpI18nStubScript });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto(origin);
    await nameInput(page).waitFor();
    return { page, errors };
}
async function settle(page) {
    await page.evaluate(
        () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
    );
}
async function record(page, name, errors, extra = {}) {
    receipts.push({ name, ...extra, gets: await page.evaluate(() => window.gets), errors });
    assert.deepEqual(errors, []);
}
test('clean email settings follow a settings refresh', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Refresh settings fixture', exact: true }).click();
        await settle(page);
        const value = await nameInput(page).inputValue();
        await record(page, 'clean_refresh', errors, { value });
        assert.equal(value, 'Server organisation');
    } finally {
        await page.close();
    }
});
test('diagnostics refresh retains an unsaved email settings draft', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page
            .getByRole('button', { name: 'Refresh diagnostics fixture', exact: true })
            .click();
        await page.getByText('Needs attention', { exact: true }).waitFor();
        await settle(page);
        const value = await nameInput(page).inputValue();
        await record(page, 'diagnostics_refresh', errors, { value });
        assert.equal(value, 'Edited organisation');
        assert.equal(await save(page).isDisabled(), false);
    } finally {
        await page.close();
    }
});
test('a transport test refetch retains edits and the selected saved stream', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page.getByRole('button', { name: 'Send test message', exact: true }).click();
        await page.getByRole('button', { name: 'Submitting...', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Complete transport fixture', exact: true }).click();
        await page.waitForFunction(() => window.gets === 2);
        await settle(page);
        const value = await nameInput(page).inputValue();
        const tests = await page.evaluate(() => window.tests);
        await record(page, 'transport_refresh', errors, { value, tests });
        assert.equal(value, 'Edited organisation');
        assert.deepEqual(tests, ['account']);
    } finally {
        await page.close();
    }
});
test('a changed settings source preserves edits until explicit rebase', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page.getByRole('button', { name: 'Refresh settings fixture', exact: true }).click();
        await settle(page);
        const value = await nameInput(page).inputValue();
        const blocked = await save(page).isDisabled();
        await record(page, 'changed_source', errors, { value, blocked });
        assert.equal(value, 'Edited organisation');
        assert.equal(blocked, true);
        await page
            .getByRole('button', { name: 'Discard edits and load latest settings', exact: true })
            .click();
        assert.equal(await nameInput(page).inputValue(), 'Server organisation');
        assert.equal(await save(page).isDisabled(), false);
    } finally {
        await page.close();
    }
});
test('pending settings save disables edit and transport controls until acknowledgement', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
        const disabled = await nameInput(page).isDisabled();
        const testDisabled = await page
            .getByRole('button', { name: 'Send test message', exact: true })
            .isDisabled();
        assert.equal(disabled, true);
        assert.equal(testDisabled, true);
        await page.getByRole('button', { name: 'Complete save fixture', exact: true }).click();
        await save(page).waitFor();
        assert.equal(await nameInput(page).inputValue(), 'Edited organisation');
        assert.equal(await nameInput(page).isDisabled(), false);
        assert.equal(await page.evaluate(() => window.saves.length), 1);
        assert.equal(await page.evaluate(() => window.gets), 2);
        await record(page, 'pending_save', errors, {
            disabled,
            testDisabled,
            saves: await page.evaluate(() => window.saves),
        });
    } finally {
        await page.close();
    }
});
test('rejected settings save preserves values and omits host locks from the payload', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Reject save fixture', exact: true }).click();
        await save(page).waitFor();
        await page.getByRole('alert').waitFor();
        const value = await nameInput(page).inputValue();
        const payload = await page.evaluate(() => window.saves[0]);
        await record(page, 'rejected_save', errors, { value, payload });
        assert.equal(value, 'Edited organisation');
        assert.equal('locks' in payload, false);
        assert.equal(payload.brand.organisation_name, 'Edited organisation');
    } finally {
        await page.close();
    }
});
test('host locks and mandatory streams remain enforced', async () => {
    const { page, errors } = await open();
    try {
        const locked = await page
            .getByRole('textbox', { name: /Support email.*Set in the server/ })
            .isDisabled();
        const mandatory = await page
            .getByText('Mandatory · always enabled', { exact: true })
            .count();
        await record(page, 'policy_controls', errors, { locked, mandatory });
        assert.equal(locked, true);
        // A lock says why it is there and where the value can be changed.
        await page.getByText(/can only be changed there, in IARF_EMAIL_/).waitFor();
        assert.equal(mandatory, 3);
        assert.equal(await page.getByRole('checkbox', { name: /Enabled/ }).count(), 7);
    } finally {
        await page.close();
    }
});

test('new host locks retain dirty values and require explicit reload', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page.getByRole('button', { name: 'Lock name fixture', exact: true }).click();
        await settle(page);
        const input = page.getByRole('textbox', { name: /Organisation name.*Set in the server/ });
        const value = await input.inputValue();
        const disabled = await input.isDisabled();
        const blocked = await save(page).isDisabled();
        await record(page, 'new_host_lock', errors, { value, disabled, blocked });
        assert.equal(value, 'Edited organisation');
        assert.equal(disabled, true);
        assert.equal(blocked, true);
        await page
            .getByRole('button', { name: 'Discard edits and load latest settings', exact: true })
            .click();
        assert.equal(await input.inputValue(), 'Original organisation');
    } finally {
        await page.close();
    }
});
test('settings property order does not stale a dirty draft and clean reversion follows refresh', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page.getByRole('button', { name: 'Reorder settings fixture', exact: true }).click();
        await settle(page);
        assert.equal(await nameInput(page).inputValue(), 'Edited organisation');
        assert.equal(await save(page).isDisabled(), false);
        await nameInput(page).fill('Original organisation');
        await page
            .getByRole('status')
            .getByText('Email settings are up to date', { exact: true })
            .waitFor();
        await page.getByRole('button', { name: 'Refresh settings fixture', exact: true }).click();
        await settle(page);
        const value = await nameInput(page).inputValue();
        await record(page, 'semantic_equality', errors, { value });
        assert.equal(value, 'Server organisation');
    } finally {
        await page.close();
    }
});

test('settings saves submit the edited revision as a control field only', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        const payload = await page.evaluate(() => window.saves[0]);
        assert.equal(payload.expected_revision, 'a'.repeat(64));
        assert.equal('revision' in payload, false);
        assert.equal('locks' in payload, false);
        await record(page, 'revision_control', errors, { payload });
    } finally {
        await page.close();
    }
});

test('a server conflict refetches current settings without losing the unsaved draft', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Conflict save fixture', exact: true }).click();
        await page.waitForFunction(() => window.gets === 2);
        await page
            .getByRole('button', { name: 'Discard edits and load latest settings', exact: true })
            .waitFor();
        assert.equal(await nameInput(page).inputValue(), 'Edited organisation');
        assert.equal(await save(page).isDisabled(), true);
        assert.equal(await page.evaluate(() => window.saves.length), 1);
        await page
            .getByRole('button', { name: 'Discard edits and load latest settings', exact: true })
            .click();
        assert.equal(await nameInput(page).inputValue(), 'Server organisation');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 2);
        assert.equal(await page.evaluate(() => window.saves[1].expected_revision), 'b'.repeat(64));
        await record(page, 'conflict_reconciliation', errors);
    } finally {
        await page.close();
    }
});

test('a changed server revision invalidates a dirty draft even when visible values match', async () => {
    const { page, errors } = await open();
    try {
        await nameInput(page).fill('Edited organisation');
        await page.getByRole('button', { name: 'Refresh revision fixture', exact: true }).click();
        await settle(page);
        assert.equal(await nameInput(page).inputValue(), 'Edited organisation');
        assert.equal(await save(page).isDisabled(), true);
        await record(page, 'revision_only_refresh', errors);
    } finally {
        await page.close();
    }
});

test('a pending acknowledgement preserves newer cached settings until refetch', async () => {
    const { page, errors } = await open();
    try {
        await page.evaluate(() => {
            window.cacheRevisions = [];
            window.unsubscribeCache = window.client.getQueryCache().subscribe(() => {
                window.cacheRevisions.push(
                    window.client.getQueryData(['admin-email-settings'])?.settings.revision,
                );
            });
        });
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Refresh settings fixture', exact: true }).click();
        await page.getByRole('button', { name: 'Complete save fixture', exact: true }).click();
        await page.waitForFunction(() => window.gets === 2);
        await save(page).waitFor();
        await settle(page);
        assert.equal(await nameInput(page).inputValue(), 'Server organisation');
        const revisions = await page.evaluate(() => window.cacheRevisions);
        assert.equal(revisions.includes('c'.repeat(64)), false);
        await record(page, 'newer_pending_snapshot', errors, { revisions });
    } finally {
        await page.evaluate(() => window.unsubscribeCache?.());
        await page.close();
    }
});

test('settings from a legacy server remain editable without a revision token', async () => {
    const { page, errors } = await open();
    try {
        await page.evaluate(() => {
            delete window.response.settings.revision;
            window.client.setQueryData(['admin-email-settings'], structuredClone(window.response));
        });
        await settle(page);
        await nameInput(page).fill('Edited organisation');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        const payload = await page.evaluate(() => window.saves[0]);
        assert.equal('expected_revision' in payload, false);
        assert.equal('revision' in payload, false);
        await record(page, 'legacy_revision_absent', errors, { payload });
    } finally {
        await page.close();
    }
});
