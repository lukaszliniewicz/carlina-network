import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { connectedServices } from './helpers/connected-services.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;
const entry = `
import React,{useState}from'react';import{createRoot}from'react-dom/client';
import{QueryClient,QueryClientProvider}from'@tanstack/react-query';
import{MeetingFormModal}from'./src/features/groups/components/meetings/MeetingFormModal';
import{MeetingDetailModal}from'./src/features/groups/components/meetings/MeetingDetailModal';
import{ArtifactCreator}from'./src/features/groups/components/meetings/MeetingArtifacts';
import ScopedPortal from './src/shared/components/ScopedPortal';
const artifact={id:8,title:'Original document',kind:'agenda',provider:'gdrive',url:'https://example.invalid/document',shared_with_calendar:false};
const base={id:11,title:'Existing meeting',status:'scheduled',start_at:'2026-10-10 12:00:00',timezone:'UTC',duration_minutes:60,storage_provider:'gdrive',gdrive_folder_id:'folder-one',calendar_category_id:7,share_zoom_with_calendar:true,artifacts:[artifact],participants:[]};
function Harness(){const[groupId,setGroupId]=useState(3),[meetingId,setMeetingId]=useState(11),[open,setOpen]=useState(true),[document,setDocument]=useState(artifact),[mounted,setMounted]=useState(true),[meetingPatch,setMeetingPatch]=useState({});
window.changeMeetingData=patch=>setMeetingPatch(current=>({...current,...patch}));window.changeGroup=()=>setGroupId(4);window.changeMeeting=()=>setMeetingId(12);window.changeDocument=patch=>setDocument(d=>({...d,...patch}));window.unmount=()=>setMounted(false);window.remount=()=>{setMounted(true);setOpen(true)};
const group={id:groupId,name:'Group '+groupId,slug:'group-'+groupId,status:'public'},meeting={...base,...meetingPatch,id:meetingId,artifacts:[document]};const surface=new URLSearchParams(location.search).get('surface');
return <><nav style={{position:'fixed',zIndex:20000,top:0,right:0}}><button onClick={()=>setOpen(true)}>Open fixture</button></nav>{mounted&&open&&(surface==='form'?<MeetingFormModal group={group} types={[]} onClose={()=>{window.fixture.closed++;setOpen(false)}}/>:surface==='detail'?<MeetingDetailModal group={group} meeting={meeting} displayTimezone='UTC' isLoading={false} canManage={true} canViewParticipants={new URLSearchParams(location.search).get('participants')==='true'} types={[]} initialTab='documents' onClose={()=>{window.fixture.closed++;setOpen(false)}} onDelete={()=>{}}/>:<ScopedPortal className='network-meeting'><ArtifactCreator group={group} meeting={meeting}/></ScopedPortal>)}</>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false},mutations:{retry:false}}})}><Harness/></QueryClientProvider>);
`;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-meeting-documents-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'meeting-documents-entry.tsx',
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
                name: 'meeting-document-boundaries',
                setup(b) {
                    if (process.env.IARF_MEETING_DOCUMENT_SOURCE)
                        b.onLoad(
                            { filter: /Meeting(FormModal|DetailModal|Artifacts)\.tsx$/ },
                            async ({ path: filename }) => ({
                                contents: await readFile(
                                    path.join(
                                        process.env.IARF_MEETING_DOCUMENT_SOURCE,
                                        path.basename(filename),
                                    ),
                                    'utf8',
                                ),
                                loader: 'tsx',
                                resolveDir: path.dirname(filename),
                            }),
                        );
                    b.onResolve({ filter: /^@\/api\/meetingDrafts$/ }, () => ({
                        path: 'drafts',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        { filter: /^@\/api\/(groups|events|meetingParticipants)$/ },
                        () => ({
                            path: 'api',
                            namespace: 'fixture',
                        }),
                    );
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/lms$/ }, () => ({
                        path: 'lms',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/directory$/ }, () => ({
                        path: 'directory',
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
                            name === 'directory'
                                ? `export const getDirectorySchema=async()=>({filters:[],details:[],member_types:[],defaults:{sort:'active',view:'grid'}});
export const getDirectoryMembers=async()=>({items:[{id:77,name:'Fixture member',mention_name:'fixture-member',avatar_urls:{}}],total:1,page:1,per_page:20,total_pages:1});`
                                : name === 'lms'
                                  ? `export * from ${JSON.stringify(path.join(root, 'src/api/lms.ts'))};export const getLmsSettings=async()=>(${JSON.stringify(connectedServices)});`
                                  : name === 'drafts'
                                    ? `const pending=(...args)=>new Promise((resolve,reject)=>window.fixture.meetings.push({args,resolve,reject}));export const createMeetingDraft=(group,payload,key)=>pending(group,payload,key).then(result=>({id:result.id,group_id:group,revision:1,state:'draft',payload,updated_at:new Date().toISOString()}));export const saveMeetingDraft=(group,id,revision,payload)=>pending(group,payload).then(()=>({id,group_id:group,revision:revision+1,state:'draft',payload}));export const createMeetingDraftDocument=async()=>{throw new Error('Unexpected document creation in this fixture')};export const getMeetingDraft=async()=>({});export const previewMeetingDraft=async()=>({});export const publishMeetingDraft=async()=>({});export const getMeetingDraftPublication=async()=>({});export const retryMeetingDraftPublication=async()=>({});export const resolveMeetingDraftPublication=async()=>({});`
                                    : name === 'feedback'
                                      ? `const notice=(level,message)=>window.fixture.notices.push({level,message});export const toast={error:m=>notice('error',m),success:m=>notice('success',m),warning:m=>notice('warning',m)};export const promptDialog=async()=>null;export const confirmDialog=async args=>{window.fixture.confirmations.push(args);return window.fixture.confirmAnswer};`
                                      : `export * from ${JSON.stringify(path.join(root, 'src/api/index.ts'))};export{default}from ${JSON.stringify(path.join(root, 'src/api/index.ts'))};
const pending=(kind,args)=>new Promise((resolve,reject)=>window.fixture[kind].push({args,resolve,reject}));
export const searchMeetingGDrive=(...args)=>pending('searches',args);export const createMeetingArtifact=(...args)=>pending('creates',args);export const updateMeetingArtifact=(...args)=>pending('updates',args);export const uploadMeetingArtifact=(...args)=>pending('uploads',args);export const getGroupSettings=async()=>{window.fixture.settingsReads++;return {gdrive_folders:[{id:'folder-one',name:'Meetings'}]}};export const getCalCategories=async()=>{window.fixture.categoryReads++;return [{id:7,category_name:'Group category'}]};export const getGroupDocs=async()=>[{id:'folder-file',name:'Folder document',type:'file'}];
export const updateGroupMeeting=(...args)=>pending('writes',args);export const publishMeetingToCalendar=(...args)=>pending('publishes',args);export const syncMeetingCalendar=(...args)=>pending('syncs',args);export const unpublishMeetingCalendar=(...args)=>pending('unpublishes',args);export const republishGroupMeetingActivity=(...args)=>pending('republishes',args);export const setMeetingParticipants=(...args)=>pending('participantWrites',args);export const getMeetingParticipants=async()=>[];`,
                    }));
                },
            },
        ],
    });
    const assets = path.join(
        process.env.IARF_MEETING_DOCUMENT_DIST || path.join(root, 'dist'),
        'assets',
    );
    const names = await readdir(assets);
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (
                url.pathname.startsWith('/assets/') &&
                names.includes(path.basename(url.pathname))
            ) {
                res.setHeader(
                    'Content-Type',
                    url.pathname.endsWith('.css') ? 'text/css' : 'font/woff2',
                );
                res.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            if (url.pathname.startsWith('/wp-json/iarf/v1/attendance/')) {
                res.statusCode = 404;
                res.setHeader('Content-Type', 'application/json');
                res.end('{"code":"attendance_not_found","message":"Not found."}');
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names
                    .filter((n) => n.endsWith('.css') && !n.startsWith('shell-'))
                    .map((n) => `<link rel="stylesheet" href="/assets/${n}">`)
                    .join(
                        '',
                    )}</head><body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={root:'/wp-json/',user_id:42,app_root:'/network'};window.fixture={searches:[],creates:[],meetings:[],updates:[],uploads:[],notices:[],closed:0,writes:[],publishes:[],syncs:[],unpublishes:[],republishes:[],participantWrites:[],confirmations:[],confirmAnswer:true,settingsReads:0,categoryReads:0};</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});
