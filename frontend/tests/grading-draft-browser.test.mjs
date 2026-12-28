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
const sourceRoot = process.env.IARF_GRADING_SOURCE_ROOT || root;
let directory, server, browser, origin;
const receipts = [];
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-grading-draft-'));
    await build({
        stdin: {
            contents: `
 import React from 'react';import {createRoot} from 'react-dom/client';import {installUnsavedWorkGuard} from '@/shared/unsaved/unsavedWork';installUnsavedWorkGuard();
 import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
 import {BrowserRouter,Routes,Route} from 'react-router';
 import Editor from './src/features/lms/pages/CourseManagementWorkspace/modules/GradingModule.tsx';
 import Workspace from './src/features/lms/pages/CourseManagementWorkspace/index.tsx';
 const client=new QueryClient({defaultOptions:{queries:{retry:false}}});window.client=client;
 const passFail=location.search.includes('passfail');const rubric=location.search.includes('rubric');
 const make=(id)=>({id:id,attempt_number:id+40,attempt_revision:7,status:location.search.includes('graded')?'graded':'needs_grading',points_possible:10,points_earned:2,passed:location.search.includes('graded')?true:null,participant:{display_name:id===1?'Participant one':'Participant two'},attempt_snapshot:{assessment:{title:'Fixture assignment',assessment_type:'assignment',evaluation_mode:passFail?'pass_fail':'graded',items:[{item_uuid:'q1',item_type:'short_answer',prompt:'Explain your answer',points:10}]},rubric:rubric?[{item_uuid:'q1',criterion_uuid:'c1',label:'Reasoning',points:5,levels:[{level_uuid:'low',label:'Low',points:1},{level_uuid:'high',label:'High',points:5}]}]:[]},responses:location.search.includes('unmarked')?[{item_uuid:'q1',response:'Participant response',auto_points:0,manual_points:0,graded:false,points:null,grader_feedback:'Original feedback',grading_status:'ungraded'}]:[{item_uuid:'q1',response:'Participant response',auto_points:0,manual_points:2,graded:true,points:2,grader_feedback:'Original feedback',grading_status:'draft'}],rubric_scores:rubric?[{item_uuid:'q1',criterion_uuid:'c1',level_uuid:'low',points:1,feedback:'Original criterion'}]:[],artifacts:[]});
 window.attempts={1:make(1),2:make(2)};window.queueRequests=[];window.saves=[];window.finalizes=[];window.transitions=[];window.notices=[];window.gets=[];window.confirmations=[];window.confirmResult=false;window.failFinalize=true;
 const refresh=(rev)=>{const a=window.attempts[1];a.attempt_revision=rev;a.responses[0].grader_feedback='Server feedback';client.setQueryData(['lms-grading-attempt',101,1],structuredClone(a));};
 function App(){return <>
 <button onClick={()=>refresh(8)}>Refresh attempt fixture</button><button onClick={()=>refresh(9)}>Receive newer attempt fixture</button>
 <button onClick={()=>window.persistSave?.()}>Commit and hold draft fixture</button><button onClick={()=>window.resolveSave?.()}>Complete draft fixture</button><button onClick={()=>window.rejectSave?.()}>Reject draft fixture</button>
 <button onClick={()=>window.resolvePrompt?.('audit reason')}>Complete prompt fixture</button>
 {location.search.includes('workspace')?<BrowserRouter><Routes><Route path='/network/courses/:id/manage/*' element={<Workspace/>}/><Route path='/network/courses' element={<div>Closed fixture</div>}/></Routes></BrowserRouter>:<Editor course={{id:101,type:'course'}} onDirtyChange={d=>window.dirty=d}/>}
 </>};
 createRoot(document.getElementById('root')).render(<React.StrictMode><QueryClientProvider client={client}><App/></QueryClientProvider></React.StrictMode>);`,
            resolveDir: sourceRoot,
            sourcefile: 'grading-probe.tsx',
            loader: 'tsx',
        },
        bundle: true,
        jsx: 'automatic',
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(sourceRoot, 'src') },
        define: {
            'process.env.NODE_ENV': JSON.stringify(
                process.env.IARF_GRADING_REACT_MODE || 'production',
            ),
        },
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
                            p.endsWith('GradingModule')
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
                        resolveDir: root,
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
 export const getCourse=async()=>({id:101,slug:'101',title:'Fixture course',type:'course',content_revision:91,feature_flags:{learning_profiles:true,assessments:true},capabilities:{can_manage_course:true,can_manage_assessments:true,can_grade_assessments:true}});
 export const getLearningProfile=async()=>({progress_mode:'graded',quizzes_enabled:true});export const getLearningSummary=async()=>({modules:{grading:true},metrics:{awaiting_grading:2}});export const getAssessmentPlacements=async()=>({placements:[]});
 export const getGradingQueue=async(c,params={})=>{window.queueRequests.push(params);if(location.search.includes('queuefail')&&!window.queueFailedOnce){window.queueFailedOnce=true;throw Error('Queue offline')}const rows=Object.values(window.attempts).map(a=>({id:a.id,title:'Fixture assignment',assessment_type:'assignment',display_name:a.participant.display_name,status:a.status}));const extra=location.search.includes('inprogress')?[{id:3,title:'Fixture assignment',assessment_type:'assignment',display_name:'Participant three',status:'in_progress'}]:[];if(!location.search.includes('paged'))return {items:[...rows,...extra],next_cursor:null};const after=Number(params.cursor||0);const page=rows.filter(r=>r.id>after).slice(0,1);return {items:page,next_cursor:page.length&&rows.some(r=>r.id>page[0].id)?String(page[0].id):null};};
 export const getGradingAttempt=async(c,id)=>{window.gets.push(id);return structuredClone(window.attempts[id])};
 export const saveGradeDraft=(course,id,payload)=>{window.saves.push({course,id,payload:structuredClone(payload)});return new Promise((resolve,reject)=>{
 let acknowledgement;window.rejectSave=()=>reject(Error('Draft rejected'));
 window.persistSave=()=>{if(acknowledgement)return;const current=window.attempts[id];if(current.attempt_revision!==payload.expected_attempt_revision){reject(Error('Attempt revision conflict'));return;}const saved={...current,attempt_revision:current.attempt_revision+1,status:'needs_grading',passed:null,responses:current.responses.map(r=>{const g=payload.responses.find(x=>x.item_uuid===r.item_uuid);if(!g)return r;const next={...r,grader_feedback:g.feedback??r.grader_feedback};if('manual_points' in g){next.points=g.manual_points;next.graded=g.manual_points!==null;next.manual_points=g.manual_points??0;}return next;}),rubric_scores:payload.rubric_scores||current.rubric_scores};window.attempts[id]=saved;acknowledgement=structuredClone(saved)};window.resolveSave=()=>{window.persistSave();if(acknowledgement)resolve(structuredClone(acknowledgement))};
 })};
 export const finalizeGrade=async(course,id,revision,reason,passDecision)=>{window.finalizes.push({course,id,revision,reason,passDecision});if(window.failFinalize){window.failFinalize=false;if(location.search.includes('committederror'))window.attempts[id]={...window.attempts[id],attempt_revision:revision+1,status:'graded',passed:passDecision??true};throw Error('Finalization rejected after private draft commit');}const current=window.attempts[id];if(current.attempt_revision!==revision)throw Error('Attempt revision conflict');const saved={...current,attempt_revision:revision+1,status:'graded',passed:passDecision??true};window.attempts[id]=saved;return structuredClone(saved)};
 export const transitionGradingAttempt=async(course,id,transition,payload)=>{window.transitions.push({course,id,transition,payload});const current=window.attempts[id];const saved={...current,attempt_revision:current.attempt_revision+1,status:transition==='void'?'voided':transition==='return'?'returned':'reopened'};window.attempts[id]=saved;return structuredClone(saved)};`
                                : `export const confirmDialog=async props=>{window.confirmations.push(props);return window.confirmResult};export const promptDialog=props=>{window.prompt=props;return new Promise(resolve=>window.resolvePrompt=resolve)};export const toast={success:m=>window.notices.push(['success',m]),error:m=>window.notices.push(['error',m]),warning:m=>window.notices.push(['warning',m])};`,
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
                : '<!doctype html><html lang="en"><head><title>Grading draft fixture</title></head><body><div id="root"></div><script>' +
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
    if (process.env.IARF_GRADING_RECEIPT)
        await writeFile(process.env.IARF_GRADING_RECEIPT, JSON.stringify(receipts, null, 2) + '\n');
    if (directory) await rm(directory, { recursive: true, force: true });
});
const feedback = (p) => p.getByRole('textbox', { name: 'Feedback', exact: true });
const save = (p) => p.getByRole('button', { name: 'Save draft', exact: true });
const participant = (p, n) => p.getByRole('button', { name: new RegExp('Participant ' + n) });
async function open(mode = '') {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    await page.goto(
        mode === 'workspace'
            ? origin + '/network/courses/101/manage/grading?workspace=1'
            : origin + (mode ? '?' + mode : ''),
    );
    await participant(page, 'one').click();
    await feedback(page).waitFor();
    await settle(page);
    return { page, errors };
}
async function settle(p) {
    await p.evaluate(
        () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))),
    );
}
async function record(page, name, errors, extra = {}) {
    receipts.push({
        name,
        ...extra,
        saves: await page.evaluate(() => window.saves),
        finalizes: await page.evaluate(() => window.finalizes),
        transitions: await page.evaluate(() => window.transitions),
        errors,
    });
    assert.deepEqual(errors, []);
}
test('an unmarked written answer opens empty, Finalise names it and it is sent only once marked', async () => {
    const { page, errors } = await open('unmarked');
    try {
        const points = page.getByRole('spinbutton', { name: /^Manual points/ });
        const finalise = page.getByRole('button', { name: 'Finalise grade', exact: true });
        assert.equal(await points.inputValue(), '');
        assert.equal(await finalise.isDisabled(), true);
        await page.getByRole('button', { name: 'Question 1', exact: true }).click();
        assert.equal(await points.evaluate((element) => element === document.activeElement), true);
        await points.fill('4');
        await feedback(page).fill('Edited feedback');
        await settle(page);
        assert.equal(await finalise.isDisabled(), false);
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        assert.deepEqual(await page.evaluate(() => window.saves[0].payload.responses), [
            { item_uuid: 'q1', feedback: 'Edited feedback', manual_points: 4 },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a mark typed in the field is in the draft while the field keeps the focus, so Save sends it', async () => {
    const { page, errors } = await open('unmarked');
    try {
        const points = page.getByRole('spinbutton', { name: /^Manual points/ });
        const finalise = page.getByRole('button', { name: 'Finalise grade', exact: true });
        await page.getByRole('button', { name: 'Question 1', exact: true }).click();
        await points.pressSequentially('3');
        assert.equal(await points.evaluate((element) => element === document.activeElement), true);
        assert.equal(await finalise.isDisabled(), false);
        assert.equal(await save(page).isDisabled(), false);
        // A click from the script leaves the focus in the field, as a grader pressing Enter would.
        await save(page).evaluate((button) => button.click());
        await page.waitForFunction(() => window.saves.length === 1);
        const responses = await page.evaluate(() => window.saves[0].payload.responses);
        assert.equal(responses.find((response) => response.item_uuid === 'q1')?.manual_points, 3);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a cleared mark is sent as cleared, not as zero', async () => {
    const { page, errors } = await open();
    try {
        const points = page.getByRole('spinbutton', { name: /^Manual points/ });
        assert.equal(await points.inputValue(), '2');
        await points.fill('');
        await feedback(page).fill('Edited feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        assert.deepEqual(await page.evaluate(() => window.saves[0].payload.responses), [
            { item_uuid: 'q1', feedback: 'Edited feedback', manual_points: null },
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('saving a draft on a finalised attempt asks first and sends nothing unless confirmed', async () => {
    const { page, errors } = await open('graded');
    try {
        await page.evaluate(() => {
            window.confirmResult = false;
        });
        await save(page).click();
        await page.waitForFunction(() => window.confirmations.length === 1);
        await settle(page);
        assert.deepEqual(await page.evaluate(() => window.saves), []);
        await page.evaluate(() => {
            window.confirmResult = true;
        });
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        assert.match(
            await page.evaluate(() => window.confirmations[0].message),
            /withdraws the result until you finalise again/,
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a return asks for a message to the participant and sends it as the learner note', async () => {
    const { page, errors } = await open('graded');
    try {
        await page.getByRole('button', { name: 'Return to participant', exact: true }).click();
        await page.waitForFunction(() => !!window.resolvePrompt);
        assert.equal(
            await page.evaluate(() => window.prompt.inputLabel),
            'Message to the participant',
        );
        await page.evaluate(() => window.resolvePrompt('Good structure. Add a source.'));
        await page.waitForFunction(() => window.transitions.length === 1);
        assert.equal(
            await page.evaluate(() => window.transitions[0].payload.learner_note),
            'Good structure. Add a source.',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('work that nobody has marked yet can be reopened as well', async () => {
    const { page, errors } = await open('waiting');
    try {
        await page.getByRole('button', { name: 'Reopen', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('textbox', { name: 'Audit reason' }).fill('Handed in too early');
        await dialog.getByRole('button', { name: 'Reopen attempt', exact: true }).click();
        await page.waitForFunction(() => window.transitions.length === 1);
        assert.equal(await page.evaluate(() => window.transitions[0].transition), 'reopen');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a reopening carries a message to the participant and an optional new deadline', async () => {
    const { page, errors } = await open('graded');
    try {
        await page.getByRole('button', { name: 'Reopen', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('textbox', { name: 'Audit reason' }).fill('Needs a second look');
        await dialog
            .getByRole('textbox', { name: 'Message to the participant' })
            .fill('Please add an example.');
        await dialog.locator('input[type="datetime-local"]').fill('2099-01-15T09:30');
        await dialog.getByRole('button', { name: 'Reopen attempt', exact: true }).click();
        await page.waitForFunction(() => window.transitions.length === 1);
        const payload = await page.evaluate(() => window.transitions[0].payload);
        assert.equal(payload.reason, 'Needs a second look');
        assert.equal(payload.learner_note, 'Please add an example.');
        assert.equal(
            payload.deadline_at,
            await page.evaluate(() => new Date('2099-01-15T09:30').toISOString()),
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the grading queue leaves out attempts still in progress, which no grader can mark', async () => {
    const { page, errors } = await open('inprogress');
    try {
        await participant(page, 'one').waitFor();
        assert.equal(await page.getByRole('button', { name: /Participant three/ }).count(), 0);
        assert.equal(await participant(page, 'two').count(), 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the grading queue loads further pages on request and says how many attempts it shows', async () => {
    const { page, errors } = await open('paged');
    try {
        assert.equal(await page.getByRole('button', { name: /Participant two/ }).count(), 0);
        assert.equal(await page.getByText('Showing 1 attempt', { exact: true }).count(), 1);
        await page.getByRole('button', { name: 'Load more', exact: true }).click();
        await page.getByRole('button', { name: /Participant two/ }).waitFor();
        assert.equal(await page.getByText('Showing 2 attempts', { exact: true }).count(), 1);
        assert.equal(await page.getByRole('button', { name: 'Load more', exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a grading queue that fails to load says so and offers Try again, never Queue is clear', async () => {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    try {
        await page.goto(origin + '?queuefail');
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(await page.getByText('Queue is clear', { exact: true }).count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await participant(page, 'one').waitFor();
        assert.equal(await page.getByText('Queue is clear', { exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the heading counts the participant’s attempts and does not show the record number', async () => {
    const { page } = await open();
    try {
        assert.equal(await page.getByText('assignment · attempt 41', { exact: true }).count(), 1);
    } finally {
        await page.close();
    }
});

test('clean grading follows an attempt refresh', async () => {
    const { page, errors } = await open();
    try {
        await page.getByRole('button', { name: 'Refresh attempt fixture', exact: true }).click();
        await settle(page);
        const value = await feedback(page).inputValue();
        await record(page, 'clean_refresh', errors, { value });
        assert.equal(value, 'Server feedback');
    } finally {
        await page.close();
    }
});
test('dirty grading retains values and original revision until explicit rebase', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await page.getByRole('button', { name: 'Refresh attempt fixture', exact: true }).click();
        await settle(page);
        const value = await feedback(page).inputValue();
        const blocked = await save(page).isDisabled();
        await record(page, 'dirty_refresh', errors, { value, blocked });
        assert.equal(value, 'Edited feedback');
        assert.equal(blocked, true);
        await page
            .getByRole('button', { name: 'Discard edits and load latest attempt', exact: true })
            .click();
        assert.equal(await feedback(page).inputValue(), 'Server feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        assert.equal(
            await page.evaluate(() => window.saves[0].payload.expected_attempt_revision),
            8,
        );
    } finally {
        await page.close();
    }
});
test('private save locks feedback, queue and other commands until acknowledgement', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        const input = await feedback(page).isDisabled();
        const queue = await participant(page, 'two').isDisabled();
        const transition = await page
            .getByRole('button', { name: 'Void', exact: true })
            .isDisabled();
        await record(page, 'pending_save', errors, { input, queue, transition });
        assert.equal(input, true);
        assert.equal(queue, true);
        assert.equal(transition, true);
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await save(page).waitFor();
        assert.equal(await feedback(page).inputValue(), 'Edited feedback');
    } finally {
        await page.close();
    }
});
test('rejected grading draft retains edits', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page.getByRole('button', { name: 'Reject draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.notices.some((n) => n[0] === 'error'));
        await settle(page);
        const value = await feedback(page).inputValue();
        await record(page, 'rejected_save', errors, { value });
        assert.equal(value, 'Edited feedback');
    } finally {
        await page.close();
    }
});
test('private pass/fail draft preserves the unfinalized decision and sends no numeric grade', async () => {
    const { page, errors } = await open('passfail');
    try {
        await page.getByRole('radio', { name: /^Pass/ }).click();
        await feedback(page).fill('Edited feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await save(page).waitFor();
        await settle(page);
        const selected = await page
            .getByRole('radio', { name: /^Pass/ })
            .getAttribute('aria-checked');
        await record(page, 'private_pass_decision', errors, { selected });
        assert.equal(selected, 'true');
        assert.equal(
            await page.evaluate(() => window.saves[0].payload.responses[0].manual_points),
            0,
        );
        assert.equal(
            await page.evaluate(() => Object.hasOwn(window.saves[0].payload, 'rubric_scores')),
            false,
        );
        assert.equal(await page.getByRole('spinbutton').count(), 0);
    } finally {
        await page.close();
    }
});
test('failed finalization retains the committed draft revision for retry', async () => {
    const { page, errors } = await open('passfail');
    try {
        await page.getByRole('radio', { name: /^Pass/ }).click();
        await feedback(page).fill('Edited feedback');
        const finalize = page.getByRole('button', { name: 'Finalise result', exact: true });
        await finalize.click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.notices.some((n) => n[0] === 'error'));
        await settle(page);
        await finalize.click();
        await page.waitForFunction(() => window.saves.length === 2);
        await record(page, 'partial_finalization', errors, {
            cacheRevision: await page.evaluate(
                () => window.client.getQueryData(['lms-grading-attempt', 101, 1]).attempt_revision,
            ),
        });
        assert.equal(
            await page.evaluate(() => window.saves[1].payload.expected_attempt_revision),
            8,
        );
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.finalizes.length === 2);
        await settle(page);
        assert.equal(await page.evaluate(() => window.finalizes[1].revision), 9);
    } finally {
        await page.close();
    }
});
test('dirty attempt switching asks and cancel keeps the current draft', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await participant(page, 'two').click();
        await settle(page);
        const value = await feedback(page).inputValue();
        const confirmations = await page.evaluate(() => window.confirmations.length);
        await record(page, 'switch_cancel', errors, { value, confirmations });
        assert.equal(value, 'Edited feedback');
        assert.equal(confirmations, 1);
    } finally {
        await page.close();
    }
});
test('transition prompt locks selection and uses its captured attempt revision', async () => {
    const { page, errors } = await open('graded');
    try {
        await page.getByRole('button', { name: 'Return to participant', exact: true }).click();
        await page.waitForFunction(() => !!window.resolvePrompt);
        const blocked = await participant(page, 'two').isDisabled();
        if (!blocked) await participant(page, 'two').click();
        await page.getByRole('button', { name: 'Complete prompt fixture', exact: true }).click();
        await page.waitForFunction(() => window.transitions.length === 1);
        await record(page, 'prompt_identity', errors, { blocked });
        assert.equal(blocked, true);
        assert.equal(await page.evaluate(() => window.transitions[0].id), 1);
        assert.equal(
            await page.evaluate(() => window.transitions[0].payload.expected_attempt_revision),
            7,
        );
    } finally {
        await page.close();
    }
});
test('rubric draft values survive an attempt refresh', async () => {
    const { page, errors } = await open('rubric');
    try {
        await page.getByRole('radio', { name: /High/ }).click();
        await page
            .getByRole('textbox', { name: 'Criterion feedback', exact: true })
            .fill('Edited criterion');
        await page.getByRole('button', { name: 'Refresh attempt fixture', exact: true }).click();
        await settle(page);
        const selected = await page
            .getByRole('radio', { name: /High/ })
            .getAttribute('aria-checked');
        const value = await page
            .getByRole('textbox', { name: 'Criterion feedback', exact: true })
            .inputValue();
        await record(page, 'rubric_refresh', errors, { selected, value });
        assert.equal(selected, 'true');
        assert.equal(value, 'Edited criterion');
    } finally {
        await page.close();
    }
});
test('workspace leave guard includes unsaved grading', async () => {
    const { page, errors } = await open('workspace');
    try {
        await feedback(page).fill('Edited feedback');
        await page.getByRole('link', { name: 'Close workspace', exact: true }).click();
        await settle(page);
        const confirmations = await page.evaluate(() => window.confirmations.length);
        await record(page, 'workspace_guard', errors, {
            confirmations,
            path: new URL(page.url()).pathname,
        });
        assert.equal(confirmations, 1);
        assert.equal(new URL(page.url()).pathname, '/network/courses/101/manage/grading');
    } finally {
        await page.close();
    }
});

test('older save acknowledgement cannot replace a newer cached attempt', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page
            .getByRole('button', { name: 'Commit and hold draft fixture', exact: true })
            .click();
        await page
            .getByRole('button', { name: 'Receive newer attempt fixture', exact: true })
            .click();
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.notices.some((n) => n[0] === 'success'));
        await settle(page);
        const revision = await page.evaluate(
            () => window.client.getQueryData(['lms-grading-attempt', 101, 1]).attempt_revision,
        );
        const value = await feedback(page).inputValue();
        await record(page, 'newer_cache', errors, { revision, value });
        assert.equal(revision, 9);
        assert.equal(value, 'Server feedback');
    } finally {
        await page.close();
    }
});

test('private points grading acknowledges cleanly despite a previously passed result', async () => {
    const { page, errors } = await open('graded');
    try {
        await feedback(page).fill('Edited feedback');
        await page.evaluate(() => {
            window.confirmResult = true;
        });
        await save(page).click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.notices.some((n) => n[0] === 'success'));
        await settle(page);
        const dirty = await page.evaluate(() => window.dirty);
        await record(page, 'points_acknowledgement', errors, { dirty });
        assert.equal(dirty, false);
    } finally {
        await page.close();
    }
});
test('explicitly confirmed discard changes the selected attempt and resets its draft', async () => {
    const { page, errors } = await open();
    try {
        await feedback(page).fill('Edited feedback');
        await page.evaluate(() => (window.confirmResult = true));
        await participant(page, 'two').click();
        await page.waitForFunction(() => window.gets.includes(2));
        await settle(page);
        const value = await feedback(page).inputValue();
        const confirmations = await page.evaluate(() => window.confirmations.length);
        await record(page, 'switch_confirmed', errors, {
            value,
            confirmations,
            dirty: await page.evaluate(() => window.dirty),
        });
        assert.equal(value, 'Original feedback');
        assert.equal(confirmations, 1);
        assert.equal(await page.evaluate(() => window.dirty), false);
    } finally {
        await page.close();
    }
});
test('a failed response after finalized persistence observes the newer result before another write', async () => {
    const { page, errors } = await open('passfail&committederror');
    try {
        await page.getByRole('radio', { name: /^Pass/ }).click();
        await feedback(page).fill('Edited feedback');
        await page.getByRole('button', { name: 'Finalise result', exact: true }).click();
        await page.waitForFunction(() => window.saves.length === 1);
        await page.getByRole('button', { name: 'Complete draft fixture', exact: true }).click();
        await page.waitForFunction(() => window.gets.length === 2);
        await settle(page);
        const blocked = await page
            .getByRole('button', { name: 'Finalise result', exact: true })
            .isDisabled();
        const revision = await page.evaluate(
            () => window.client.getQueryData(['lms-grading-attempt', 101, 1]).attempt_revision,
        );
        await record(page, 'committed_error_refetch', errors, { blocked, revision });
        assert.equal(blocked, true);
        assert.equal(revision, 9);
        await page
            .getByRole('button', { name: 'Discard edits and load latest attempt', exact: true })
            .click();
        await page.waitForFunction(() => window.dirty === false);
        assert.equal(await page.evaluate(() => window.dirty), false);
        assert.equal(
            await page.getByRole('radio', { name: /^Pass/ }).getAttribute('aria-checked'),
            'true',
        );
        assert.equal(
            await page
                .getByRole('button', { name: 'Return to participant', exact: true })
                .isDisabled(),
            false,
        );
    } finally {
        await page.close();
    }
});
