import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
const front = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_COMPLETION_SOURCE_ROOT || front;
let directory, server, browser, origin;
const receipts = [];
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-completion-draft-'));
    await build({
        stdin: {
            contents: `
        import React from 'react';import {createRoot} from 'react-dom/client';import {installUnsavedWorkGuard} from '@/shared/unsaved/unsavedWork';installUnsavedWorkGuard();
        import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
        import {BrowserRouter,Routes,Route} from 'react-router';
        import Editor from './src/features/lms/pages/CourseManagementWorkspace/modules/CompletionModule.tsx';
        import Workspace from './src/features/lms/pages/CourseManagementWorkspace/index.tsx';
        const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
        window.initial={rule_set:{id:10,revision_number:7,state:'draft',rules:{version:1,operator:'all',rules:[{type:'attendance_minutes',minimum_minutes:60}]}},starter:{version:1,operator:'all',rules:[]},validation:[]};
        window.saves=[];window.notices=[];window.revisions=[];window.previews=[];window.client=client;
 if(location.search.includes("starter")) window.initial.rule_set=null;
        function refresh(rev,minutes,courseRev){window.initial={...window.initial,rule_set:{...window.initial.rule_set,revision_number:rev,rules:{version:1,operator:'all',rules:[{type:'attendance_minutes',minimum_minutes:minutes}]}}};client.setQueryData(['lms-completion-rules',101],structuredClone(window.initial))}
 function App(){const [revision,setRevision]=React.useState(91);return <>
          <span aria-label='Fixture revision'>{revision}</span>
          <button onClick={()=>{refresh(8,80,94);setRevision(94)}}>Refresh fixture</button>
          <button onClick={()=>{refresh(9,85,95);setRevision(95)}}>Receive newer fixture</button>
          <button onClick={()=>window.resolveSave?.()}>Resolve fixture save</button>
          <button onClick={()=>window.rejectSave?.()}>Reject fixture save</button>
          {location.search.includes('workspace')?<BrowserRouter><Routes><Route path='/network/courses/:id/manage/*' element={<Workspace/>}/><Route path='/network/courses' element={<div>Closed fixture</div>}/></Routes></BrowserRouter>:<Editor course={{id:101,type:'course'}} courseRevision={revision} onRevision={r=>{window.revisions.push(r);setRevision(current=>Math.max(current,r))}} onDirtyChange={d=>window.dirty=d}/>}
        </>}
        createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><App/></QueryClientProvider>);`,
            resolveDir: sourceRoot,
            sourcefile: 'completion-probe.tsx',
            loader: 'tsx',
        },
        bundle: true,
        jsx: 'automatic',
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'inert-boundaries',
                setup(b) {
                    b.onResolve(
                        {
                            // The workspace's children, and the course text editor it loads lazily.
                            filter: /^(\.\/modules\/|\.\.\/CourseWizard(?:$|\/components\/)|\.\.\/textEditor\/)/,
                        },
                        ({ path: p }) =>
                            p.endsWith('CompletionModule')
                                ? undefined
                                : { path: p, namespace: 'child' },
                    );
                    b.onLoad({ filter: /.*/, namespace: 'child' }, ({ path: p }) => ({
                        contents: p.endsWith('useCoursePublication')
                            ? 'export const canPublishCourse=()=>true;export const canManagePublication=()=>true;'
                            : p.endsWith('CoursePublicationPanel')
                              ? 'import React from "react";export default function Panel({publishDisabledReason}){return <output aria-label="Publication block">{publishDisabledReason||"Ready"}</output>}'
                              : 'import React from "react";export default function Child(){return <div>Inert child</div>}',
                        loader: 'jsx',
                        resolveDir: front,
                    }));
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
          export const getCourse=async()=>({id:101,slug:'101',title:'Fixture course',type:'course',content_revision:91,feature_flags:{learning_profiles:true,completion_engine:true},capabilities:{can_manage_course:true,can_manage_completion_rules:true}});
          export const getLearningProfile=async()=>({progress_mode:'pass_fail'});
          export const getLearningSummary=async()=>{throw Error('Unexpected summary')};
          export const getAssessmentPlacements=async()=>({placements:[]});
          export const getLearningParticipants=async(id,query)=>({items:[{user_id:123,display_name:'Ada Fixture',email:'ada@example.invalid'}].filter((item)=>item.display_name.toLowerCase().includes(query.query.toLowerCase())),total:1,has_more:false});
          export const getCompletionRules=async()=>{window.gets=(window.gets||0)+1;return structuredClone(window.initial)};
          export const saveCompletionRules=(id,payload)=>{window.saves.push({id,payload});return new Promise((resolve,reject)=>{window.rejectSave=()=>reject(Error('Revision conflict'));window.resolveSave=()=>{const saved={id:11,revision_number:8,state:'draft',rules:payload.rules,content_revision:92};if(!window.initial.rule_set || window.initial.rule_set.revision_number<=saved.revision_number)window.initial={...window.initial,rule_set:saved};resolve(saved)}})};
          export const previewCompletionRules=async(id,payload)=>{window.previews.push({id,payload});return {valid:true}};`
                                : `export const confirmDialog=async()=>{window.confirmations=(window.confirmations||0)+1;return false};export const toast={success:m=>window.notices.push(['success',m]),error:m=>window.notices.push(['error',m])};`,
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
                : '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Completion draft</title></head><body><div id="root"></div><script>' +
                      wpI18nStubScript +
                      'window.IARF_Settings={};</script><script type="module" src="/main.js"></script></body></html>',
        );
    });
    await new Promise((r) => server.listen(0, '127.0.0.1', r));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((r) => server.close(r));
    if (process.env.IARF_COMPLETION_RECEIPT)
        await writeFile(
            process.env.IARF_COMPLETION_RECEIPT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    if (directory) await rm(directory, { recursive: true, force: true });
});
const minutes = (page) => page.getByRole('spinbutton', { name: 'Minimum verified minutes' });
const save = (page) => page.getByRole('button', { name: 'Save rules', exact: true });
async function open(mode = '') {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto(
        mode === 'workspace'
            ? origin + '/network/courses/101/manage/completion?workspace=1'
            : origin + (mode ? '?' + mode : ''),
    );
    await save(page).waitFor();
    if (mode !== 'starter') await minutes(page).waitFor();
    return { page, errors };
}
async function refreshSettled(page, rev) {
    await page.waitForFunction(
        (expected) =>
            document.querySelector('[aria-label="Fixture revision"]')?.textContent ===
            String(expected),
        rev,
    );
    await page.evaluate(
        () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
    );
}
async function record(page, name, errors, extra = {}) {
    const row = {
        name,
        ...extra,
        dirty: await page.evaluate(() => window.dirty),
        gets: await page.evaluate(() => window.gets),
        errors,
    };
    receipts.push(row);
    assert.deepEqual(errors, []);
    return row;
}
test('clean completion draft adopts a server refresh', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Refresh fixture', exact: true }).click();
        await refreshSettled(page, 94);
        const value = await minutes(page).inputValue();
        await record(page, 'clean_refresh', errors, { value });
        assert.equal(value, '80');
    } finally {
        await page.close();
    }
});
test('dirty rules retain original values until explicit discard and rebase', async () => {
    const { page, errors } = await open();
    try {
        await minutes(page).fill('75');
        await page.getByRole('button', { name: 'Refresh fixture', exact: true }).click();
        await refreshSettled(page, 94);
        const value = await minutes(page).inputValue();
        const blocked = await save(page).isDisabled();
        assert.equal(value, '75');
        assert.equal(blocked, true);
        assert.equal(await page.evaluate(() => window.dirty), true);
        await page
            .getByRole('button', { name: 'Discard edits and load latest rules', exact: true })
            .click();
        assert.equal(await minutes(page).inputValue(), '80');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const request = await page.evaluate(() => window.saves[0]);
        await record(page, 'explicit_rebase', errors, { value, blocked, request });
        assert.equal(request.payload.expected_rule_revision, 8);
        assert.equal(request.payload.expected_revision, 94);
        await page.getByRole('button', { name: 'Reject fixture save', exact: true }).click();
        await save(page).waitFor();
    } finally {
        await page.close();
    }
});
test('pending completion save disables all editor controls', async () => {
    const { page, errors } = await open();
    try {
        await minutes(page).fill('75');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const disabled = await page
            .locator('fieldset input, fieldset select, fieldset button')
            .evaluateAll(
                (nodes) => nodes.length >= 10 && nodes.every((node) => node.matches(':disabled')),
            );
        assert.equal(disabled, true);
        await page.getByRole('button', { name: 'Resolve fixture save', exact: true }).click();
        await save(page).waitFor();
        await page.waitForFunction(() => window.dirty === false && window.gets === 2);
        const value = await minutes(page).inputValue();
        const request = await page.evaluate(() => window.saves[0]);
        await record(page, 'pending_save', errors, {
            disabled,
            value,
            request,
            revisions: await page.evaluate(() => window.revisions),
        });
        assert.equal(value, '75');
        assert.equal(await minutes(page).isDisabled(), false);
        assert.equal(request.payload.expected_rule_revision, 7);
        assert.equal(request.payload.expected_revision, 91);
        assert.equal(await page.evaluate(() => window.saves.length), 1);
        assert.deepEqual(await page.evaluate(() => window.revisions), [92]);
    } finally {
        await page.close();
    }
});
test('a rejected completion save preserves values and original revisions', async () => {
    const { page, errors } = await open();
    try {
        await minutes(page).fill('75');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Reject fixture save', exact: true }).click();
        await save(page).waitFor();
        await page.waitForFunction(() => window.notices.some((n) => n[0] === 'error'));
        const value = await minutes(page).inputValue();
        assert.equal(value, '75');
        assert.equal(await page.evaluate(() => window.dirty), true);
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const requests = await page.evaluate(() => window.saves);
        await record(page, 'rejected_save', errors, { value, requests });
        assert.equal(requests.length, 2);
        assert.deepEqual(requests[0], requests[1]);
        await page.getByRole('button', { name: 'Reject fixture save', exact: true }).click();
        await save(page).waitFor();
    } finally {
        await page.close();
    }
});
test('older save acknowledgement and refetch retain a newer rule cache', async () => {
    const { page, errors } = await open();
    try {
        await minutes(page).fill('75');
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Receive newer fixture', exact: true }).click();
        await refreshSettled(page, 95);
        await page.getByRole('button', { name: 'Resolve fixture save', exact: true }).click();
        await save(page).waitFor();
        await page.waitForFunction(() => window.dirty === false && window.gets === 2);
        const value = await minutes(page).inputValue();
        const revision = await page.evaluate(
            () =>
                window.client.getQueryData(['lms-completion-rules', 101]).rule_set.revision_number,
        );
        assert.equal(value, '85');
        assert.equal(revision, 9);
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const request = await page.evaluate(() => window.saves[1]);
        await record(page, 'newer_cache', errors, { value, revision, request });
        assert.equal(request.payload.expected_rule_revision, 9);
        assert.equal(request.payload.expected_revision, 95);
        await page.getByRole('button', { name: 'Reject fixture save', exact: true }).click();
        await save(page).waitFor();
    } finally {
        await page.close();
    }
});
test('completion edits use actual workspace publication and navigation guards', async () => {
    const { page, errors } = await open('workspace');
    try {
        await minutes(page).fill('75');
        await page.waitForFunction(() =>
            document.querySelector('[role="status"]')?.textContent.includes('Unsaved changes'),
        );
        const status = await page.getByRole('status').textContent();
        await page.getByRole('button', { name: 'Publish', exact: true }).click();
        const block = await page.getByLabel('Publication block').textContent();
        await page.getByRole('link', { name: 'Close workspace' }).click();
        const confirmations = await page.evaluate(() => window.confirmations);
        await record(page, 'workspace_guard', errors, {
            status,
            block,
            confirmations,
            value: await minutes(page).inputValue(),
        });
        assert.match(block, /Save your changes.*before publishing/);
        assert.equal(confirmations, 1);
        assert.match(page.url(), /manage\/completion/);
        await minutes(page).fill('60');
        await page.waitForFunction(
            () => document.querySelector('[role="status"]')?.textContent === 'Draft',
        );
        await page.getByRole('link', { name: 'Close workspace' }).click();
        await page.getByText('Closed fixture', { exact: true }).waitFor();
        assert.equal(await page.evaluate(() => window.confirmations), 1);
    } finally {
        await page.close();
    }
});
test('local row keys do not make semantically reverted rules dirty', async () => {
    const { page, errors } = await open();
    try {
        const type = page.getByRole('combobox', { name: 'Requirement type' });
        await type.selectOption('overall_points');
        await page.waitForFunction(() => window.dirty === true);
        await type.selectOption('attendance_minutes');
        await page.waitForFunction(() => window.dirty === false);
        const value = await minutes(page).inputValue();
        await record(page, 'semantic_revert', errors, { value });
        assert.equal(value, '60');
    } finally {
        await page.close();
    }
});
test('a starter draft saves its original zero rule revision', async () => {
    const { page, errors } = await open('starter');
    try {
        assert.equal(await save(page).isDisabled(), true);
        await page.getByRole('button', { name: /Manager approval.*Require an explicit/ }).click();
        await save(page).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const request = await page.evaluate(() => window.saves[0]);
        await record(page, 'starter', errors, { request });
        assert.equal(request.payload.expected_rule_revision, 0);
        assert.equal(request.payload.expected_revision, 91);
        assert.equal(request.payload.rules.rules[0].type, 'manager_approval');
    } finally {
        await page.close();
    }
});
test('preview retains the current unsaved draft and the chosen participant', async () => {
    const { page, errors } = await open();
    try {
        await minutes(page).fill('75');
        await page.getByLabel('Participant to check').fill('ada');
        await page.getByRole('button', { name: /^Ada Fixture/ }).click();
        await page.getByRole('button', { name: 'Preview', exact: true }).click();
        await page.getByText('Rules are valid', { exact: true }).waitFor();
        const request = await page.evaluate(() => window.previews[0]);
        await record(page, 'preview', errors, { request });
        assert.equal(request.payload.user_id, 123);
        assert.equal(await minutes(page).inputValue(), '75');
        await page.getByText('Ada Fixture', { exact: true }).waitFor();
        assert.equal(request.payload.rules.rules[0].minimum_minutes, 75);
        assert.equal(await page.evaluate(() => window.saves.length), 0);
    } finally {
        await page.close();
    }
});