async function fixture(surface, width = 1280, participants = false) {
    const page = await browser.newPage({ viewport: { width, height: 1000 } });
    // A limit catches a step that never happens, not a slow one: with two gates running, this
    // file takes over twice as long as alone, and a 2 s limit failed it at random.
    page.setDefaultTimeout(10_000);
    page.setDefaultNavigationTimeout(10_000);
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.route('**/wp-json/buddypress/v1/members**', (route) =>
        route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify([
                { id: 77, name: 'Fixture member', mention_name: 'fixture-member' },
            ]),
        }),
    );
    await page.goto(`${origin}/?surface=${surface}&participants=${participants}`, {
        waitUntil: 'domcontentloaded',
    });
    await page.waitForFunction(() => typeof window.changeGroup === 'function');
    if (surface === 'form') {
        await page.getByLabel('Set a date and time', { exact: true }).check();
        await page
            .locator('details')
            .filter({ hasText: 'Optional: storage and materials' })
            .locator('summary')
            .click();
    }
    if (surface === 'detail')
        await page.getByRole('button', { name: 'Manage documents', exact: true }).click();
    return { page, errors };
}
const sourceSelect = (page) =>
    page.locator('select').filter({ has: page.locator('option[value="drive_copy"]') });
const searchInput = (page) => page.getByPlaceholder('Search Google Drive files...');
async function search(page, query) {
    await searchInput(page).fill(query);
    await searchInput(page).press('Enter');
}
const settle = (page) =>
    page.evaluate(
        () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))),
    );
