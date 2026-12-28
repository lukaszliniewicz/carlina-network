// What a new member finds above the feed, and the groups an administrator chooses for new members.
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const NEW_MEMBER = {
    show: true,
    photo: false,
    groups: {
        done: false,
        joined: [{ id: 4, name: 'Choir & friends', link: '/network/groups/choir' }],
    },
    email: { done: false, frequency: 'immediate' },
};
const GROUPS = {
    chosen: [19],
    groups: [
        { id: 4, name: 'Choir & friends', status: 'public' },
        { id: 7, name: 'Trustees', status: 'hidden' },
        { id: 19, name: 'Announcements', status: 'private' },
    ],
};
let browser;
let script;

/** The real screens over a stand-in for the HTTP client, which keeps what it was asked. */
const client = `
const ask=(method)=>async(url,body)=>{const sent=method==='get'?undefined:body;window.asked.push([method,url,sent]);
  if(window.refuse.includes(method))throw Object.assign(new Error('refused'),{isAxiosError:true,response:{status:503,data:{message:'Not saved, sorry.'}}});
  return{data:window.answer(method,url,sent)}};
export const silentRequestConfig=()=>({});export const getApiFailure=()=>({kind:'server'});
export default{get:ask('get'),post:ask('post'),put:ask('put')};`;

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';import{MemoryRouter,Routes,Route,Link}from'react-router';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import FirstSteps from'./src/features/activity/components/FirstSteps';
import NewMemberGroups from'./src/features/directory/management/settings/NewMemberGroups';
import{useMailStepDone}from'./src/features/directory/components/member-tabs/useMailStepDone';
function Mail(){useMailStepDone();return <Link to="/network">Back</Link>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
<MemoryRouter initialEntries={[window.start]}><Routes><Route path="/network" element={<><FirstSteps/><p>The feed</p></>}/><Route path="/groups" element={<NewMemberGroups/>}/>
<Route path="/network/members/ada/settings/notifications" element={<Mail/>}/><Route path="*" element={<Link to="/network">Back</Link>}/></Routes></MemoryRouter></QueryClientProvider>);`,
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
                name: 'client',
                setup(bundler) {
                    bundler.onResolve({ filter: /^(\.\/client|@\/api\/client)$/ }, () => ({
                        path: 'client',
                        namespace: 'stand-in',
                    }));
                    bundler.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        contents: client,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    script = result.outputFiles.find((file) => file.path.endsWith('.js')).text;
    browser = await chromium.launch({ headless: true });
});
after(() => browser?.close());

async function open({ start = '/network', data = NEW_MEMBER, refuse = [], user = {} } = {}) {
    const page = await browser.newPage({ viewport: { width: 390, height: 800 } });
    const settings = { app_root: '/network', user_slug: 'ada', first_steps: '1', ...user };
    await page.setContent(
        `<div id="root" class="iarf-network"></div><script>${wpI18nStubScript}
window.asked=[];window.refuse=${JSON.stringify(refuse)};window.start=${JSON.stringify(start)};window.data=${JSON.stringify(data)};
window.answer=(method,url,sent)=>{
  if(method==='post'&&sent.done==='all')window.data={...window.data,show:false};
  if(method==='post'&&sent.done==='email')window.data={...window.data,email:{...window.data.email,done:true}};
  if(method==='put')window.data={...window.data,chosen:sent.group_ids};
  return structuredClone(window.data)};
