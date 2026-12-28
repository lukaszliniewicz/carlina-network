// A member reports something, and somebody who looks after a group or the site decides about it.
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const POST = {
    id: 51,
    kind: 'activity',
    object_id: 900,
    type: 'post',
    state: 'open',
    words: 'Buy my watches.\n<b>Cheap</b>',
    context: 'Introductions',
    changed: true,
    link: '/network/groups/readers/discussion/900',
    file: '',
    group: { id: 4, name: 'Readers', slug: 'readers' },
    author: { id: 31, name: 'Anna Nowak', slug: 'anna', avatar: '' },
    can_remove: true,
    reports: [
        {
            id: 51,
            reason: 'spam',
            note: 'The third one today',
            at: '2026-12-27T09:00:00+00:00',
            reporter: { id: 44, name: 'Carol', slug: 'carol' },
        },
        {
            id: 58,
            reason: 'other',
            note: 'Not again',
            at: '2026-12-27T10:00:00+00:00',
            reporter: null,
        },
    ],
    first_at: '2026-12-27T09:00:00+00:00',
    closed_by: null,
    closed_at: null,
};
const MEMBER = {
    ...POST,
    id: 52,
    kind: 'member',
    object_id: 31,
    type: 'member',
    words: '',
    context: '',
    changed: false,
    link: '/network/members/anna',
    group: null,
    can_remove: false,
    reports: [{ ...POST.reports[0], reason: 'danger' }],
};
let browser;
let script;

const stand = {
    client: `
const ask=(method)=>async(url,body)=>{window.asked.push([method,url,method==='get'?body?.params:body]);const said=await window.answer(method,url,body);
  if(said?.refused)throw Object.assign(new Error('refused'),{isAxiosError:true,response:{status:said.refused,data:{code:said.code,message:said.message}}});
  return{data:structuredClone(said)}};
export const silentRequestConfig=()=>({});export const getApiFailure=()=>({kind:'server'});
export default{get:ask('get'),post:ask('post')};`,
    feedback: `export const toast=Object.fromEntries(['success','warning','error','info'].map(k=>[k,(m)=>window.said.push(k+': '+m)]));
export const confirmDialog=async(o)=>{window.questions.push(o.title);return window.sure};`,
};

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';import{MemoryRouter}from'react-router';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import useReport,{mayReport}from'./src/features/reports/useReport';
import ReportsPage from'./src/features/reports/ReportsPage';
import{sidebarMenu}from'./src/shared/components/sidebar/menu';
window.menu=(settings,reports)=>sidebarMenu({settings,hasGroups:true,reports}).flat().map((entry)=>[entry.key,entry.count]).filter(([key])=>['admin','sign-ups','reports'].includes(key));
function Start(){const{startReport,reportDialog}=useReport(window.target);return<>{mayReport(window.author)&&<button onClick={startReport}>Report</button>}{reportDialog}</>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
<MemoryRouter>{window.target?<Start/>:<ReportsPage/>}</MemoryRouter></QueryClientProvider>);window.ready=true;`,
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        format: 'esm',
        outdir: 'out',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(bundler) {
                    const swap = (filter, name) =>
                        bundler.onResolve({ filter }, () => ({ path: name, namespace: 'stand' }));
                    swap(/^(\.\/client|@\/api\/client)$/, 'client');
                    swap(/^@\/shared\/feedback$/, 'feedback');
                    bundler.onLoad({ filter: /.*/, namespace: 'stand' }, (args) => ({
                        contents: stand[args.path],
                        loader: 'js',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    script = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

async function open({
    target = null,
    author = 31,
    items = [],
    decision = {},
    report = { success: true },
    admin = true,
    sure = true,
    totalPages = 1,
} = {}) {
    const page = await browser.newPage({ viewport: { width: 390, height: 800 }, locale: 'en-GB' });
    await page.setContent(
        `<html lang="en-GB"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}
window.asked=[];window.said=[];window.questions=[];window.sure=${sure};window.target=${JSON.stringify(target)};window.author=${author};
window.items=${JSON.stringify(items)};window.decision=${JSON.stringify(decision)};window.reportAnswer=${JSON.stringify(report)};
window.answer=(method,url,body)=>{
  if(url==='iarf/v1/reports'&&method==='post')return window.reportAnswer;
  if(url.endsWith('/decision')){if(!window.decision.refused)window.items=window.items.filter((item)=>!url.includes('/'+item.id+'/'));return{success:true,email_sent:true,...window.decision}}
  const closed=body.params.state==='closed';const items=window.items.filter((item)=>(item.state!=='open')===closed);
  return{items,total:items.length,page:body.params.page,per_page:20,total_pages:${totalPages},open_count:window.items.filter((item)=>item.state==='open').length}};