async function resolveSearch(page, index, name, fail = false) {
    await page.evaluate(
        ({ index, name, fail }) => {
            const r = window.fixture.searches[index];
            fail
                ? r.reject(new Error(name))
                : r.resolve([
                      {
                          id: name.toLowerCase(),
                          name,
                          url: 'https://example.invalid/' + name,
                          mime: 'application/vnd.google-apps.document',
                      },
                  ]);
        },
        { index, name, fail },
    );
    await settle(page);
}
async function close(page, errors) {
    assert.deepEqual(errors, [], 'Mounted consumer has no runtime errors');
    await page.close();
}

for (const surface of ['form', 'creator']) {
    test(`${surface}: source changes retire a pending Drive search`, async () => {
        const { page, errors } = await fixture(surface);
        await sourceSelect(page).selectOption('drive_copy');
        await search(page, 'old');
        await page.waitForFunction(() => window.fixture.searches.length === 1);
        await sourceSelect(page).selectOption('external');
        await sourceSelect(page).selectOption('drive_copy');
        await resolveSearch(page, 0, 'Stale result');
        assert.equal(await page.getByText('Stale result', { exact: true }).count(), 0);
        assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
        await close(page, errors);
    });
    test(`${surface}: latest query wins and duplicate Enter does not issue a request`, async () => {
        const { page, errors } = await fixture(surface);
        await sourceSelect(page).selectOption('drive_copy');
        await search(page, 'first');
        await page.waitForFunction(() => window.fixture.searches.length === 1);
        await searchInput(page).press('Enter');
        await settle(page);
        assert.equal(
            await page.evaluate(() => window.fixture.searches.length),
            1,
            'Same pending query is not repeated',
        );
        await search(page, 'second');
        await page.waitForFunction(() => window.fixture.searches.length === 2);
        await resolveSearch(page, 1, 'Latest result');
        await resolveSearch(page, 0, 'Old result');
        await page.getByText('Latest result', { exact: true }).waitFor();
        assert.equal(await page.getByText('Latest result', { exact: true }).count(), 1);
        assert.equal(await page.getByText('Old result', { exact: true }).count(), 0);
        await close(page, errors);
    });
    test(`${surface}: retired search errors stay quiet; live failures can retry`, async () => {
        const { page, errors } = await fixture(surface);
        await sourceSelect(page).selectOption('drive_copy');
        await search(page, 'retired');
        await page.waitForFunction(() => window.fixture.searches.length === 1);
        await sourceSelect(page).selectOption('external');
        await resolveSearch(page, 0, 'old failure', true);
        assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
        await sourceSelect(page).selectOption('drive_copy');
        await search(page, 'retry');
        await page.waitForFunction(() => window.fixture.searches.length === 2);
        await resolveSearch(page, 1, 'live failure', true);
        await page.waitForFunction(() => window.fixture.notices.some((n) => n.level === 'error'));
        assert.equal(
            await page.evaluate(
                () => window.fixture.notices.filter((n) => n.level === 'error').length,
            ),
            1,
        );
        await searchInput(page).press('Enter');
        await page.waitForFunction(() => window.fixture.searches.length === 3);
        await resolveSearch(page, 2, 'Recovered result');
        await page.getByText('Recovered result', { exact: true }).waitFor();
        assert.equal(await page.getByText('Recovered result', { exact: true }).count(), 1);
        await close(page, errors);
    });
    test(`${surface}: unmounted searches cannot affect a fresh owner`, async () => {
        const { page, errors } = await fixture(surface);
        await sourceSelect(page).selectOption('drive_copy');
        await search(page, 'old owner');
        await page.waitForFunction(() => window.fixture.searches.length === 1);
        await page.evaluate(() => window.unmount());
        await settle(page);
        await resolveSearch(page, 0, 'unmounted error', true);
        assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
        await close(page, errors);
    });
}
test('document edits survive metadata refetch and require reviewing observed changes', async () => {
    const { page, errors } = await fixture('detail');
    const field = page.locator('input').filter({ visible: true }).first();
    await field.fill('My unsaved title');
    await page.evaluate(() => window.changeDocument({ title: 'Remote title' }));
    await settle(page);
    assert.equal(await field.inputValue(), 'My unsaved title');
    assert.equal(
        await page.getByRole('button', { name: 'Save document', exact: true }).isDisabled(),
        true,
    );
    await page.getByRole('button', { name: 'Discard draft and reload', exact: true }).click();
    assert.equal(await field.inputValue(), 'Remote title');
    await close(page, errors);
});
test('clean document edits follow refetch; save submits the intended document', async () => {
    const { page, errors } = await fixture('detail');
    const field = page.locator('input').filter({ visible: true }).first();
    await page.evaluate(() => window.changeDocument({ title: 'Fresh title' }));
    await settle(page);
    assert.equal(await field.inputValue(), 'Fresh title');
    await field.fill('Saved title');
    await page.getByRole('button', { name: 'Save document', exact: true }).click();
    await page.waitForFunction(() => window.fixture.updates.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.updates[0].args), [
        3,
        11,
        8,
        { title: 'Saved title', kind: 'agenda', shared_with_calendar: false },
    ]);
    await page.evaluate(() => {
        window.changeDocument({ title: 'Saved title' });
        window.fixture.updates[0].resolve({ success: true });
    });
    await settle(page);
    assert.equal(
        await page.getByRole('button', { name: 'Save document', exact: true }).isDisabled(),
        true,
    );
    await close(page, errors);
});
test('meeting creation response cannot close another group draft', async () => {
    const { page, errors } = await fixture('form');
    await page.getByLabel('Meeting title', { exact: true }).fill('Original group meeting');
    await page.locator('input[type="datetime-local"]').fill('2026-10-10T12:00');
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.waitForFunction(() => window.fixture.meetings.length === 1);
    await settle(page);
    assert.equal(await page.getByLabel('Meeting title', { exact: true }).isDisabled(), true);
    assert.equal(await page.evaluate(() => window.fixture.meetings[0].args[0]), 3);
    await page.evaluate(() => window.changeGroup());
    await settle(page);
    await page.getByLabel('Set a date and time', { exact: true }).check();
    await page.getByLabel('Meeting title', { exact: true }).fill('New group draft');
    await page.evaluate(() => window.fixture.meetings[0].resolve({ id: 22 }));
    await settle(page);
    assert.equal(
        await page.getByLabel('Meeting title', { exact: true }).inputValue(),
        'New group draft',
    );
    assert.equal(await page.evaluate(() => window.fixture.closed), 0);
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});
test('artifact creation snapshots its target and does not clear a different meeting draft', async () => {
    const { page, errors } = await fixture('creator');
    await page.getByPlaceholder('Title', { exact: true }).fill('Old meeting document');
    await page.getByRole('button', { name: 'Add material', exact: true }).click();
    await page.waitForFunction(() => window.fixture.creates.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.creates[0].args), [
        3,
        11,
        {
            kind: 'minutes',
            title: 'Old meeting document',
            shared_with_calendar: false,
            create_google_file: true,
            google_type: 'doc',
        },
    ]);
    await page.evaluate(() => window.changeMeeting());
    await settle(page);
    await page.getByPlaceholder('Title', { exact: true }).fill('New meeting draft');
    await page.evaluate(() => window.fixture.creates[0].resolve({ id: 91 }));
    await settle(page);
    assert.equal(
        await page.getByPlaceholder('Title', { exact: true }).inputValue(),
        'New meeting draft',
    );
    await close(page, errors);
});