window.IARF_Settings=${JSON.stringify(settings)}</script>`,
    );
    await page.addScriptTag({ type: 'module', content: script });
    return {
        page,
        asked: (method) =>
            page.evaluate((m) => window.asked.filter(([verb]) => verb === m), method),
    };
}

test('a new member finds three steps, each leading to its page', async () => {
    const { page } = await open();
    const steps = page.getByRole('region', { name: 'First steps' });
    await steps.waitFor();
    assert.deepEqual(
        await steps
            .getByRole('link')
            .evaluateAll((links) => links.map((a) => a.getAttribute('href'))),
        [
            '/network/members/ada',
            '/network/groups?show=all',
            '/network/members/ada/settings/notifications',
        ],
    );
    assert.match(await steps.textContent(), /You are already in Choir & friends\. Look for others/);
    assert.match(await steps.textContent(), /an e-mail for every new post/);
    await page.close();
});

test('a step that is done says so and drops its explanation', async () => {
    const { page } = await open({ data: { ...NEW_MEMBER, photo: true } });
    const photo = page.getByRole('link', { name: /Add a photo/ });
    await photo.waitFor();
    assert.match(await photo.textContent(), /Add a photo Done$/);
    await page.close();
});

test('many groups are counted, none are not mentioned', async () => {
    const joined = [1, 2, 3, 4].map((id) => ({ id, name: `Group ${id}`, link: '' }));
    for (const [list, words] of [
        [joined, /You are already in 4 groups\./],
        [joined.slice(0, 3), /You are already in Group 1, Group 2,? and Group 3\./],
        [[], /Find your groupsJoin the ones that interest you\./],
    ]) {
        const { page } = await open({
            data: { ...NEW_MEMBER, groups: { done: false, joined: list } },
        });
        const steps = page.getByRole('region', { name: 'First steps' });
        await steps.waitFor();
        assert.match(await steps.textContent(), words);
        await page.close();
    }
});

test('a site without groups has two steps', async () => {
    const { page } = await open({ data: { ...NEW_MEMBER, groups: null } });
    const steps = page.getByRole('region', { name: 'First steps' });
    await steps.waitFor();
    assert.equal(await steps.getByRole('link').count(), 2);
    assert.equal(await page.getByRole('link', { name: /Find your groups/ }).count(), 0);
    await page.close();
});

test('hiding the list keeps it away; a refusal leaves it in place', async () => {
    const { page, asked } = await open();
    const steps = page.getByRole('region', { name: 'First steps' });
    await page.getByRole('button', { name: 'Hide this list' }).click();
    await steps.waitFor({ state: 'detached' });
    assert.deepEqual(await asked('post'), [
        ['post', 'iarf/v1/members/me/first-steps', { done: 'all' }],
    ]);
    await page.close();

    const refused = await open({ refuse: ['post'] });
    await refused.page.getByRole('button', { name: 'Hide this list' }).click();
    await refused.page.waitForFunction(() => window.asked.some(([verb]) => verb === 'post'));
    await refused.page.getByRole('button', { name: 'Hide this list', disabled: false }).waitFor();
    assert.equal(await refused.page.getByRole('region', { name: 'First steps' }).count(), 1);
    await refused.page.close();
});

test('nothing stands there when the list is over or cannot be read', async () => {
    for (const options of [
        { data: { ...NEW_MEMBER, show: false } },
        { refuse: ['get'] },
        { data: {} },
    ]) {
        const { page } = await open(options);
        await page.waitForFunction(() => window.asked.length > 0);
        await page.waitForTimeout(50);
        assert.equal(await page.locator('#root').textContent(), 'The feed');
        await page.close();
    }
});

test('seeing the mail settings does that step, and only for a new member', async () => {
    const { page } = await open();
    await page.getByRole('link', { name: /how often you get e-mail/ }).click();
    await page.waitForFunction(() => window.asked.some(([verb]) => verb === 'post'));
    await page.getByRole('link', { name: 'Back' }).click();
    assert.match(
        await page.getByRole('link', { name: /how often you get e-mail/ }).textContent(),
        /Done$/,
    );
    await page.close();

    const older = await open({
        start: '/network/members/ada/settings/notifications',
        user: { first_steps: '' },
    });
    await older.page.getByRole('link', { name: 'Back' }).waitFor();
    assert.deepEqual(await older.asked('post'), []);
    await older.page.close();
});

test('an administrator adds and removes groups, then saves the list once', async () => {
    const { page, asked } = await open({ start: '/groups', data: GROUPS });
    await page.getByText('Announcements (private)').waitFor();
    const field = page.getByLabel('Add a group');
    assert.deepEqual(await field.locator('option').allTextContents(), [
        'Choose a group',
        'Choir & friends',
        'Trustees (hidden)',
    ]);
    await field.selectOption('7');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await page.getByRole('button', { name: 'Take Announcements off the list' }).click();
    assert.deepEqual(await asked('put'), []);
    await page.getByRole('button', { name: 'Save these groups' }).click();
    await page.getByText('Groups saved.').waitFor();
    assert.deepEqual(await asked('put'), [
        ['put', 'iarf/v1/admin/new-member-groups', { group_ids: [7] }],
    ]);
    assert.equal(await page.getByRole('listitem').textContent(), 'Trustees (hidden)');
    await page.close();
});

test('a refused save keeps what was chosen and says why', async () => {
    const { page } = await open({
        start: '/groups',
        data: { ...GROUPS, chosen: [] },
        refuse: ['put'],
    });
    await page.getByText('None chosen').waitFor();
    await page.getByLabel('Add a group').selectOption('4');
    await page.getByRole('button', { name: 'Add', exact: true }).click();
    await page.getByRole('button', { name: 'Save these groups' }).click();
    assert.match(await page.getByRole('alert').textContent(), /\S/);
    assert.equal(await page.getByRole('listitem').textContent(), 'Choir & friends');
    await page.close();
});
