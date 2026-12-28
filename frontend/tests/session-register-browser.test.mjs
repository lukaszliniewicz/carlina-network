// The attendance registers of a course: the list of sessions, and one register with its ticks.
import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(import.meta.dirname, '..');
const session = (session_id, title, start, extra = {}) => ({
    session_id,
    title,
    start,
    minutes: 90,
    in_plan: true,
    open: true,
    opens_at: '2026-12-01T17:00:00Z',
    taken: false,
    present: 0,
    marked: 0,
    updated_at: null,
    ...extra,
});
const person = (user_id, name, extra = {}) => ({
    user_id,
    name,
    avatar_url: '',
    joined_later: false,
    left: false,
    present: null,
    minutes: 0,
    ...extra,
});
const SESSIONS = [
    session(11, 'Opening evening', '2026-12-01T18:00:00Z', {
        taken: true,
        present: 24,
        marked: 26,
        updated_at: '2026-12-01T20:00:00Z',
    }),
    session(12, 'Reading together', '2026-12-08T18:00:00Z'),
    session(13, 'Closing evening', '2027-01-05T18:00:00Z', {
        open: false,
        opens_at: '2027-01-05T17:00:00Z',
    }),
];
const PEOPLE = [
    person(1, 'Anna Nowak'),
    person(2, 'Ben Okri'),
    person(3, 'Chen Wei', { joined_later: true }),
];
const register = (extra = {}) => ({
    session: SESSIONS[1],
    revision: 0,
    taken_by: null,
    updated_by: null,
    complete: true,
    typed_minutes: 0,
    counts_for_completion: false,
    people: PEOPLE,
    ...extra,
});
const taken = register({
    session: {
        ...SESSIONS[1],
        taken: true,
        present: 1,
        marked: 3,
        updated_at: '2026-12-08T20:00:00Z',
    },
    revision: 4,
    taken_by: 'Dora Klein',
    updated_by: 'Dora Klein',
    people: [
        person(1, 'Anna Nowak', { present: true, minutes: 45 }),
        person(2, 'Ben Okri', { present: false }),
        person(3, 'Chen Wei', { joined_later: true }),
        person(4, 'Eva Lind', { left: true, present: false }),
    ],
});
let browser;
let script;

const client = `
const ask=(method)=>async(url,body)=>{window.asked.push([method,url,method==='put'?body:body?.params]);const said=window.answer(method,url,body);
  if(said?.refused)throw Object.assign(new Error('refused'),{isAxiosError:true,response:{status:said.refused,data:{code:said.code,message:said.message}}});
  return{data:structuredClone(said)}};
export const silentRequestConfig=()=>({});export const getApiFailure=()=>({kind:'server'});
export default{get:ask('get'),put:ask('put'),delete:ask('delete')};`;
const stand = {
    client,
    feedback: `export const toast=Object.fromEntries(['success','warning','error','info'].map(k=>[k,(m)=>window.said.push(k+': '+m)]));
export const confirmDialog=async(o)=>{window.questions.push(o.title);return window.sure};`,
};