for (const [source, flags] of [
    ['drive_copy', {}],
    ['drive_shortcut', { create_shortcut: true }],
    ['drive_link', { link_existing: true }],
    ['folder_file', { link_existing: true }],
]) {
    test(`document creation preserves ${source} request semantics`, async () => {
        const { page, errors } = await fixture('creator');
        await sourceSelect(page).selectOption(source);
        if (source === 'folder_file')
            await page.getByRole('button', { name: 'Select', exact: true }).click();
        else {
            await search(page, 'chosen');
            await page.waitForFunction(() => window.fixture.searches.length === 1);
            await resolveSearch(page, 0, 'Chosen document');
            await page.getByRole('button', { name: 'Select', exact: true }).click();
        }
        await page.getByRole('button', { name: 'Add material', exact: true }).click();
        await page.waitForFunction(() => window.fixture.creates.length === 1);
        assert.deepEqual(await page.evaluate(() => window.fixture.creates[0].args), [
            3,
            11,
            {
                kind: 'minutes',
                title: source === 'folder_file' ? 'Folder document' : 'Chosen document',
                shared_with_calendar: false,
                gdrive_file_id: source === 'folder_file' ? 'folder-file' : 'chosen document',
                ...flags,
            },
        ]);
        await page.evaluate(() => window.fixture.creates[0].resolve({ id: 91 }));
        await settle(page);
        assert.equal(await page.getByPlaceholder('Title', { exact: true }).inputValue(), '');
        await close(page, errors);
    });
}
test('external document submission and pending controls preserve its payload', async () => {
    const { page, errors } = await fixture('creator');
    await sourceSelect(page).selectOption('external');
    await page.getByPlaceholder('Title', { exact: true }).fill('Reference');
    await page.getByPlaceholder('https://...').fill('https://example.invalid/reference');
    await page.getByRole('button', { name: 'Add material', exact: true }).click();
    await page.waitForFunction(() => window.fixture.creates.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.creates[0].args), [
        3,
        11,
        {
            kind: 'minutes',
            title: 'Reference',
            shared_with_calendar: false,
            provider: 'external',
            url: 'https://example.invalid/reference',
        },
    ]);
    await settle(page);
    assert.equal(await page.getByPlaceholder('Title', { exact: true }).isDisabled(), true);
    await page.evaluate(() => window.fixture.creates[0].reject(new Error('failed external write')));
    await settle(page);
    assert.equal(await page.getByPlaceholder('Title', { exact: true }).inputValue(), 'Reference');
    assert.equal(await page.getByPlaceholder('Title', { exact: true }).isDisabled(), false);
    assert.equal(
        await page.evaluate(() => window.fixture.notices.filter((n) => n.level === 'error').length),
        1,
    );
    await close(page, errors);
});
test('upload captures the original document owner and options', async () => {
    const { page, errors } = await fixture('creator');
    await sourceSelect(page).selectOption('upload');
    await page.getByPlaceholder('Title', { exact: true }).fill('Uploaded minutes');
    await page.locator('input[type="file"]').setInputFiles({
        name: 'minutes.txt',
        mimeType: 'text/plain',
        buffer: Buffer.from('minutes'),
    });
    await page.waitForFunction(() => window.fixture.uploads.length === 1);
    assert.deepEqual(
        await page.evaluate(() => {
            const [group, meeting, file, draft] = window.fixture.uploads[0].args;
            return {
                group,
                meeting,
                name: file.name,
                title: draft.title,
                kind: draft.kind,
                provider: draft.provider,
                shared: draft.shared_with_calendar,
            };
        }),
        {
            group: 3,
            meeting: 11,
            name: 'minutes.txt',
            title: 'Uploaded minutes',
            kind: 'minutes',
            provider: 'gdrive',
            shared: false,
        },
    );
    await page.evaluate(() => window.changeMeeting());
    await settle(page);
    await page.getByPlaceholder('Title', { exact: true }).fill('Next owner');
    await page.evaluate(() => window.fixture.uploads[0].reject(new Error('retired upload')));
    await settle(page);
    assert.equal(await page.getByPlaceholder('Title', { exact: true }).inputValue(), 'Next owner');
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});
test('staged document reaches the meeting creation payload', async () => {
    const { page, errors } = await fixture('form');
    await page.getByPlaceholder('e.g. Meeting Agenda').fill('Explicit agenda');
    await page.getByRole('button', { name: 'Add Document to List', exact: true }).click();
    await page.getByLabel('Meeting title', { exact: true }).fill('Meeting with agenda');
    await page.locator('input[type="datetime-local"]').fill('2026-10-10T12:00');
    await page.getByRole('button', { name: 'Save draft', exact: true }).click();
    await page.waitForFunction(() => window.fixture.meetings.length === 1);
    const [group, payload] = await page.evaluate(() => window.fixture.meetings[0].args);
    assert.equal(group, 3);
    assert.equal(payload.title, 'Meeting with agenda');
    assert.equal(payload.create_agenda, false);
    assert.deepEqual(payload.artifacts, [
        {
            kind: 'agenda',
            title: 'Explicit agenda',
            gdrive_file_id: '',
            url: '',
            create_shortcut: false,
            link_existing: false,
            create_google_file: true,
            provider: 'gdrive',
            shared_with_calendar: false,
        },
    ]);
    await page.evaluate(() => window.fixture.meetings[0].resolve({ id: 22 }));
    await settle(page);
    assert.equal(await page.evaluate(() => window.fixture.closed), 0);
    assert.equal(
        await page.evaluate(
            () => window.fixture.notices.filter((n) => n.level === 'success').length,
        ),
        0,
    );
    await close(page, errors);
});

