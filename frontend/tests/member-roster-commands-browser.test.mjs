import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
const receipts = [];
const entry = `
import React,{useState}from'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';import{createMemoryRouter,Outlet,RouterProvider}from'react-router';
import{MemberProfile}from'./src/features/directory/components/member-tabs/MemberProfile';
import ProfileHeader from'./src/features/directory/profile/ProfileHeader';
import{ItemModal}from'./src/features/groups/components/roster/RosterItemModal';
import{PreferenceSettings}from'./src/features/directory/components/member-tabs/MemberSettingsTabs';
const client=new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}});const invalidate=client.invalidateQueries.bind(client);client.invalidateQueries=args=>{window.fixture.invalidations.push(args.queryKey);return invalidate(args)};
const bio=(value)=>({id:10,field_key:'profile.bio',name:'Bio',type:'textbox',value_kind:'text',value,raw_value:value,is_required:false,editable:true,archived:false,applicable:true,validation:{format:'native'},retired_choices:[],options:[]});
const person=(id,name,slug,text)=>({id,name,slug,avatar:'',profile_catalogue_available:true,profile_semantics_managed:true,profile_catalogue:{catalogue_revision:'a'.repeat(64),native_signature:'b'.repeat(64)},xprofile_groups:[{id:1,name:'Profile',fields:[bio(text)]}]});
const members={1:person(1,'Alpha','alpha','Alpha bio'),2:person(2,'Beta','beta','Beta bio')};
function Harness(){const[id,setId]=useState(1),[editing,setEditing]=useState(true),[open,setOpen]=useState(true),[patch,setPatch]=useState({});window.switchIdentity=()=>{setId(2);setEditing(true);setPatch({})};window.refreshProfile=patch=>setPatch(patch);window.reopen=()=>{setOpen(true);setEditing(true)};window.leave=()=>{window.fixture.closed.push(id);setOpen(false)};
const member={...members[id],...patch};if(new URLSearchParams(location.search).get('surface')==='preferences')return open&&<div className="iarf-network"><PreferenceSettings/></div>;return new URLSearchParams(location.search).get('surface')==='roster'?open&&<ItemModal container={{id:id+2,container_type:'schedule',name:'Schedule',item_name_singular:'Session',role_fields:[]}} item={new URLSearchParams(location.search).get('mode')==='new'?null:{id,name:id===1?'Alpha session':'Beta session',item_type:'single',date:'2026-10-10T12:00:00',timezone:'UTC',status:'Planned',participants:{}}} onClose={()=>{window.fixture.closed.push(id);setOpen(false)}}/>:<><ProfileHeader member={member} canChangePhoto/><Outlet context={{member,isEditing:editing,setIsEditing:value=>{window.fixture.closed.push(id);setEditing(value)},canEditProfile:true,isOwnProfile:true,isSiteAdmin:true}}/></>}
const router=createMemoryRouter([{path:'/',element:<Harness/>,children:[{index:true,element:<MemberProfile/>}]}]);
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><RouterProvider router={router}/></QueryClientProvider>);
`;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-editor-commands-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'editor-commands-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'editor-command-boundaries',
                setup(b) {
                    if (process.env.IARF_EDITOR_SOURCE)
                        b.onLoad(
                            {
                                filter: /(?:MemberProfile|RosterItemModal|MemberSettingsTabs)\.tsx$/,
                            },
                            async ({ path: filename }) => ({
                                contents: await readFile(
                                    path.join(
                                        process.env.IARF_EDITOR_SOURCE,
                                        path.basename(filename),
                                    ),
                                    'utf8',
                                ),
                                loader: 'tsx',
                                resolveDir: path.dirname(filename),
                            }),
                        );
                    b.onLoad({ filter: /MemberEmailSubscriptions\.tsx$/ }, () => ({
                        contents: 'export const MemberEmailSubscriptions=()=>null;',
                        loader: 'tsx',
                    }));
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/calendar$/ }, () => ({
                        path: 'calendar',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: name }) => ({
                        loader: 'js',
                        resolveDir: root,
                        contents:
                            name === 'calendar'
                                ? `export const getPersonalCalendarPreferences=async()=>({revision:1,timezone:'',views:[],default_view_id:'',reminder_defaults:{lead_minutes:60,channels:['email']}});export const updatePersonalCalendarPreferences=async(patch)=>({revision:2,timezone:patch.timezone,views:[],default_view_id:'',reminder_defaults:{lead_minutes:60,channels:['email']}});`
                                : name === 'feedback'
                                  ? `const notice=(level,message)=>window.fixture.notices.push({level,message});export const toast={error:m=>notice('error',m),success:m=>notice('success',m),warning:m=>notice('warning',m)};export const confirmDialog=async()=>true;`
                                  : `export * from ${JSON.stringify(path.join(root, 'src/api/index.ts'))};export const getCourses=async()=>[];export default{get:async()=>({data:[]})};export const getNotificationPrefs=()=>{window.fixture.preferenceReads++;return window.fixture.readFailure?Promise.reject(new Error('Controlled read failure')):Promise.resolve(window.fixture.preferences)};export const updateNotificationPrefs=(data)=>pending('saves',[data]);const pending=(kind,args)=>new Promise((resolve,reject)=>window.fixture[kind].push({args:structuredClone(args),resolve,reject}));export const updateMemberProfile=(...args)=>pending('saves',args);export const updateRosterItem=(...args)=>pending('saves',args);export const createRosterItem=(...args)=>pending('saves',args);export const uploadAvatar=(id,file)=>pending('avatars',[id,{size:file.size,type:file.type}]);`,
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        res.setHeader(
            'Content-Type',
            req.url === '/main.js'
                ? 'text/javascript'
                : req.url === '/style.css'
                  ? 'text/css'
                  : 'text/html',
        );
        res.end(
            req.url === '/style.css' && process.env.IARF_EDITOR_CSS
                ? await readFile(process.env.IARF_EDITOR_CSS)
                : req.url === '/main.js'
                  ? await readFile(path.join(directory, 'main.js'))
                  : `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Editor command fixture</title>${process.env.IARF_EDITOR_CSS ? '<link rel="stylesheet" href="/style.css">' : ''}</head><body class="iarf-app-page"><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}window.IARF_Settings={user_id:7,root:'/wp-json/',app_root:'/network'};window.fixture={saves:[],avatars:[],closed:[],invalidations:[],notices:[],preferenceReads:0,readFailure:new URLSearchParams(location.search).get("mode")==="read-error",preferences:{network_digest_frequency:"never",email_frequency:"daily",push_enabled:true,in_app_enabled:true,messages:{email_frequency:"daily",push_enabled:true},groups:{},courses:{},comment_view_mode:"flat"}};</script><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (process.env.IARF_EDITOR_RECEIPT)
        await writeFile(process.env.IARF_EDITOR_RECEIPT, JSON.stringify(receipts, null, 2) + '\n');
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function open(surface, width, mode = '') {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/?surface=${surface}&mode=${mode}`);
    if (surface === 'preferences')
        await page.getByRole('heading', { name: 'Comments in the feed', exact: true }).waitFor();
    else await page.getByRole('textbox').first().waitFor();
    return { page, errors, input: page.getByRole('textbox').first() };
}
async function flush(page) {
    await page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
}
async function submit(page) {
    await page.evaluate(() => {
        const form = document.querySelector('form');
        form.requestSubmit();
        form.requestSubmit();
    });
    await page.waitForFunction(() => window.fixture.saves.length > 0);
    await flush(page);
}
for (const width of [1280, 390])
    for (const surface of ['profile', 'roster']) {
        test(`${surface} ${width}: rejected save retains draft and original target`, async () => {
            const { page, errors, input } = await open(surface, width);
            try {
                await input.fill('Unsaved draft');
                await page.locator('form').evaluate((form) => form.requestSubmit());
                await page.waitForFunction(() => window.fixture.saves.length === 1);
                await page.evaluate(() =>
                    window.fixture.saves[0].reject(new Error('Controlled rejection')),
                );
                await page.waitForFunction(() => window.fixture.notices.length > 0);
                assert.equal(await input.inputValue(), 'Unsaved draft');
                assert.deepEqual(await page.evaluate(() => window.fixture.closed), []);
                assert.equal(await page.evaluate(() => window.fixture.saves[0].args[0]), 1);
                assert.deepEqual(errors, []);
                if (process.env.IARF_EDITOR_SCREENSHOTS && surface === 'roster') {
                    assert.equal(await input.isVisible(), true);
                    assert.equal(
                        await page.getByRole('button', { name: 'Cancel', exact: true }).isVisible(),
                        true,
                    );
                    await page.screenshot({
                        path: path.join(process.env.IARF_EDITOR_SCREENSHOTS, `roster-${width}.png`),
                        fullPage: true,
                        animations: 'disabled',
                    });
                }
                receipts.push({ surface, width, case: 'rejected-draft', status: 'passed' });
            } finally {
                await page.close();
            }
        });
        test(`${surface} ${width}: one pending command blocks duplicate submits and closing`, async () => {
            const { page, errors, input } = await open(surface, width);
            try {
                // The profile editor sends only changed fields, so give it a change to save.
                if (surface === 'profile') await input.fill('Pending edit');
                await submit(page);
                const count = await page.evaluate(() => window.fixture.saves.length);
                receipts.push({ surface, width, case: 'duplicate-submit', requests: count });
                assert.equal(count, 1);
                const close =
                    surface === 'profile'
                        ? page.getByRole('button', { name: 'Cancel', exact: true })
                        : page
                              .locator('button')
                              .filter({ has: page.locator('svg') })
                              .first();
                assert.equal(await close.isDisabled(), true);
                await page.evaluate(() =>
                    window.fixture.saves[0].resolve({ success: true, updated: [10], errors: [] }),
                );
                await page.waitForFunction(() => window.fixture.closed.length === 1);
                assert.deepEqual(errors, []);
            } finally {
                await page.close();
            }
        });
        test(`${surface} ${width}: identity change retires callbacks and resets the editor`, async () => {
            const { page, errors, input } = await open(surface, width);
            try {
                await input.fill('Alpha pending edit');
                await page.locator('form').evaluate((form) => form.requestSubmit());
                await page.waitForFunction(() => window.fixture.saves.length === 1);
                await page.evaluate(() => window.switchIdentity());
                await flush(page);
                assert.equal(
                    await input.inputValue(),
                    surface === 'profile' ? 'Beta bio' : 'Beta session',
                );
                await page.evaluate(() =>
                    window.fixture.saves[0].resolve({ success: true, updated: [10], errors: [] }),
                );
                await flush(page);
                assert.deepEqual(await page.evaluate(() => window.fixture.closed), []);
                assert.deepEqual(await page.evaluate(() => window.fixture.invalidations), [
                    surface === 'profile' ? ['member', 'alpha'] : ['roster-items', 3],
                ]);
                assert.deepEqual(errors, []);
                receipts.push({ surface, width, case: 'identity-retirement', status: 'passed' });
            } finally {
                await page.close();
            }
        });
    }

for (const width of [1280, 390]) {
    test(`profile ${width}: partial field failure keeps the draft and permits retry`, async () => {
        const { page, errors, input } = await open('profile', width);
        try {
            await input.fill('Partial-save draft');
            await submit(page);
            receipts.push(
                await page.evaluate(() => ({
                    case: 'profile-field-serialization',
                    array: Array.isArray(window.fixture.saves[0].args[1]),
                    jsonBody: JSON.stringify({ fields: window.fixture.saves[0].args[1] }),
                })),
            );
            const saveArgs = await page.evaluate(() => window.fixture.saves[0].args);
            assert.deepEqual(saveArgs.slice(0, 2), [1, { 'profile.bio': 'Partial-save draft' }]);
            assert.equal(saveArgs[2].catalogue_revision, 'a'.repeat(64));
            assert.equal(await input.isDisabled(), true);
            await page.evaluate(() =>
                window.fixture.saves[0].resolve({ success: true, updated: [], errors: [10] }),
            );
            await page.waitForFunction(() => window.fixture.notices.length === 1);
            assert.equal(await input.inputValue(), 'Partial-save draft');
            assert.deepEqual(await page.evaluate(() => window.fixture.closed), []);
            await page.getByRole('button', { name: 'Save Changes', exact: true }).click();
            await page.waitForFunction(() => window.fixture.saves.length === 2);
            await page.evaluate(() =>
                window.fixture.saves[1].resolve({ success: true, updated: [10], errors: [] }),
            );
            await page.waitForFunction(() => window.fixture.closed.length === 1);
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'profile',
                width,
                case: 'partial-failure-retry',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
    test(`profile ${width}: same-person refresh preserves a dirty draft`, async () => {
        const { page, errors, input } = await open('profile', width);
        try {
            await input.fill('Dirty local bio');
            await page.evaluate(() =>
                window.refreshProfile({
                    name: 'Alpha refreshed',
                    xprofile_groups: [
                        {
                            id: 1,
                            name: 'Profile',
                            fields: [
                                {
                                    id: 10,
                                    name: 'Bio',
                                    type: 'textbox',
                                    value: 'Server refreshed bio',
                                    raw_value: 'Server refreshed bio',
                                    is_required: false,
                                },
                            ],
                        },
                    ],
                }),
            );
            await flush(page);
            assert.equal(await input.inputValue(), 'Dirty local bio');
            assert.deepEqual(await page.evaluate(() => window.fixture.saves), []);
            assert.deepEqual(errors, []);
            if (process.env.IARF_EDITOR_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(process.env.IARF_EDITOR_SCREENSHOTS, `profile-${width}.png`),
                    fullPage: true,
                    animations: 'disabled',
                });
            receipts.push({
                surface: 'profile',
                width,
                case: 'same-person-refresh',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
    test(`profile ${width}: avatar upload captures its person and retires late feedback`, async () => {
        const { page, errors } = await open('profile', width);
        try {
            const png = await page.evaluate(() => {
                const canvas = document.createElement('canvas');
                canvas.width = canvas.height = 100;
                const context = canvas.getContext('2d');
                context.fillStyle = '#336699';
                context.fillRect(0, 0, 100, 100);
                return canvas.toDataURL('image/png').split(',')[1];
            });
            await page.locator('input[type=file]').setInputFiles({
                name: 'portrait.png',
                mimeType: 'image/png',
                buffer: Buffer.from(png, 'base64'),
            });
            const save = page.getByRole('button', { name: 'Save Photo', exact: true });
            await save.waitFor();
            // The cropper loads lazily; Save Photo stays disabled until it reports a crop area.
            await page.waitForFunction(() =>
                [...document.querySelectorAll('button')].some(
                    (button) => button.textContent.trim() === 'Save Photo' && !button.disabled,
                ),
            );
            await flush(page);
            // Two same-frame invocations must remain one upload, even before rerender.
            await save.evaluate((button) => {
                button.click();
                button.click();
            });
            await page.waitForFunction(() => window.fixture.avatars.length > 0);
            assert.equal(await page.evaluate(() => window.fixture.avatars.length), 1);
            assert.equal(await page.evaluate(() => window.fixture.avatars[0].args[0]), 1);
            await page.evaluate(() => window.switchIdentity());
            await flush(page);
            await page.evaluate(() => window.fixture.avatars[0].resolve({}));
            await page.waitForFunction(() => window.fixture.invalidations.length === 1);
            assert.deepEqual(await page.evaluate(() => window.fixture.invalidations), [
                ['member', 'alpha'],
            ]);
            assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
            assert.deepEqual(await page.evaluate(() => window.fixture.closed), []);
            assert.equal(await page.getByRole('textbox').first().inputValue(), 'Beta bio');
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'avatar',
                width,
                case: 'duplicate-and-retired-upload',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
}

for (const width of [1280, 390])
    test(`roster ${width}: creation uses one captured container payload`, async () => {
        const { page, errors, input } = await open('roster', width, 'new');
        try {
            await input.fill('New session');
            await page.locator('input[type=datetime-local]').first().fill('2026-10-10T12:00');
            await submit(page);
            const args = await page.evaluate(() => window.fixture.saves[0].args);
            assert.equal(args.length, 1);
            assert.equal(args[0].roster_id, 3);
            assert.equal(args[0].name, 'New session');
            assert.equal(args[0].date, '2026-10-10T12:00');
            assert.deepEqual(args[0].participants, {});
            assert.equal(await page.evaluate(() => window.fixture.saves.length), 1);
            await page.evaluate(() => window.fixture.saves[0].resolve({ id: 99 }));
            await page.waitForFunction(() => window.fixture.closed.length === 1);
            assert.deepEqual(await page.evaluate(() => window.fixture.invalidations), [
                ['roster-items', 3],
            ]);
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'roster',
                width,
                case: 'captured-creation',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });

for (const width of [1280, 390]) {
    test(`preferences ${width}: a choice made while another is saved follows it`, async () => {
        const { page, errors } = await open('preferences', width);
        try {
            await page.getByRole('button', { name: 'Threaded', exact: true }).click();
            await page.waitForFunction(() => window.fixture.saves.length === 1);
            await page.getByRole('button', { name: 'Flat list', exact: true }).click();
            await flush(page);
            assert.equal(await page.evaluate(() => window.fixture.saves.length), 1);
            const answer = (index, mode) =>
                page.evaluate(
                    ([at, value]) => {
                        window.fixture.preferences = {
                            ...window.fixture.preferences,
                            comment_view_mode: value,
                        };
                        window.fixture.saves[at].resolve(window.fixture.preferences);
                    },
                    [index, mode],
                );
            await answer(0, 'threaded');
            await page.waitForFunction(() => window.fixture.saves.length === 2);
            await answer(1, 'flat');
            assert.deepEqual(
                await page.evaluate(() => window.fixture.saves.map((save) => save.args[0])),
                [{ comment_view_mode: 'threaded' }, { comment_view_mode: 'flat' }],
            );
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'preferences',
                width,
                case: 'pending-capture',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
    test(`preferences ${width}: rejection is visible and permits retry`, async () => {
        const { page, errors } = await open('preferences', width);
        try {
            await page.getByRole('button', { name: 'Threaded', exact: true }).click();
            await page.waitForFunction(() => window.fixture.saves.length === 1);
            await page.evaluate(() =>
                window.fixture.saves[0].reject(new Error('Controlled rejection')),
            );
            await flush(page);
            assert.equal(await page.evaluate(() => window.fixture.notices.length), 1);
            await page.getByRole('button', { name: 'Threaded', exact: true }).click();
            await page.waitForFunction(() => window.fixture.saves.length === 2);
            assert.equal(
                await page.evaluate(() => window.fixture.preferences.comment_view_mode),
                'flat',
            );
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'preferences',
                width,
                case: 'failure-retry',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
    test(`preferences ${width}: leaving retires failed command feedback`, async () => {
        const { page, errors } = await open('preferences', width);
        try {
            await page.getByRole('button', { name: 'Threaded', exact: true }).click();
            await page.waitForFunction(() => window.fixture.saves.length === 1);
            await page.evaluate(() => window.leave());
            await page.evaluate(() =>
                window.fixture.saves[0].reject(new Error('Controlled retired rejection')),
            );
            await flush(page);
            assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'preferences',
                width,
                case: 'retired-failure',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
    test(`preferences ${width}: unavailable preferences refuse editing and permit read retry`, async () => {
        const { page, errors } = await open('preferences', width, 'read-error');
        try {
            await page
                .getByRole('button', { name: 'Retry preferences', exact: true })
                .waitFor({ timeout: 2000 });
            assert.equal(
                await page.getByRole('button', { name: 'Threaded', exact: true }).count(),
                0,
            );
            await page.evaluate(() => (window.fixture.readFailure = false));
            await page.getByRole('button', { name: 'Retry preferences', exact: true }).click();
            await page.getByRole('button', { name: 'Threaded', exact: true }).waitFor();
            assert.deepEqual(await page.evaluate(() => window.fixture.saves), []);
            assert.deepEqual(errors, []);
            receipts.push({
                surface: 'preferences',
                width,
                case: 'read-error-retry',
                status: 'passed',
            });
        } finally {
            await page.close();
        }
    });
}
