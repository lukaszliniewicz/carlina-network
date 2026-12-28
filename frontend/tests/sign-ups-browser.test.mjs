// Where a member named by an administrator decides who joins, and the list of those members.
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const field = (id, name, value, extra = {}) => ({ id, name, value, type: 'textbox', ...extra });
const PEOPLE = [
    {
        id: 31,
        name: 'Anna Nowak',
        email: 'anna@example.test',
        registered: '2026-12-20 09:00:00',
        address_state: 'confirmed',
    },
    {
        id: 32,
        name: 'Ben Okri',
        email: 'ben@example.test',
        registered: '2026-12-26 23:30:00',
        address_state: 'unconfirmed',
    },
];
const ANSWERS = {
    xprofile_groups: [
        {
            id: 1,
            name: 'About you',
            fields: [field(1, 'Country', 'Poland'), field(2, 'Website', '')],
        },
        { id: 2, name: 'Work', fields: [field(3, 'Employer', '')] },
    ],
    kept_private: ['Phone', 'Address'],
};
let browser;
let script;

const client = `
const ask=(method)=>async(url,body)=>{window.asked.push([method,url,method==='get'?body?.params:body]);const said=window.answer(method,url,body);
  if(said?.refused)throw Object.assign(new Error('refused'),{isAxiosError:true,response:{status:said.refused,data:{code:said.code,message:said.message}}});
  return{data:structuredClone(said)}};
export const silentRequestConfig=()=>({});export const getApiFailure=()=>({kind:'server'});
export default{get:ask('get'),post:ask('post'),put:ask('put')};`;
const stand = {
    client,
    feedback: `export const toast=Object.fromEntries(['success','warning','error','info'].map(k=>[k,(m)=>window.said.push(k+': '+m)]));
export const confirmDialog=async(o)=>{window.questions.push(o.title);return window.sure};`,
    // The member search has tests of its own.
    search: `import React from'react';export default function Search({onUsersSelected,maxSelections}){return React.createElement('button',{onClick:()=>onUsersSelected([{id:'44',name:'Carol'}])},'Pick Carol of '+maxSelections)}`,
};

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';import{MemoryRouter,Routes,Route}from'react-router';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import SignUps from'./src/features/directory/pages/SignUps';
import SignUpReviewers from'./src/features/directory/management/settings/SignUpReviewers';
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
<MemoryRouter initialEntries={[window.start]}><Routes><Route path="/sign-ups" element={<SignUps/>}/><Route path="/reviewers" element={<SignUpReviewers/>}/></Routes></MemoryRouter></QueryClientProvider>);`,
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
                    swap(/UserSearchModal$/, 'search');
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

async function open(start, answer, data, sure = true) {
    const page = await browser.newPage({ viewport: { width: 390, height: 800 }, locale: 'en-GB' });
    await page.setContent(
        `<html lang="en-GB"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}