for (const width of [1280, 390]) {
    for (const surface of ['form', 'detail', 'creator']) {
        test(`${surface}: document workspace fits ${width}px`, async () => {
            const { page, errors } = await fixture(surface, width);
            if (surface === 'detail') {
                await page.getByLabel('Document title', { exact: true }).fill('My unsaved title');
                await page.evaluate(() => window.changeDocument({ title: 'Remote title' }));
                await page
                    .getByRole('button', { name: 'Discard draft and reload', exact: true })
                    .waitFor();
            } else {
                await sourceSelect(page).selectOption('drive_copy');
                await search(page, 'document');
                await page.waitForFunction(() => window.fixture.searches.length === 1);
                await resolveSearch(page, 0, 'A meeting document with a descriptive title');
            }
            await settle(page);
            const dimensions = await page.evaluate(() => ({
                width: innerWidth,
                scroll: document.documentElement.scrollWidth,
            }));
            assert.ok(dimensions.scroll <= dimensions.width, JSON.stringify(dimensions));
            if (process.env.IARF_MEETING_DOCUMENT_SCREENSHOTS)
                await page.screenshot({
                    path: path.join(
                        process.env.IARF_MEETING_DOCUMENT_SCREENSHOTS,
                        `${surface}-${width}.png`,
                    ),
                    fullPage: true,
                });
            await close(page, errors);
        });
    }
}

test('same-turn meeting submissions share one command and failed writes retain the draft', async () => {
    const { page, errors } = await fixture('form');
    await page.getByLabel('Meeting title', { exact: true }).fill('Retained draft');
    await page.locator('input[type="datetime-local"]').fill('2026-10-10T12:00');
    await page.getByRole('button', { name: 'Save draft', exact: true }).evaluate((button) => {
        button.click();
        button.click();
    });
    await page.waitForFunction(() => window.fixture.meetings.length === 1);
    await settle(page);
    assert.equal(await page.getByLabel('Meeting title', { exact: true }).isDisabled(), true);
    await page.keyboard.press('Escape');
    assert.equal(await page.evaluate(() => window.fixture.closed), 0);
    await page.evaluate(() => window.fixture.meetings[0].reject(new Error('failed meeting write')));
    await settle(page);
    assert.equal(
        await page.getByLabel('Meeting title', { exact: true }).inputValue(),
        'Retained draft',
    );
    assert.equal(await page.getByLabel('Meeting title', { exact: true }).isDisabled(), false);
    assert.equal(
        await page.evaluate(() => window.fixture.notices.filter((n) => n.level === 'error').length),
        0,
    );
    await close(page, errors);
});