before(async () => {
    const result = await build({
        stdin: {
            contents: `import{createRoot}from'react-dom/client';import{MemoryRouter,useLocation}from'react-router';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import AttendanceModule from'./src/features/lms/pages/CourseManagementWorkspace/modules/AttendanceModule';
const dirty=(value)=>window.dirty.push(value);
function Where(){window.where=useLocation().search;return null}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
<MemoryRouter initialEntries={['/courses/a/manage/attendance'+window.start]}><AttendanceModule course={{id:7,title:'A course'}} onDirtyChange={dirty}/><Where/></MemoryRouter></QueryClientProvider>);`,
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
                    swap(/^(\.\.?\/client|@\/api\/client)$/, 'client');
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

// The stand-in server: `data.register` is what it holds, `data.refuse` how it answers a change.
const server = `(method,url)=>{const d=window.data;
if(method!=='get'&&d.refuse)return d.refuse;
if(method==='put'){d.register={...d.register,...d.saved};return d.register}
if(method==='delete')return d.deleted;
return /registers\\/\\d+$/.test(url)?(d.register??{refused:404,code:'session_not_found',message:'x'}):d.list}`;

async function open(start, data, sure = true) {
    const page = await browser.newPage({
        viewport: { width: 390, height: 800 },
        locale: 'en-GB',
        timezoneId: 'Europe/Warsaw',
    });
    await page.setContent(
        `<html lang="en-GB"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}
window.asked=[];window.said=[];window.questions=[];window.dirty=[];window.sure=${sure};window.start=${JSON.stringify(start)};window.data=${JSON.stringify(data)};
window.answer=${server};window.IARF_Settings={app_root:'/network',localeContext:{htmlLang:'en-GB'}}</script></html>`,
    );
    await page.addScriptTag({ type: 'module', content: script });
    const read = (name) => page.evaluate((key) => window[key], name);
    return {
        page,
        read,
        sent: async () => (await read('asked')).filter(([verb]) => verb !== 'get'),
        tick: (name) => page.getByRole('checkbox', { name: new RegExp(name) }),
        save: () => page.getByRole('button', { name: 'Save register' }),
    };
}
const list = (extra = {}) => ({
    published: true,
    people: 26,
    typed_minutes: 0,
    counts_for_completion: false,
    sessions: SESSIONS,
    ...extra,
});

test('the list says of each session whether its register was taken, and leads to it', async () => {
    const { page, read } = await open('', { list: list(), register: register() });
    const rows = page.getByRole('listitem');
    await rows.first().waitFor();
    const texts = await rows.allTextContents();
    assert.match(texts[0], /1 Dec 2026, 19:00Opening evening24 of 26 present/);
    assert.match(texts[1], /Reading togetherNot taken yet/);
    assert.match(texts[2], /Closing eveningOpens 5 Jan 2027, 18:00/);
    await page.getByRole('link', { name: /Reading together/ }).click();
    await page.getByRole('heading', { name: 'Reading together' }).waitFor();
    assert.equal(await read('where'), '?session=12');
    await page.getByRole('link', { name: 'All sessions' }).click();
    await page.getByRole('link', { name: /Opening evening/ }).waitFor();
    assert.equal(await read('where'), '');
    await page.close();
});

test('the list explains an empty course and totals typed by hand', async () => {
    for (const [data, words] of [
        [list({ sessions: [] }), /no sessions with a date/],
        [list({ sessions: [], published: false }), /once the course is published/],
        [list({ typed_minutes: 3 }), /attendance of 3 participants was typed in by hand/],
    ]) {
        const { page } = await open('', { list: data });
        await page.getByText(words).waitFor();
        await page.close();
    }
});

test('all present leaves out who enrolled later, and a save tells absent from not expected', async () => {
    const saved = {
        revision: 1,
        session: {
            ...SESSIONS[1],
            taken: true,
            present: 1,
            marked: 2,
            updated_at: '2026-12-08T20:00:00Z',
        },
        people: [
            person(1, 'Anna Nowak', { present: true, minutes: 90 }),
            person(2, 'Ben Okri', { present: false }),
            PEOPLE[2],
        ],
    };
    const { page, read, sent, tick, save } = await open('?session=12', {
        register: register(),
        saved,
    });
    await page.getByRole('button', { name: 'All present' }).click();
    assert.equal(await tick('Anna').isChecked(), true);
    assert.equal(await tick('Chen').isChecked(), false);
    assert.equal(await page.getByRole('status').textContent(), '2 of 2 present');
    await tick('Ben').uncheck();
    assert.equal(await page.getByRole('status').textContent(), '1 of 2 present');
    assert.equal((await read('dirty')).at(-1), true);
    await save().click();
    await page.getByText(/Last saved 8 Dec 2026, 21:00/).waitFor();
    assert.deepEqual(await sent(), [
        [
            'put',
            'iarf-lms/v1/courses/7/management/registers/12',
            {
                revision: 0,
                marks: [
                    { user_id: 1, present: true, minutes: 90 },
                    { user_id: 2, present: false, minutes: null },
                ],
            },
        ],
    ]);
    assert.deepEqual(await read('said'), ['success: Register saved.']);
    assert.equal((await read('dirty')).at(-1), false);
    assert.equal(await save().isDisabled(), true, 'nothing is left to save');
    assert.equal(
        await page.evaluate(() => document.activeElement.getAttribute('aria-label')),
        'Reading together',
        'the keyboard goes on from the session, not from the top of the page',
    );
    await page.close();
});

test('a register in which nobody came can be saved as it is', async () => {
    const { page, sent, save } = await open('?session=12', { register: register() });
    await save().click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.deepEqual(
        (await sent())[0][2].marks.map((mark) => mark.present),
        [false, false],
    );
    await page.close();
});

test('minutes can be corrected, and an emptied field stands for the whole session', async () => {
    const { page, sent, tick, save } = await open('?session=12', { register: taken });
    await tick('Anna').waitFor();
    assert.match(await page.getByRole('list', { name: 'Who was there' }).textContent(), /45m/);
    await page.getByRole('button', { name: 'Came late or left early?' }).click();
    const minutes = page.getByRole('spinbutton', { name: 'Minutes for Anna Nowak' });
    assert.equal(await minutes.inputValue(), '45');
    await minutes.fill('60');
    await tick('Ben').check();
    await page.getByRole('spinbutton', { name: 'Minutes for Ben Okri' }).fill('');
    await save().click();
    await page.waitForFunction(() => window.said.length === 1);
    const [, , body] = (await sent())[0];
    assert.equal(body.revision, 4);
    assert.deepEqual(body.marks.slice(0, 2), [
        { user_id: 1, present: true, minutes: 60 },
        { user_id: 2, present: true, minutes: 90 },
    ]);
    assert.deepEqual(body.marks[2], { user_id: 4, present: false, minutes: null });
    await page.close();
});

test('taking back the tick of somebody who enrolled later takes the mark away', async () => {
    const { page, sent, tick, save } = await open('?session=12', {
        register: {
            ...taken,
            people: [person(3, 'Chen Wei', { joined_later: true, present: true, minutes: 90 })],
        },
    });
    await tick('Chen').uncheck();
    await save().click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.deepEqual((await sent())[0][2].marks, [{ user_id: 3, present: null, minutes: null }]);
    await page.close();
});

test('a register that is no longer the stored one is not saved, and can be loaded again', async () => {
    for (const [code, status, words] of [
        ['register_changed', 409, /Somebody else saved this register/],
        ['register_unknown_person', 400, /has left the course in the meantime/],
    ]) {
        const { page, read, tick, save } = await open('?session=12', {
            register: taken,
            refuse: { refused: status, code, message: 'Refused.' },
        });
        await tick('Ben').check();
        await save().click();
        await page.getByRole('alert').getByText(words).waitFor();
        assert.equal(await tick('Ben').isChecked(), true, 'the ticks stay to be read off');
        assert.equal(await save().isDisabled(), true);
        assert.deepEqual(await read('said'), []);
        const again = page.getByRole('button', { name: 'Load the register again' });
        await page.evaluate(() => {
            window.stored = { ...window.data.register, revision: 5 };
            window.data.register = { refused: 500, code: 'register_unavailable', message: 'x' };
        });
        await again.click();
        await page.waitForFunction(() => window.said.length === 1);
        assert.deepEqual(await read('said'), ['error: The register could not be loaded.']);
        assert.equal(await tick('Ben').isChecked(), true, 'a failed answer takes no tick away');
        await page.evaluate(() => {
            window.data.register = window.stored;
        });
        await again.click();
        await page.getByRole('alert').waitFor({ state: 'detached' });
        assert.equal(await tick('Ben').isChecked(), false);
        assert.equal(await tick('Ben').isDisabled(), false);
        await page.close();
    }
});

test('another refusal says why and keeps the ticks', async () => {
    const { page, read, tick, save } = await open('?session=12', {
        register: register(),
        refuse: { refused: 409, code: 'register_not_open', message: 'Not open yet.' },
    });
    await tick('Ben').check();
    await save().click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.deepEqual(await read('said'), ['error: Not open yet.']);
    assert.equal(await tick('Ben').isChecked(), true);
    assert.equal(await save().isDisabled(), false);
    await page.close();
});

test('deleting a register is asked about first, and names the version it was read from', async () => {
    for (const sure of [false, true]) {
        const { page, read, sent } = await open(
            '?session=12',
            { register: taken, deleted: register(), list: list() },
            sure,
        );
        await page.getByRole('button', { name: 'Delete register' }).click();
        await page.waitForFunction(() => window.questions.length === 1);
        if (sure) {
            await page
                .getByRole('button', { name: 'Delete register' })
                .waitFor({ state: 'detached' });
            assert.deepEqual(await sent(), [
                ['delete', 'iarf-lms/v1/courses/7/management/registers/12', { revision: 4 }],
            ]);
            assert.equal(await read('where'), '?session=12');
        } else assert.deepEqual(await sent(), []);
        await page.close();
    }
});

test('deleting the register of a session outside the plan leads back to the list', async () => {
    const { page, read } = await open('?session=12', {
        register: { ...taken, session: { ...taken.session, in_plan: false } },
        deleted: { session: null },
        list: list(),
    });
    await page.getByText(/no longer in the course plan/).waitFor();
    await page.getByRole('button', { name: 'Delete register' }).click();
    await page.getByRole('link', { name: /Opening evening/ }).waitFor();
    assert.equal(await read('where'), '');
    await page.close();
});

test('before it opens, a register only shows who is expected', async () => {
    const { page, tick, save } = await open('?session=13', {
        register: register({ session: SESSIONS[2] }),
    });
    await page.getByText('You can take this register from 5 Jan 2027, 18:00.').waitFor();
    assert.equal(await tick('Anna').isDisabled(), true);
    assert.equal(await save().count(), 0);
    assert.equal(await page.getByRole('button', { name: 'All present' }).count(), 0);
    await page.close();
});

test('a register of a session moved to a later day can still be deleted', async () => {
    const { page, sent, tick, save } = await open('?session=12', {
        register: { ...taken, session: { ...taken.session, open: false } },
        deleted: register({ session: { ...SESSIONS[1], open: false } }),
    });
    await tick('Anna').waitFor();
    assert.equal(await tick('Anna').isDisabled(), true);
    assert.equal(await save().count(), 0);
    await page.getByRole('button', { name: 'Delete register' }).click();
    await page.getByRole('button', { name: 'Delete register' }).waitFor({ state: 'detached' });
    assert.equal((await sent()).length, 1);
    await page.close();
});

test('a long list can be searched, and the search changes no tick', async () => {
    const many = Array.from({ length: 20 }, (_, index) => person(index + 1, `Person ${index + 1}`));
    const { page, sent, save } = await open('?session=12', {
        register: register({ people: many }),
    });
    await page.getByRole('button', { name: 'All present' }).click();
    await page.getByRole('searchbox', { name: 'Find a person' }).fill('person 20');
    assert.equal(await page.getByRole('checkbox').count(), 1);
    await page.getByRole('checkbox').uncheck();
    assert.equal(await page.getByRole('status').textContent(), '19 of 20 present');
    await save().click();
    await page.waitForFunction(() => window.said.length === 1);
    assert.equal((await sent())[0][2].marks.length, 20);
    await page.close();
});

test('a register says beforehand whose typed total it takes the place of', async () => {
    const { page } = await open('?session=12', { register: register({ typed_minutes: 2 }) });
    await page.getByText(/attendance of 2 participants was typed in by hand/).waitFor();
    await page.close();
});

test('a session without a register says so', async () => {
    const { page } = await open('?session=99', {});
    await page.getByText('This session has no register.').waitFor();
    await page.close();
});
