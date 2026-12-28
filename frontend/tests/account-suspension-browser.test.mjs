// An administrator suspends an account and gives it back.
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const PERSON = {
    id: 31,
    name: 'Anna Nowak',
    login: 'anna',
    slug: 'anna',
    email: 'anna@example.test',
    registered: '2026-10-20 09:00:00',
    approval_status: 'approved',
    can_suspend: true,
    sole_admin_groups: ['Readers', 'Polish translators'],
    suspension: null,
    xprofile_groups: [],
};
const SUSPENSION = {
    at: '2026-12-26 23:30:00',
    by: 8,
    by_name: 'Site Owner',
    reason: 'Sent advertising to forty members.\nAsked twice to stop.',
    hide_posts: true,
};
let browser;
let script;

const stand = {
    client: `
const ask=(method)=>async(url,body)=>{window.asked.push([method,url,method==='get'?body?.params:body]);const said=await window.answer(method,url,body);
  if(said?.refused)throw Object.assign(new Error('refused'),{isAxiosError:true,response:{status:said.refused,data:{code:said.code,message:said.message}}});
  return{data:structuredClone(said)}};
export const silentRequestConfig=()=>({});export const getApiFailure=()=>({kind:'server'});
export default{get:ask('get'),post:ask('post'),put:ask('put'),delete:ask('delete')};`,
    feedback: `export const toast=Object.fromEntries(['success','warning','error','info'].map(k=>[k,(m)=>window.said.push(k+': '+m)]));
export const confirmDialog=async(o)=>{window.questions.push(o.title);return window.sure};`,
};

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
window.refetch=(key)=>client.invalidateQueries({queryKey:[key]});import{MemoryRouter}from'react-router';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import AdminUsers from'./src/features/directory/pages/AdminUsers';
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}>
<MemoryRouter initialEntries={[window.address]}><AdminUsers/></MemoryRouter></QueryClientProvider>);`,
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

/** The server: one account, whose state the two routes change. */
async function open({ person = {}, suspend = {}, sure = true, address = '?account=31' } = {}) {
    const page = await browser.newPage({ viewport: { width: 390, height: 800 }, locale: 'en-GB' });
    await page.setContent(
        `<html lang="en-GB"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}
window.asked=[];window.said=[];window.questions=[];window.sure=${sure};
window.address='/admin/users${address}';window.newer=[];
window.person=${JSON.stringify({ ...PERSON, ...person })};window.suspendAnswer=${JSON.stringify(suspend)};
window.answer=(method,url,body)=>{
  if(url.endsWith('/suspend')){if(window.suspendAnswer.refused)return window.suspendAnswer;
    Object.assign(window.person,{approval_status:'suspended',can_suspend:false,suspension:{...${JSON.stringify(SUSPENSION)},reason:body.reason,hide_posts:body.hide_posts}});
    return{success:true,email_sent:true,suspension:window.person.suspension,...window.suspendAnswer}}
  if(url.endsWith('/restore')){Object.assign(window.person,{approval_status:'approved',can_suspend:true,suspension:null});return{success:true}}
  if(url==='iarf/v1/admin/users')return{users:[...window.newer,window.person],total:1,page:1,per_page:20,total_pages:1};
  return window.personAnswer||window.person};