async function editor(tab) {
    const result = await fixture('detail');
    await result.page.getByRole('tab', { name: tab, exact: true }).click();
    await result.page.getByRole('button', { name: 'Edit', exact: true }).click();
    return result;
}
for (const width of [1280, 390]) {
    test(`create actions do not obscure the focused Drive input at ${width}px`, async () => {
        const { page, errors } = await fixture('form', width);
        await sourceSelect(page).selectOption('drive_copy');
        await searchInput(page).fill('visible focus');
        await settle(page);
        const field = await searchInput(page).boundingBox();
        const footer = await page
            .getByRole('button', { name: 'Save draft', exact: true })
            .evaluate((button) => {
                const rect = button.closest('footer').getBoundingClientRect();
                return { top: rect.top, bottom: rect.bottom };
            });
        const ancestors = await searchInput(page).evaluate((input) => {
            const rows = [];
            for (let element = input; element && rows.length < 9; element = element.parentElement) {
                const rect = element.getBoundingClientRect(),
                    css = getComputedStyle(element);
                rows.push({
                    tag: element.tagName,
                    classes: element.className,
                    top: rect.top,
                    bottom: rect.bottom,
                    height: css.height,
                    shrink: css.flexShrink,
                    overflow: css.overflowY,
                    scrollTop: element.scrollTop,
                    scrollHeight: element.scrollHeight,
                    clientHeight: element.clientHeight,
                });
            }
            return rows;
        });
        if (process.env.IARF_MEETING_WORKSPACE_SCREENSHOTS)
            await page.screenshot({
                path: path.join(
                    process.env.IARF_MEETING_WORKSPACE_SCREENSHOTS,
                    `form-focus-${width}.png`,
                ),
            });
        assert.ok(
            field.y + field.height <= footer.top,
            JSON.stringify({ field, footer, ancestors }),
        );
        assert.ok(footer.bottom <= 1000);
        const heading = await page
            .getByRole('heading', { name: 'New meeting', exact: true })
            .boundingBox();
        const dialog = await page.getByRole('dialog').boundingBox();
        assert.ok(heading.y >= dialog.y + 1, JSON.stringify({ heading, dialog }));
        assert.equal(
            await searchInput(page).evaluate((input) => document.activeElement === input),
            true,
        );
        await close(page, errors);
    });
}
test('overview clean drafts follow changed source metadata', async () => {
    const { page, errors } = await editor('Overview');
    const field = page.locator('input[required]');
    await page.evaluate(() => window.changeMeetingData({ title: 'Fresh meeting title' }));
    await settle(page);
    assert.equal(await field.inputValue(), 'Fresh meeting title');
    await close(page, errors);
});
test('overview dirty drafts preserve edits and require review after source changes', async () => {
    const { page, errors } = await editor('Overview');
    const field = page.locator('input[required]');
    await field.fill('Unsaved overview');
    await page.evaluate(() => window.changeMeetingData({ title: 'Remote overview' }));
    await settle(page);
    assert.equal(await field.inputValue(), 'Unsaved overview');
    assert.equal(
        await page.getByRole('button', { name: 'Save changes', exact: true }).isDisabled(),
        true,
    );
    await page.getByRole('button', { name: 'Discard draft and reload', exact: true }).click();
    assert.equal(await field.inputValue(), 'Remote overview');
    await close(page, errors);
});
test('settings preserve dirty intent across an observed configuration change', async () => {
    const { page, errors } = await editor('Settings');
    const storage = page.locator('select').filter({ has: page.locator('option[value="local"]') });
    await storage.selectOption('local');
    await page.evaluate(() => window.changeMeetingData({ calendar_audience: 'public' }));
    await settle(page);
    assert.equal(await storage.inputValue(), 'local');
    assert.equal(
        await page.getByRole('button', { name: 'Save changes', exact: true }).isDisabled(),
        true,
    );
    await page.getByRole('button', { name: 'Discard draft and reload', exact: true }).click();
    assert.equal(await storage.inputValue(), 'gdrive');
    await close(page, errors);
});
test('scheduling clean drafts follow the updated date and preserve its write payload', async () => {
    const { page, errors } = await editor('Scheduling');
    await page.evaluate(() => window.changeMeetingData({ start_at: '2026-10-12 13:00:00' }));
    await settle(page);
    assert.equal(
        await page.locator('input[type="datetime-local"]').inputValue(),
        '2026-10-12T13:00',
    );
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await page.waitForFunction(() => window.fixture.writes.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.writes[0].args), [
        3,
        11,
        {
            start_at: '2026-10-12T13:00:00.000Z',
            timezone: 'UTC',
            duration_minutes: 60,
            zoom_join_url: '',
            zoom_passcode: '',
            generate_zoom: false,
            send_schedule_notification: false,
        },
    ]);
    await page.evaluate(() => window.fixture.writes[0].resolve({ id: 11 }));
    await settle(page);
    await close(page, errors);
});
test('dirty editor navigation asks before discarding its draft', async () => {
    const { page, errors } = await editor('Overview');
    await page.locator('input[required]').fill('Keep this draft');
    await page.evaluate(() => {
        window.fixture.confirmAnswer = false;
    });
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    await settle(page);
    assert.equal(await page.locator('input[required]').inputValue(), 'Keep this draft');
    assert.equal(await page.evaluate(() => window.fixture.confirmations.length), 1);
    await page.getByRole('button', { name: 'Close meeting', exact: true }).click();
    await settle(page);
    assert.equal(await page.evaluate(() => window.fixture.closed), 0);
    await page.evaluate(() => {
        window.fixture.confirmAnswer = true;
    });
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    await page.getByRole('button', { name: 'Edit', exact: true }).waitFor();
    await close(page, errors);
});
test('late overview acknowledgement cannot close another meeting editor', async () => {
    const { page, errors } = await editor('Overview');
    await page.locator('input[required]').fill('Original meeting write');
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await page.waitForFunction(() => window.fixture.writes.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.writes[0].args), [
        3,
        11,
        { title: 'Original meeting write', type_id: 0, announcement: '', description: '' },
    ]);
    await settle(page);
    assert.equal(await page.locator('input[required]').isDisabled(), true);
    await page.evaluate(() => window.changeMeeting());
    await settle(page);
    await page.getByRole('tab', { name: 'Overview', exact: true }).click();
    await page.getByRole('button', { name: 'Edit', exact: true }).click();
    await page.locator('input[required]').fill('New meeting draft');
    await page.evaluate(() => window.fixture.writes[0].resolve({ id: 11 }));
    await settle(page);
    assert.equal(await page.locator('input[required]').inputValue(), 'New meeting draft');
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});
test('calendar and republish commands share one pending owner', async () => {
    const { page, errors } = await fixture('detail');
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    await page
        .getByRole('button', { name: 'Publish for members', exact: true })
        .evaluate((button) => {
            button.click();
            const other = [...document.querySelectorAll('button')].find(
                (b) => b.textContent.trim() === 'Republish',
            );
            other.click();
        });
    await page.waitForFunction(() => window.fixture.publishes.length === 1);
    await settle(page);
    assert.equal(await page.evaluate(() => window.fixture.republishes.length), 0);
    assert.deepEqual(await page.evaluate(() => window.fixture.publishes[0].args), [
        3,
        11,
        {
            calendar_audience: 'network_members',
            share_zoom_with_calendar: true,
            calendar_category_id: 7,
        },
    ]);
    await page.evaluate(() => window.changeMeeting());
    await settle(page);
    await page.evaluate(() =>
        window.fixture.publishes[0].reject(new Error('retired calendar failure')),
    );
    await settle(page);
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});
test('republish email captures subject and occurrence identity and retires old errors', async () => {
    const { page, errors } = await fixture('detail');
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    await page
        .getByPlaceholder('e.g. Meeting reminder: Q3 planning (Working group)')
        .fill('Captured reminder');
    await page.getByRole('button', { name: 'Republish and email', exact: true }).click();
    await page.waitForFunction(() => window.fixture.republishes.length === 1);
    const [group, meeting, payload] = await page.evaluate(() => window.fixture.republishes[0].args);
    assert.equal(group, 3);
    assert.equal(meeting, 11);
    assert.equal(payload.send_email_notifications, true);
    assert.equal(payload.notification_subject, 'Captured reminder');
    assert.ok(
        typeof payload.notification_occurrence_key === 'string' &&
            payload.notification_occurrence_key.length > 0,
    );
    await page.evaluate(() => window.changeGroup());
    await settle(page);
    await page.evaluate(() =>
        window.fixture.republishes[0].reject(new Error('retired reminder failure')),
    );
    await settle(page);
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});

