import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_LEARNING_DESIGN_SOURCE_ROOT || root;
let directory, server, browser, origin;
const receipts = [];

// Actual profile editor and query cache; API, toast and save acknowledgement are inert.
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-learning-design-draft-'));
    await build({
        stdin: {
            contents: `
              import React from 'react';import {createRoot} from 'react-dom/client';import {installUnsavedWorkGuard} from '@/shared/unsaved/unsavedWork';installUnsavedWorkGuard();
              import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
              import {BrowserRouter,Routes,Route} from 'react-router';
              import Editor from './src/features/lms/pages/CourseManagementWorkspace/modules/LearningDesignModule.tsx';
              import Workspace from './src/features/lms/pages/CourseManagementWorkspace/index.tsx';
              const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
              window.profile={course_id:101,progress_mode:'off',quizzes_enabled:false,assignments_enabled:false,credential_mode:'none',certificate_template_id:0,config_revision:7,content_revision:91};
              window.saves=[];window.notices=[];window.revisions=[];
              function App(){const [revision,setRevision]=React.useState(91);return <>
                <span aria-label='Fixture course revision'>{revision}</span>
                <button onClick={()=>{client.setQueryData(['lms-learning-profile',101],{...window.profile,progress_mode:'informational',assignments_enabled:true,config_revision:8,content_revision:94});setRevision(94);}}>Refresh profile</button>
                <button onClick={()=>{client.setQueryData(['lms-learning-profile',101],{...window.profile,progress_mode:'informational',assignments_enabled:true,config_revision:9,content_revision:95});setRevision(95);}}>Receive newer profile</button>
                <button onClick={()=>window.resolveSave?.()}>Complete save</button>
                <button onClick={()=>window.rejectSave?.()}>Reject save</button>
                {window.location.search.includes('workspace=1') ? <BrowserRouter><Routes><Route path='/network/courses/:id/manage/*' element={<Workspace/>}/><Route path='/network/courses' element={<div>Workspace closed</div>}/></Routes></BrowserRouter> : <Editor course={{id:101,type:'course'}} courseRevision={revision} onRevision={r=>window.revisions.push(r)} onDirtyChange={dirty=>window.dirty=dirty}/>}
              </>}
              createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><App/></QueryClientProvider>);
            `,
            resolveDir: sourceRoot,
            sourcefile: 'learning-design-draft-entry.tsx',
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
                name: 'inert-api',
                setup(b) {
                    b.onResolve(
                        {
                            // The workspace's children, and the course text editor it loads lazily.
                            filter: /^(\.\/modules\/|\.\.\/CourseWizard(?:$|\/components\/)|\.\.\/textEditor\/)/,
                        },
                        ({ path: p }) =>
                            p.endsWith('LearningDesignModule')
                                ? undefined
                                : { path: p, namespace: 'fixture-child' },
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture-child' }, ({ path: p }) =>
                        p.endsWith('useCoursePublication')
                            ? {
                                  contents:
                                      'export const canPublishCourse=()=>true;export const canManagePublication=()=>true;',
                                  loader: 'js',
                              }
                            : {
                                  contents: p.endsWith('CoursePublicationPanel')
                                      ? 'import React from "react";export default function Panel({publishDisabledReason}){return <output aria-label="Publication block">{publishDisabledReason||"Ready"}</output>}'
                                      : 'import React from "react";export default function Child(){return <div>Inert editor boundary</div>}',
                                  loader: 'jsx',
                                  resolveDir: root,
                              },
                    );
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
              export const getCourse=async()=>({id:101,slug:'101',title:'Draft course',type:'course',content_revision:91,feature_flags:{learning_profiles:true},capabilities:{can_manage_course:true,can_manage_completion_rules:true}});
              export const getLearningSummary=async()=>{throw Error('Unexpected summary query')};
              export const getLearningProfile=async()=>{window.gets=(window.gets||0)+1;return {...window.profile}};
              export const updateLearningProfile=(id,payload)=>{window.saves.push({id,payload});return new Promise((resolve,reject)=>{
                window.resolveSave=()=>resolve({...window.profile,...payload,config_revision:8,content_revision:92});
                window.rejectSave=()=>reject(Error('Revision conflict'));
              })};`
                                : `export const confirmDialog=async()=>{window.confirmations=(window.confirmations||0)+1;return false};export const toast={success:m=>window.notices.push(['success',m]),error:m=>window.notices.push(['error',m])};`,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                '<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Learning design draft</title></head><body><div id="root"></div><script>' +
                    wpI18nStubScript +
                    'window.IARF_Settings={};</script><script type="module" src="/main.js"></script></body></html>',
            );
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (process.env.IARF_LEARNING_DESIGN_RECEIPT)
        await writeFile(
            process.env.IARF_LEARNING_DESIGN_RECEIPT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open(workspace = false) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(
        workspace ? origin + '/network/courses/101/manage/learning?workspace=1' : origin,
    );
    await page.getByRole('button', { name: 'Save design', exact: true }).waitFor();
    return { page, errors };
}
const quizzes = (page) => page.getByRole('checkbox', { name: /Quizzes and tests/ });

async function settleRefresh(page, revision) {
    await page.waitForFunction(
        (expected) =>
            document.querySelector('[aria-label="Fixture course revision"]')?.textContent ===
            String(expected),
        revision,
    );
    // Observe the committed refresh after its passive hydration effects can paint.
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
}

test('learning edits participate in the real workspace publication and navigation guard', async () => {
    const { page, errors } = await open(true);
    try {
        await quizzes(page).check();
        // The dirty callback is an effect; observe its committed parent update.
        try {
            await page.waitForFunction(
                () =>
                    [...document.querySelectorAll('[role="status"]')].some((node) =>
                        node.textContent.includes('Unsaved changes'),
                    ),
                null,
                { timeout: 10_000 },
            );
        } catch (error) {
            if (error.name !== 'TimeoutError') throw error;
        }
        const status = await page.getByRole('status').textContent();
        receipts.push({ name: 'workspace_guard', status, errors });
        assert.match(status, /Unsaved changes/);
        await page.getByRole('button', { name: 'Publish', exact: true }).click();
        const block = await page.getByLabel('Publication block').textContent();
        await page.getByRole('link', { name: 'Close workspace' }).click();
        const confirmations = await page.evaluate(() => window.confirmations);
        const actual = await quizzes(page).isChecked();
        Object.assign(receipts.at(-1), { block, confirmations, actual });
        assert.match(block, /Save your changes.*before publishing/);
        assert.equal(confirmations, 1);
        assert.equal(actual, true);
        assert.match(page.url(), /\/manage\/learning/);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('clean learning draft adopts a refreshed profile', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Refresh profile' }).click();
        await settleRefresh(page, 94);
        const actual = await page.getByRole('radio', { name: /Progress only/ }).isChecked();
        receipts.push({ name: 'clean_refresh', actual, errors });
        assert.equal(actual, true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('dirty learning draft survives a profile refresh', async () => {
    const { page, errors } = await open();
    try {
        await quizzes(page).check();
        await page.getByRole('button', { name: 'Refresh profile' }).click();
        await settleRefresh(page, 94);
        const actual = await quizzes(page).isChecked();
        const dirty = await page.evaluate(() => window.dirty);
        receipts.push({ name: 'dirty_refresh', actual, dirty, errors });
        assert.equal(actual, true);
        assert.equal(dirty, true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('changed learning design requires explicit discard before rebasing a save', async () => {
    const { page, errors } = await open();
    try {
        await quizzes(page).check();
        await page.getByRole('button', { name: 'Refresh profile' }).click();
        await settleRefresh(page, 94);
        const blocked = await page
            .getByRole('button', { name: 'Save design', exact: true })
            .isDisabled();
        receipts.push({ name: 'explicit_rebase', blocked, errors });
        assert.equal(blocked, true);
        await page
            .getByRole('button', { name: 'Discard edits and load latest design', exact: true })
            .click();
        assert.equal(await quizzes(page).isChecked(), false);
        assert.equal(await page.getByRole('radio', { name: /Progress only/ }).isChecked(), true);
        assert.equal(await page.evaluate(() => window.dirty), false);
        await page.getByRole('button', { name: 'Save design', exact: true }).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const data = await page.evaluate(() => window.saves[0]);
        receipts.at(-1).data = data;
        assert.equal(data.payload.expected_config_revision, 8);
        assert.equal(data.payload.expected_revision, 94);
        assert.equal(data.payload.assignments_enabled, true);
        await page.getByRole('button', { name: 'Reject save' }).click();
        await page.getByRole('button', { name: 'Save design', exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('older save acknowledgement cannot replace a newer cached profile', async () => {
    const { page, errors } = await open();
    try {
        await quizzes(page).check();
        await page.getByRole('button', { name: 'Save design', exact: true }).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Receive newer profile' }).click();
        await settleRefresh(page, 95);
        await page.getByRole('button', { name: 'Complete save' }).click();
        await page.getByRole('button', { name: 'Save design', exact: true }).waitFor();
        await settleRefresh(page, 95);
        const actual = await page.getByRole('radio', { name: /Progress only/ }).isChecked();
        const assignments = await page
            .getByRole('checkbox', { name: /Assignments and file submissions/ })
            .isChecked();
        const dirty = await page.evaluate(() => window.dirty);
        receipts.push({ name: 'newer_cache', actual, assignments, dirty, errors });
        assert.equal(actual, true);
        assert.equal(assignments, true);
        assert.equal(dirty, false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('learning controls are inert while their captured save is pending', async () => {
    const { page, errors } = await open();
    try {
        await quizzes(page).check();
        await page.getByRole('button', { name: 'Save design', exact: true }).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        const inert = await quizzes(page).isDisabled();
        await page.getByRole('button', { name: 'Complete save' }).click();
        await page.getByRole('button', { name: 'Save design', exact: true }).waitFor();
        const data = await page.evaluate(() => ({
            saves: window.saves,
            revisions: window.revisions,
            gets: window.gets,
        }));
        receipts.push({ name: 'pending_save', inert, data, errors });
        assert.equal(inert, true);
        assert.equal(await quizzes(page).isChecked(), true);
        assert.equal(await quizzes(page).isDisabled(), false);
        assert.equal(data.saves.length, 1);
        assert.equal(data.saves[0].payload.expected_config_revision, 7);
        assert.equal(data.saves[0].payload.expected_revision, 91);
        assert.deepEqual(data.revisions, [92]);
        assert.equal(data.gets, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('rejected learning save preserves the draft and original revision', async () => {
    const { page, errors } = await open();
    try {
        await quizzes(page).check();
        await page.getByRole('button', { name: 'Save design', exact: true }).click();
        await page.getByRole('button', { name: 'Saving…', exact: true }).waitFor();
        await page.getByRole('button', { name: 'Reject save' }).click();
        await page.getByRole('button', { name: 'Save design', exact: true }).waitFor();
        const data = await page.evaluate(() => ({
            saves: window.saves,
            revisions: window.revisions,
            notices: window.notices,
            gets: window.gets,
        }));
        const actual = await quizzes(page).isChecked();
        receipts.push({ name: 'rejected_save', actual, data, errors });
        assert.equal(actual, true);
        assert.deepEqual(data.revisions, []);
        assert.equal(data.notices[0][0], 'error');
        assert.equal(data.gets, 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