window.IARF_Settings={app_root:'/network',user_id:8,localeContext:{htmlLang:'en-GB'}}</script></html>`,
    );
    await page.addScriptTag({ type: 'module', content: script });
    await page.getByRole('heading', { name: 'Anna Nowak' }).waitFor();
    const read = (name) => page.evaluate((key) => window[key], name);
    return {
        page,
        read,
        sent: async () => (await read('asked')).filter(([verb]) => verb !== 'get'),
        startSuspending: () => page.getByRole('button', { name: 'Suspend account' }).click(),
        dialog: page.getByRole('dialog'),
    };
}

test('suspending asks for a reason, says what follows, and shows the suspension afterwards', async () => {
    const { page, read, sent, startSuspending, dialog } = await open();
    await startSuspending();
    assert.match(await dialog.innerText(), /Suspend Anna Nowak\?/);
    assert.match(
        await dialog.innerText(),
        /Nobody else administers Readers and Polish translators\./,
    );
    const submit = dialog.getByRole('button', { name: 'Suspend account' });
    assert.equal(await submit.isDisabled(), true, 'a reason is needed');
    await dialog.getByLabel('Reason', { exact: true }).fill('  ab  ');
    assert.equal(await submit.isDisabled(), true, 'three characters at least, spaces aside');
    await dialog.getByLabel('Reason', { exact: true }).fill(' Sent advertising. ');
    assert.equal(await dialog.getByLabel('Send them an e-mail with this reason').isChecked(), true);
    assert.equal(await dialog.getByLabel('Hide their posts and replies').isChecked(), false);
    await submit.click();
    await page.getByRole('region', { name: 'Suspension' }).waitFor();
    assert.deepEqual(await sent(), [
        [
            'post',
            'iarf/v1/admin/users/31/suspend',
            { reason: 'Sent advertising.', notify: true, hide_posts: false },
        ],
    ]);
    assert.equal(await dialog.count(), 0);
    const notice = await page.getByRole('region', { name: 'Suspension' }).innerText();
    assert.match(notice, /by Site Owner/);
    assert.match(notice, /Sent advertising\./);
    assert.match(notice, /posts and replies stay visible/);
    assert.equal(await page.getByRole('button', { name: 'Suspend account' }).count(), 0);
    assert.deepEqual(await read('said'), ['success: Account suspended.']);
});

test('both choices are sent as they were made', async () => {
    const { page, sent, startSuspending, dialog } = await open();
    await startSuspending();
    await dialog.getByLabel('Reason', { exact: true }).fill('Taken over');
    await dialog.getByLabel('Send them an e-mail with this reason').uncheck();
    await dialog.getByLabel('Hide their posts and replies').check();
    await dialog.getByRole('button', { name: 'Suspend account' }).click();
    await page.getByText('Their posts and replies are hidden.').waitFor();
    assert.deepEqual((await sent())[0][2], {
        reason: 'Taken over',
        notify: false,
        hide_posts: true,
    });
});

test('a refusal is shown in the dialog and the reason is kept', async () => {
    const { startSuspending, dialog, page } = await open({
        suspend: {
            refused: 409,
            code: 'suspension_state_conflict',
            message: 'Another administrator has changed this account.',
        },
    });
    await startSuspending();
    await dialog.getByLabel('Reason', { exact: true }).fill('A long and careful reason');
    await dialog.getByRole('button', { name: 'Suspend account' }).click();
    await dialog.getByRole('alert').waitFor();
    assert.match(await dialog.getByRole('alert').innerText(), /Another administrator has changed/);
    assert.equal(
        await dialog.getByLabel('Reason', { exact: true }).inputValue(),
        'A long and careful reason',
    );
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await page.getByRole('button', { name: 'Suspend account' }).click();
    assert.equal(await dialog.getByRole('alert').count(), 0, 'a new start has no old error');
    assert.equal(await dialog.getByLabel('Reason', { exact: true }).inputValue(), '');
});

test('a newer sign-up and a failed refresh leave the open dialog and its text alone', async () => {
    // Nobody was chosen: the first account of the list is shown.
    const { page, sent, startSuspending, dialog } = await open({ address: '' });
    await startSuspending();
    const reason = dialog.getByLabel('Reason', { exact: true });
    await reason.fill('Sent advertising to forty members.');
    await page.evaluate(async () => {
        window.newer = [{ ...window.person, id: 99, name: 'Newer Person', login: 'newer' }];
        await window.refetch('admin-users');
        window.personAnswer = { refused: 500 };
        await window.refetch('admin-user');
    });
    await page.getByText('Newer Person').first().waitFor();
    assert.match(await dialog.innerText(), /Suspend Anna Nowak\?/);
    assert.equal(await reason.inputValue(), 'Sent advertising to forty members.');
    await dialog.getByRole('button', { name: 'Suspend account' }).click();
    await dialog.waitFor({ state: 'detached' });
    assert.equal((await sent())[0][1], 'iarf/v1/admin/users/31/suspend');
});

test('a mail that could not be sent is said', async () => {
    const { page, read, startSuspending, dialog } = await open({ suspend: { email_sent: false } });
    await startSuspending();
    await dialog.getByLabel('Reason', { exact: true }).fill('Reason');
    await dialog.getByRole('button', { name: 'Suspend account' }).click();
    await page.getByRole('region', { name: 'Suspension' }).waitFor();
    await page.waitForFunction(() => window.said.length > 0);
    assert.match((await read('said'))[0], /^warning: Account suspended, but the e-mail/);
});

test('restoring asks first, then gives the account back', async () => {
    const suspended = {
        approval_status: 'suspended',
        can_suspend: false,
        suspension: SUSPENSION,
    };
    const unsure = await open({ person: suspended, sure: false });
    assert.match(
        await unsure.page.getByRole('region', { name: 'Suspension' }).innerText(),
        /Suspended on 2[67] Dec 2026 by Site Owner/,
    );
    await unsure.page.getByRole('button', { name: 'Restore account' }).click();
    await unsure.page.waitForFunction(() => window.questions.length > 0);
    assert.deepEqual(await unsure.sent(), []);

    const { page, read, sent } = await open({ person: suspended });
    await page.getByRole('button', { name: 'Restore account' }).click();
    await page.getByRole('button', { name: 'Suspend account' }).waitFor();
    assert.deepEqual(
        (await sent()).map(([verb, url]) => [verb, url]),
        [['post', 'iarf/v1/admin/users/31/restore']],
    );
    assert.equal(await page.getByRole('region', { name: 'Suspension' }).count(), 0);
    assert.deepEqual(await read('said'), ['success: Account restored.']);
});

test('an account whose record is gone can still be restored', async () => {
    const { page, sent } = await open({
        person: {
            approval_status: 'suspended',
            can_suspend: false,
            suspension: { at: '', by: 0, by_name: '', reason: '', hide_posts: true },
        },
    });
    const notice = page.getByRole('region', { name: 'Suspension' });
    assert.equal(await notice.getByRole('heading').innerText(), 'Suspended');
    assert.match(await notice.innerText(), /no longer recorded when, by whom or why/);
    await notice.getByRole('button', { name: 'Restore account' }).click();
    await page.getByRole('button', { name: 'Suspend account' }).waitFor();
    assert.equal((await sent()).length, 1);
});

test('nothing is offered for an account that cannot be suspended', async () => {
    const { page } = await open({ person: { can_suspend: false } });
    assert.equal(await page.getByRole('button', { name: 'Suspend account' }).count(), 0);
    assert.equal(await page.getByRole('button', { name: 'Delete account' }).count(), 1);
});

test('the suspended accounts have a list of their own', async () => {
    const { page, read } = await open();
    await page.getByRole('button', { name: 'Suspended', exact: true }).click();
    await page.waitForFunction(() =>
        window.asked.some(([, , params]) => params?.status === 'suspended'),
    );
    assert.ok((await read('asked')).length > 0);
});