test('workspace settings reads wait for intent and the reminder draft survives tab changes', async () => {
    const { page, errors } = await fixture('detail');
    await settle(page);
    assert.deepEqual(
        await page.evaluate(() => ({
            settings: window.fixture.settingsReads,
            categories: window.fixture.categoryReads,
        })),
        { settings: 0, categories: 0 },
    );
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    await page.waitForFunction(
        () => window.fixture.settingsReads === 1 && window.fixture.categoryReads === 1,
    );
    await page
        .getByPlaceholder('e.g. Meeting reminder: Q3 planning (Working group)')
        .fill('Keep reminder intent');
    await page.getByRole('tab', { name: 'Overview', exact: true }).click();
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    assert.equal(
        await page
            .getByPlaceholder('e.g. Meeting reminder: Q3 planning (Working group)')
            .inputValue(),
        'Keep reminder intent',
    );
    assert.deepEqual(
        await page.evaluate(() => ({
            settings: window.fixture.settingsReads,
            categories: window.fixture.categoryReads,
        })),
        { settings: 1, categories: 1 },
    );
    await close(page, errors);
});

for (const [buttonName, queue] of [
    ['Sync calendar', 'syncs'],
    ['Unpublish', 'unpublishes'],
]) {
    test(`${buttonName} captures its original meeting target`, async () => {
        const { page, errors } = await fixture('detail');
        await page.evaluate(() => window.changeMeetingData({ calendar_event_id: 88 }));
        await page.getByRole('tab', { name: 'Settings', exact: true }).click();
        await page.getByRole('button', { name: buttonName, exact: true }).click();
        await page.waitForFunction((queue) => window.fixture[queue].length === 1, queue);
        assert.deepEqual(
            await page.evaluate((queue) => window.fixture[queue][0].args, queue),
            [3, 11],
        );
        await page.evaluate(() => window.changeMeeting());
        await settle(page);
        await page.evaluate((queue) => window.fixture[queue][0].resolve({ id: 11 }), queue);
        await settle(page);
        assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
        await close(page, errors);
    });
}
test('participant replacement receives selected identities and retires its old acknowledgement', async () => {
    const { page, errors } = await fixture('detail', 1280, true);
    await page.getByRole('tab', { name: /Participants/ }).click();
    await page.getByRole('button', { name: 'Manage participants', exact: true }).click();
    await page.getByRole('button', { name: 'Add participants', exact: true }).click();
    await page.getByText('Fixture member', { exact: true }).click();
    await page.getByRole('button', { name: 'Continue', exact: true }).click();
    await page.getByRole('button', { name: 'Save participants', exact: true }).click();
    await page.waitForFunction(() => window.fixture.participantWrites.length === 1);
    assert.deepEqual(await page.evaluate(() => window.fixture.participantWrites[0].args), [
        3,
        11,
        [77],
        'group',
    ]);
    await page.evaluate(() => window.changeMeeting());
    await settle(page);
    await page.evaluate(() => window.fixture.participantWrites[0].resolve([]));
    await settle(page);
    assert.deepEqual(await page.evaluate(() => window.fixture.notices), []);
    await close(page, errors);
});