window.IARF_Settings={app_root:'/network',user_id:8,approval_status:'approved',is_site_admin:${admin},localeContext:{htmlLang:'en-GB'}}</script></html>`,
    );
    await page.addScriptTag({ type: 'module', content: script });
    await page.waitForFunction(() => window.ready);
    const read = (name) => page.evaluate((key) => window[key], name);
    return {
        page,
        read,
        sent: async () => (await read('asked')).filter(([verb]) => verb !== 'get'),
        dialog: page.getByRole('dialog'),
    };
}

test('a report needs a reason, says who reads it, and is sent once', async () => {
    const { page, read, sent, dialog } = await open({
        target: { type: 'reply', id: 77, inGroup: true },
    });
    await page.getByRole('button', { name: 'Report' }).click();
    await dialog.getByRole('heading', { name: 'Report this reply' }).waitFor();
    assert.match(await dialog.innerText(), /people who run this group/);
    assert.match(await dialog.innerText(), /Only the administrators see that it came from you/);
    const send = dialog.getByRole('button', { name: 'Send report' });
    assert.equal(await send.isDisabled(), true);
    await dialog.getByLabel('Advertising or spam').check();
    await dialog.getByLabel('Anything we should know (optional)').fill('  Again  ');
    await send.click();
    await page.waitForFunction(() => window.said.length > 0);
    assert.deepEqual(await sent(), [
        ['post', 'iarf/v1/reports', { kind: 'activity', id: 77, reason: 'spam', note: 'Again' }],
    ]);
    assert.deepEqual(await read('said'), ['success: Thank you. Your report has been sent.']);
    assert.equal(await dialog.count(), 0);
});

test('danger points to the emergency services, and something else has to be explained', async () => {
    const { page, dialog } = await open({ target: { type: 'message', id: 5 } });
    await page.getByRole('button', { name: 'Report' }).click();
    await dialog.getByLabel('Somebody may be in danger').check();
    assert.match(await dialog.getByRole('status').innerText(), /emergency services first/);
    assert.match(await dialog.innerText(), /a copy of this one message/);
    await dialog.getByLabel('Something else').check();
    assert.equal(await dialog.getByRole('status').count(), 0);
    const send = dialog.getByRole('button', { name: 'Send report' });
    assert.equal(await send.isDisabled(), true);
    await dialog.getByLabel('Please say what is wrong').fill('He asks for money');
    assert.equal(await send.isDisabled(), false);
});

test('a report that fails keeps what was written', async () => {
    const { page, dialog } = await open({
        target: { type: 'member', id: 31 },
        report: { refused: 429, code: 'rate_limited', message: 'Too many reports.' },
    });
    await page.getByRole('button', { name: 'Report' }).click();
    await dialog.getByLabel('Harassment or abuse').check();
    await dialog.getByLabel('Anything we should know (optional)').fill('For weeks');
    await dialog.getByRole('button', { name: 'Send report' }).click();
    assert.match(await dialog.getByRole('alert').innerText(), /Too many reports/);
    assert.equal(
        await dialog.getByLabel('Anything we should know (optional)').inputValue(),
        'For weeks',
    );
});

test('nobody is offered to report themselves', async () => {
    const { page } = await open({ target: { type: 'post', id: 1 }, author: 8 });
    assert.equal(await page.getByRole('button', { name: 'Report' }).count(), 0);
});

test('a case shows the words as text, every report, and where it was', async () => {
    const { page } = await open({ items: [POST, MEMBER] });
    const first = page.getByRole('listitem').filter({ hasText: 'Post by Anna Nowak' }).first();
    const text = await first.innerText();
    assert.match(text, /Readers · Introductions/);
    assert.match(text, /<b>Cheap<\/b>/, 'markup is shown, never run');
    assert.match(text, /changed it since it was reported/);
    assert.match(text, /Advertising or spam\s+The third one today\s+Reported by Carol on/);
    assert.match(text, /Something else\s+Not again\s+Reported on/);
    assert.equal(
        await first.getByRole('link', { name: 'See it in place' }).getAttribute('href'),
        POST.link,
    );
    assert.equal(
        await first.getByRole('link', { name: 'Open the account' }).getAttribute('href'),
        '/network/admin/users?account=31',
    );
    assert.equal(await page.getByRole('button', { name: /^Remove this/ }).count(), 1);
    assert.equal(await page.getByRole('button', { name: 'Close the report' }).count(), 1);
});

test('removing tells the author why, unless the box is cleared', async () => {
    const { page, read, sent, dialog } = await open({ items: [POST] });
    await page.getByRole('button', { name: 'Remove this post' }).click();
    const remove = dialog.getByRole('button', { name: 'Remove', exact: true });
    assert.equal(await remove.isDisabled(), true, 'the author is owed a reason');
    await dialog.getByLabel('Why it was removed').fill('Advertising is not allowed here.');
    await remove.click();
    await page.getByText('Nothing is waiting for you.').waitFor();
    assert.deepEqual(await sent(), [
        [
            'post',
            'iarf/v1/reports/51/decision',
            {
                decision: 'remove',
                latest: 58,
                notify: true,
                message: 'Advertising is not allowed here.',
            },
        ],
    ]);
    assert.deepEqual(await read('said'), ['success: Removed.']);

    const quiet = await open({ items: [POST] });
    await quiet.page.getByRole('button', { name: 'Remove this post' }).click();
    await quiet.dialog.getByLabel('Why it was removed').fill('Half a thought');
    await quiet.dialog.getByLabel('Tell the author by e-mail').uncheck();
    await quiet.dialog.getByRole('button', { name: 'Remove', exact: true }).click();
    await quiet.page.getByText('Nothing is waiting for you.').waitFor();
    assert.deepEqual((await quiet.sent())[0][2], {
        decision: 'remove',
        latest: 58,
        notify: false,
        message: '',
    });
});

test('a case that changed meanwhile says so on the page and keeps the message', async () => {
    const { page, dialog, read } = await open({
        items: [POST],
        decision: { refused: 409, code: 'report_changed', message: 'Read the new report.' },
    });
    await page.getByRole('button', { name: 'Remove this post' }).click();
    await dialog.getByLabel('Why it was removed').fill('Advertising');
    await dialog.getByRole('button', { name: 'Remove', exact: true }).click();
    await dialog.waitFor({ state: 'detached' });
    assert.deepEqual(await read('said'), ['error: Read the new report.']);
    await page.getByRole('button', { name: 'Remove this post' }).click();
    assert.equal(await dialog.getByLabel('Why it was removed').inputValue(), 'Advertising');
});

test('a removal that failed can be tried again in the same dialog', async () => {
    const { page, dialog } = await open({
        items: [POST],
        decision: { refused: 500, code: 'report_remove_failed', message: 'Nothing was changed.' },
    });
    await page.getByRole('button', { name: 'Remove this post' }).click();
    await dialog.getByLabel('Why it was removed').fill('Advertising');
    await dialog.getByRole('button', { name: 'Remove', exact: true }).click();
    assert.match(await dialog.getByRole('alert').innerText(), /Nothing was changed/);
    assert.equal(await dialog.getByLabel('Why it was removed').inputValue(), 'Advertising');
});

test('the file of a reported message opens beside the case', async () => {
    const message = { kind: 'message', type: 'message', words: '', link: '', group: null };
    const { page } = await open({
        items: [{ ...POST, ...message, context: 'Photo.jpg', file: 'https://example.test/file' }],
    });
    await page.getByText('Photo.jpg', { exact: true }).waitFor();
    const file = page.getByRole('link', { name: 'Open the file' });
    assert.equal(await file.getAttribute('href'), 'https://example.test/file');
    assert.equal(await file.getAttribute('target'), '_blank');
});

test('leaving something as it is asks first', async () => {
    const unsure = await open({ items: [POST], sure: false });
    await unsure.page.getByRole('button', { name: 'Leave it' }).click();
    await unsure.page.waitForFunction(() => window.questions.length > 0);
    assert.deepEqual(await unsure.sent(), []);
    const { page, sent } = await open({ items: [POST] });
    await page.getByRole('button', { name: 'Leave it' }).click();
    await page.getByText('Nothing is waiting for you.').waitFor();
    assert.deepEqual((await sent())[0][2], {
        decision: 'dismiss',
        latest: 58,
        notify: false,
        message: '',
    });
});

test('the people who run a group get no way into the account', async () => {
    const { page } = await open({ items: [POST], admin: false });
    await page.getByText('Post by Anna Nowak').waitFor();
    assert.equal(await page.getByRole('link', { name: 'Open the account' }).count(), 0);
    assert.match(await page.locator('header').first().innerText(), /in the groups you look after/);
});

test('closed reports say what became of them and offer no decision', async () => {
    const closed = {
        closed_at: '2026-12-27T11:00:00+00:00',
        closed_by: { id: 8, name: 'Site Owner' },
    };
    const { page } = await open({
        items: [
            { ...POST, state: 'removed', ...closed },
            { ...POST, id: 60, state: 'dismissed', ...closed, author: null },
            { ...POST, id: 61, state: 'gone', closed_by: null, closed_at: closed.closed_at },
        ],
    });
    await page.getByRole('button', { name: 'Closed' }).click();
    await page.getByText(/^Removed by Site Owner on/).waitFor();
    await page.getByText(/^Left as it is by Site Owner on/).waitFor();
    await page.getByText(/^No longer there since/).waitFor();
    await page.getByText('Post by a former member').waitFor();
    assert.equal(await page.getByRole('button', { name: /Remove|Leave it/ }).count(), 0);
});

test('the menu offers the reports to those who handle them', async () => {
    const { page } = await open({ items: [] });
    const menu = (settings, reports) =>
        page.evaluate(([one, two]) => window.menu(one, two), [settings, reports]);
    const handles = { actions: { handle_reports: { allowed: true } } };
    assert.deepEqual(await menu({ is_site_admin: true, capabilities: handles }, 0), [
        ['admin', undefined],
        ['reports', 0],
    ]);
    assert.deepEqual(await menu({ capabilities: handles }, 2), [['reports', 2]]);
    assert.deepEqual(await menu({ capabilities: handles }, 0), [], 'nothing open, nothing shown');
    assert.deepEqual(await menu({ capabilities: { actions: {} } }, 2), []);
    assert.deepEqual(
        await menu({ capabilities: { actions: { review_sign_ups: { allowed: true } } } }, 0),
        [['sign-ups', undefined]],
    );
});