window.asked=[];window.said=[];window.questions=[];window.sure=${sure};window.start=${JSON.stringify(start)};window.data=${JSON.stringify(data)};
window.answer=${answer};window.IARF_Settings={app_root:'/network',localeContext:{htmlLang:'en-GB'}}</script></html>`,
    );
    await page.addScriptTag({ type: 'module', content: script });
    const read = (name) => page.evaluate((key) => window[key], name);
    return {
        page,
        read,
        sent: async () => (await read('asked')).filter(([verb]) => verb !== 'get'),
    };
}

const waiting = `(method,url)=>{const d=window.data;const id=Number(url.split('/')[3]);
if(method==='post'){if(d.race)return{refused:409,code:'sign_up_decided',message:'Somebody has already decided about this sign-up.'};
  d.people=d.people.filter(p=>p.id!==id);return{success:true,email_sent:d.mail!==false}}
if(id)return{...d.people.find(p=>p.id===id),...d.answers};
return{people:d.people,total:d.people.length,page:1,total_pages:1}}`;
const openSignUps = (data = {}, sure = true) =>
    open('/sign-ups', waiting, { people: PEOPLE, answers: ANSWERS, ...data }, sure);

test('the page lists who waits and opens the answers of one person', async () => {
    const { page, read } = await openSignUps();
    const anna = page.getByRole('button', { name: /Anna Nowak/ });
    await anna.waitFor();
    assert.match(await anna.textContent(), /anna@example\.test20 Dec 2026/);
    assert.match(
        await page.getByRole('button', { name: /Ben Okri/ }).textContent(),
        /Address not confirmed yet/,
    );
    assert.equal(await anna.getAttribute('aria-expanded'), 'false');
    assert.equal((await read('asked')).length, 1, 'no answers are read before somebody is opened');
    await anna.click();
    await page.getByText('Poland').waitFor();
    const all = await page.locator('#root').textContent();
    assert.match(all, /Not provided: Website/);
    assert.match(
        all,
        /not shown to you: Phone and Address\. An administrator can read these answers\./,
    );
    assert.equal(await page.getByRole('heading', { name: 'Work' }).count(), 0);
    await page.close();
});

test('approving asks nothing when the address is confirmed, and the person leaves the list', async () => {
    const { page, read, sent } = await openSignUps();
    await page.getByRole('button', { name: /Anna Nowak/ }).click();
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.getByRole('button', { name: /Anna Nowak/ }).waitFor({ state: 'detached' });
    assert.deepEqual(await sent(), [['post', 'iarf/v1/sign-ups/31/approve', undefined]]);
    assert.deepEqual(await read('questions'), []);
    assert.deepEqual(await read('said'), ['success: Approved. The welcome e-mail is on its way.']);
    await page.close();
});

test('an address that is not confirmed is asked about first', async () => {
    const { page, read, sent } = await openSignUps({}, false);
    await page.getByRole('button', { name: /Ben Okri/ }).click();
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.waitForFunction(() => window.questions.length === 1);
    assert.deepEqual(await read('questions'), ['Approve without a confirmed address?']);
    assert.deepEqual(await sent(), []);
    await page.close();
});

test('rejecting is always asked about, and only a yes deletes', async () => {
    for (const sure of [false, true]) {
        const { page, read, sent } = await openSignUps({}, sure);
        await page.getByRole('button', { name: /Anna Nowak/ }).click();
        await page.getByRole('button', { name: 'Reject and delete' }).click();
        await page.waitForFunction(() => window.questions.length === 1);
        if (sure)
            await page.getByRole('button', { name: /Anna Nowak/ }).waitFor({ state: 'detached' });
        assert.deepEqual(await read('questions'), ['Reject and delete this sign-up?']);
        assert.deepEqual(
            (await sent()).map(([, url]) => url),
            sure ? ['iarf/v1/sign-ups/31/reject'] : [],
        );
        await page.close();
    }
});

test('the second of two reviewers is told, and the list is read again', async () => {
    const { page, read } = await openSignUps({ race: true });
    await page.getByRole('button', { name: /Anna Nowak/ }).click();
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.match((await read('said'))[0], /^error: \S/);
    await page.waitForFunction(
        () =>
            window.asked.filter(([m, url]) => m === 'get' && url === 'iarf/v1/sign-ups').length ===
            2,
    );
    await page.close();
});

test('a welcome mail that did not go out is said', async () => {
    const { page, read } = await openSignUps({ mail: false });
    await page.getByRole('button', { name: /Anna Nowak/ }).click();
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.match(
        (await read('said'))[0],
        /^warning: Approved, but the welcome e-mail has not gone out/,
    );
    await page.close();
});

test('nobody waiting is not mistaken for a failure', async () => {
    const empty = await openSignUps({ people: [] });
    await empty.page.getByText('Nobody is waiting.').waitFor();
    await empty.page.close();
    const failed = await open('/sign-ups', `()=>({refused:500})`, {});
    await failed.page.getByRole('button', { name: 'Try again' }).waitFor();
    assert.equal(await failed.page.getByText('Nobody is waiting.').count(), 0);
    await failed.page.close();
});

const reviewers = `(method,url,body)=>{const d=window.data;if(method==='put'){if(d.refuse)return{refused:400,message:'No.'};
d.reviewers=body.user_ids.map(id=>d.reviewers.find(p=>p.id===id)??{id,name:'Carol',avatar:''})}return{reviewers:d.reviewers}}`;

test('an administrator names a member and takes one off the list', async () => {
    const { page, sent } = await open('/reviewers', reviewers, {
        reviewers: [{ id: 12, name: 'Dora', avatar: '' }],
    });
    await page.getByRole('button', { name: 'Name a member' }).click();
    await page.getByRole('button', { name: 'Pick Carol of 19' }).click();
    await page.getByText('Saved.').waitFor();
    await page.getByRole('button', { name: 'Take Dora off the list' }).click();
    await page.getByText('Dora').waitFor({ state: 'detached' });
    assert.deepEqual(
        (await sent()).map(([, , body]) => body.user_ids),
        [[12, 44], [44]],
    );
    await page.close();
});

test('an empty list says who reviews, and a refusal changes nothing', async () => {
    const { page } = await open('/reviewers', reviewers, { reviewers: [], refuse: true });
    await page.getByText('Nobody is named: administrators review every sign-up.').waitFor();
    await page.getByRole('button', { name: 'Name a member' }).click();
    await page.getByRole('button', { name: 'Pick Carol of 20' }).click();
    assert.match(await page.getByRole('alert').textContent(), /\S/);
    assert.equal(await page.getByRole('listitem').count(), 0);
    await page.close();
});

test('a reply that is no list costs the panel and nothing else', async () => {
    const { page } = await open(
        '/reviewers',
        `()=>('<html>Sign in to the hotel network</html>')`,
        {},
    );
    await page.getByRole('alert').waitFor();
    assert.equal(await page.getByRole('button', { name: 'Name a member' }).count(), 0);
    await page.close();
});