test('failed scheduling writes retain the selected timezone and values for retry', async () => {
    const { page, errors } = await editor('Scheduling');
    const timezone = page.getByRole('combobox', { name: /Timezone/ });
    await timezone.fill('Warsaw');
    await page.getByRole('option').filter({ hasText: 'Europe/Warsaw' }).click();
    await page.locator('input[type="datetime-local"]').fill('2026-10-12T15:00');
    await page.getByRole('button', { name: 'Save changes', exact: true }).evaluate((button) => {
        button.click();
        button.click();
    });
    await page.waitForFunction(() => window.fixture.writes.length === 1);
    const original = await page.evaluate(() => window.fixture.writes[0].args);
    assert.equal(original[2].timezone, 'Europe/Warsaw');
    assert.equal(original[2].start_at, '2026-10-12T13:00:00.000Z');
    await settle(page);
    await page.getByRole('tab', { name: 'Settings', exact: true }).click();
    assert.equal(await timezone.isDisabled(), true);
    assert.equal(
        await page.getByRole('button', { name: 'Close meeting', exact: true }).isDisabled(),
        true,
    );
    await page.evaluate(() => window.fixture.writes[0].reject(new Error('current write failed')));
    await settle(page);
    assert.match(await timezone.inputValue(), /Warsaw/);
    assert.equal(
        await page.locator('input[type="datetime-local"]').inputValue(),
        '2026-10-12T15:00',
    );
    assert.equal(
        await page.evaluate(() => window.fixture.notices.filter((n) => n.level === 'error').length),
        1,
    );
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await page.waitForFunction(() => window.fixture.writes.length === 2);
    assert.deepEqual(await page.evaluate(() => window.fixture.writes[1].args), original);
    await page.evaluate(() => window.fixture.writes[1].resolve({ id: 11 }));
    await page.getByRole('button', { name: 'Edit', exact: true }).waitFor();
    await close(page, errors);
});
for (const width of [1280, 390]) {
    test(`overview conflict fits ${width}px and leaves the draft readable`, async () => {
        const { page, errors } = await fixture('detail', width);
        await page.getByRole('tab', { name: 'Overview', exact: true }).click();
        await page.getByRole('button', { name: 'Edit', exact: true }).click();
        await page.locator('input[required]').fill('Preserved meeting draft');
        await page.evaluate(() => window.changeMeetingData({ title: 'Updated server title' }));
        await settle(page);
        assert.equal(await page.locator('input[required]').inputValue(), 'Preserved meeting draft');
        assert.equal(
            await page.getByRole('button', { name: 'Save changes', exact: true }).isDisabled(),
            true,
        );
        assert.match(await page.getByRole('status').innerText(), /Your draft is preserved/);
        assert.ok(
            await page
                .getByRole('dialog')
                .evaluate((dialog) => dialog.scrollWidth <= dialog.clientWidth + 1),
        );
        if (process.env.IARF_MEETING_WORKSPACE_SCREENSHOTS)
            await page.screenshot({
                path: path.join(
                    process.env.IARF_MEETING_WORKSPACE_SCREENSHOTS,
                    `overview-conflict-${width}.png`,
                ),
            });
        await close(page, errors);
    });
}
