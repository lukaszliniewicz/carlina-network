import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';

const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-authoring-'));
    await build({
        stdin: {
            contents: `
import React from 'react';import {createRoot} from 'react-dom/client';
import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
import {useCourseAuthoringCommands} from './src/features/lms/pages/CourseWizard/useCourseAuthoringCommands';
import {normalizeAttachmentForWrite,normalizeSyllabusItemForWrite,prepareDraftCoursePayload} from './src/features/lms/pages/CourseWizard/courseAuthoringPayloads';
window.payloads={normalizeAttachmentForWrite,normalizeSyllabusItemForWrite,prepareDraftCoursePayload};
window.calls=[];window.outcomes=[];window.notices=[];
const client=new QueryClient({defaultOptions:{mutations:{retry:false}}});
function App(){const [courseId,setCourseId]=React.useState(window.scenario.courseId===undefined?42:window.scenario.courseId);const [revision,setRevision]=React.useState(7);
const success=name=>(...args)=>window.outcomes.push([name,...structuredClone(args.slice(0,name==='basic'||name==='settings'?2:1))]);
const commands=useCourseAuthoringCommands({courseId,contentRevision:revision,onCreated:success('created'),onBasicSaved:success('basic'),onSettingsSaved:success('settings'),onDeleted:()=>window.outcomes.push(['deleted']),onSyllabusSaved:success('syllabus')});
window.commands=commands;
return <><button onClick={()=>{setCourseId(99);setRevision(88)}}>Switch fixture course</button><output aria-label="Pending">{String(Object.values(commands).some(command=>command.isPending))}</output></>}
createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><App/></QueryClientProvider>);`,
            resolveDir: root,
            sourcefile: 'course-authoring-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'authoring-boundaries',
                setup(b) {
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
const invoke=async(name,id,payload)=>{
window.calls.push([name,id,structuredClone(payload)]);
if(window.scenario.fail===name)throw Object.assign(Error('Draft changed'),{isAxiosError:true,response:{status:409,data:{message:'Draft changed'}}});
if(name==='preview'&&window.scenario.deferPreview)await new Promise(resolve=>window.finishPreview=resolve);
if(name==='preview')return window.scenario.preview||{summary:{delete:0},content_revision:9,current_revision:'syllabus-hash'};
return {id:42,slug:'fixture-course',success:true,content_revision:10,warnings:window.scenario.warnings||[]};
};
export const createCourse=payload=>invoke('create',null,payload);
export const updateCourse=(id,payload)=>invoke('update',id,payload);
export const deleteCourse=id=>invoke('delete',id,null);
export const previewCourseSyllabus=(id,payload)=>invoke('preview',id,payload);
export const updateCourseSyllabus=(id,payload)=>invoke('syllabus',id,payload);
`
                                : `export const toast={error:m=>window.notices.push(['error',m])};export const confirmDialog=async options=>{window.calls.push(['confirm',null,options]);if(window.scenario.deferConfirm)await new Promise(resolve=>window.finishConfirm=resolve);return window.scenario.confirm!==false};`,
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
                : `<!doctype html><html lang="en"><head><title>Authoring command fixture</title></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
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
async function withPage(scenario, run) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.addInitScript((scenario) => {
            window.scenario = scenario;
            window.IARF_Settings = {};
        }, scenario);
        await page.goto(origin);
        await page.getByLabel('Pending').waitFor();
        await run(page);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
}
const input = { title: 'Author draft', status: 'published', contributors: [], organisers: [] };
const syllabus = { items: [{ id: 11, title: 'A session' }], course_materials: [] };
async function invoke(page, name, data) {
    return page.evaluate(
        async ({ name, data }) => {
            try {
                await window.commands[name].mutateAsync(data);
                return { ok: true };
            } catch (error) {
                return { ok: false, message: error.message };
            }
        },
        { name, data },
    );
}
const receipt = (page) =>
    page.evaluate(() => ({
        calls: window.calls,
        outcomes: window.outcomes,
        notices: window.notices,
    }));

test('create strips promoted status without mutating the submitted form', async () => {
    await withPage({}, async (page) => {
        assert.deepEqual(await invoke(page, 'basicMutation', input), { ok: true });
        const r = await receipt(page);
        assert.deepEqual(r.calls, [
            ['create', null, { title: input.title, contributors: [], organisers: [] }],
        ]);
        assert.equal(r.outcomes[0][0], 'created');
        assert.equal(r.outcomes[0][1].id, 42);
        assert.equal(
            await page.evaluate((input) => {
                window.payloads.prepareDraftCoursePayload(input);
                return input.status;
            }, input),
            'published',
        );
    });
});
for (const [command, outcome] of [
    ['updateBasicMutation', 'basic'],
    ['saveSettingsMutation', 'settings'],
]) {
    test(`${outcome} save forwards course/revision and acknowledges original values`, async () => {
        await withPage({}, async (page) => {
            await invoke(page, command, input);
            const r = await receipt(page);
            assert.deepEqual(r.calls, [
                [
                    'update',
                    42,
                    { title: input.title, contributors: [], organisers: [], expected_revision: 7 },
                ],
            ]);
            assert.equal(r.outcomes[0][0], outcome);
            assert.deepEqual(r.outcomes[0][2], input);
        });
    });
}
test('delete targets the selected course and only successful deletion acknowledges', async () => {
    await withPage({}, async (page) => {
        await invoke(page, 'deleteCourseMutation');
        const r = await receipt(page);
        assert.deepEqual(r.calls, [['delete', 42, null]]);
        assert.deepEqual(r.outcomes, [['deleted']]);
    });
    await withPage({ fail: 'delete' }, async (page) => {
        assert.equal((await invoke(page, 'deleteCourseMutation')).ok, false);
        const r = await receipt(page);
        assert.deepEqual(r.outcomes, []);
        assert.deepEqual(r.notices, [['error', 'Draft changed']]);
    });
});
test('syllabus previews before saving and forwards both authoritative revision tokens and warnings', async () => {
    await withPage({ warnings: [{ message: 'Provider warning' }] }, async (page) => {
        await invoke(page, 'syllabusMutation', syllabus);
        const r = await receipt(page);
        assert.deepEqual(r.calls, [
            ['preview', 42, syllabus],
            [
                'syllabus',
                42,
                { ...syllabus, expected_revision: 9, expected_syllabus_revision: 'syllabus-hash' },
            ],
        ]);
        assert.equal(r.outcomes[0][0], 'syllabus');
        assert.deepEqual(r.outcomes[0][1].warnings, [{ message: 'Provider warning' }]);
    });
});
test('destructive preview waits for confirmation; cancellation writes no replacement', async () => {
    await withPage({ preview: { summary: { delete: 3 } }, confirm: false }, async (page) => {
        await invoke(page, 'syllabusMutation', syllabus);
        const r = await receipt(page);
        assert.deepEqual(
            r.calls.map((c) => c[0]),
            ['preview', 'confirm'],
        );
        assert.equal(r.calls[1][2].tone, 'danger');
        assert.match(r.calls[1][2].message, /deletes 3/);
        assert.deepEqual(r.outcomes, [['syllabus', { cancelled: true }]]);
    });
});
test('confirmed replacement supports compatibility hash and captured revision fallback', async () => {
    await withPage(
        { preview: { summary: { delete: 1 }, syllabus_revision: 'old-hash' } },
        async (page) => {
            await invoke(page, 'syllabusMutation', syllabus);
            const r = await receipt(page);
            assert.deepEqual(
                r.calls.map((c) => c[0]),
                ['preview', 'confirm', 'syllabus'],
            );
            assert.deepEqual(r.calls[2], [
                'syllabus',
                42,
                { ...syllabus, expected_revision: 7, expected_syllabus_revision: 'old-hash' },
            ]);
        },
    );
});
test('unsaved syllabus and failed preview stop before replacement', async () => {
    await withPage({ courseId: null }, async (page) => {
        assert.equal((await invoke(page, 'syllabusMutation', syllabus)).ok, false);
        const r = await receipt(page);
        assert.deepEqual(r.calls, []);
        assert.deepEqual(r.outcomes, []);
        assert.match(r.notices[0][1], /Save the course/);
    });
    await withPage({ fail: 'preview' }, async (page) => {
        assert.equal((await invoke(page, 'syllabusMutation', syllabus)).ok, false);
        const r = await receipt(page);
        assert.deepEqual(
            r.calls.map((c) => c[0]),
            ['preview'],
        );
        assert.deepEqual(r.outcomes, []);
    });
});
for (const [command, fail, data] of [
    ['updateBasicMutation', 'update', input],
    ['syllabusMutation', 'syllabus', syllabus],
]) {
    test(`${command} conflict reports the error without acknowledging success`, async () => {
        await withPage({ fail }, async (page) => {
            assert.deepEqual(await invoke(page, command, data), {
                ok: false,
                message: 'Draft changed',
            });
            const r = await receipt(page);
            assert.deepEqual(r.outcomes, []);
            assert.deepEqual(r.notices, [['error', 'Draft changed']]);
        });
    });
}
test('pending preview and confirmation retain the original request target across a rerender', async () => {
    await withPage(
        { deferPreview: true, deferConfirm: true, preview: { summary: { delete: 1 } } },
        async (page) => {
            await page.evaluate((data) => {
                window.request = window.commands.syllabusMutation.mutateAsync(data);
            }, syllabus);
            await page.waitForFunction(() => Boolean(window.finishPreview));
            assert.equal(await page.getByLabel('Pending').textContent(), 'true');
            await page.getByRole('button', { name: 'Switch fixture course' }).click();
            await page.evaluate(() => window.finishPreview());
            await page.waitForFunction(() => Boolean(window.finishConfirm));
            assert.equal(await page.getByLabel('Pending').textContent(), 'true');
            await page.evaluate(async () => {
                window.finishConfirm();
                await window.request;
            });
            const r = await receipt(page);
            assert.deepEqual(r.calls[2], ['syllabus', 42, { ...syllabus, expected_revision: 7 }]);
            await page.waitForFunction(
                () => document.querySelector('output').textContent === 'false',
            );
        },
    );
});
test('canonical payloads preserve authored relations/timezones and omit legacy transport metadata', async () => {
    await withPage({}, async (page) => {
        const actual = await page.evaluate(() => {
            const material = {
                id: 5,
                library_item_id: 8,
                library_sync_mode: 'linked',
                title: 'Resource',
                file_version_id: 90,
                gdrive_file_id: 'private',
                is_encrypted: true,
                original_filename: 'private.pdf',
                document_options: [],
            };
            const session = {
                id: 11,
                title: ' Session ',
                start_time: '2035-01-15T13:00',
                duration: 0,
                generate_zoom: true,
                attachments: [material],
                contributors: [{ library_author_id: 6, role: 'speaker', display_name: 'Name' }],
                is_repeated: true,
                occurrences: [
                    { title: 'Occurrence', duration: 30, start_time: '2035-01-16T13:00' },
                ],
                file_version_id: 77,
                youtube_id: 'private',
                calendar_event_id: 44,
            };
            return {
                attachment: window.payloads.normalizeAttachmentForWrite(material),
                item: window.payloads.normalizeSyllabusItemForWrite(session, 'Europe/Warsaw'),
                material,
                session,
            };
        });
        assert.deepEqual(actual.attachment, {
            id: 5,
            library_item_id: 8,
            library_sync_mode: 'linked',
            title: 'Resource',
            url: '',
            description: '',
            document_options: [],
        });
        assert.equal(actual.item.title, 'Session');
        assert.equal(actual.item.duration, 60);
        assert.equal(actual.item.start_time, '2035-01-15T12:00:00.000Z');
        assert.deepEqual(actual.item.contributors, [
            { library_author_id: 6, role: 'speaker', display_name: 'Name' },
        ]);
        assert.deepEqual(actual.item.attachments, [actual.attachment]);
        assert.equal(actual.item.occurrences[0].start_time, '2035-01-16T12:00:00.000Z');
        for (const key of ['file_version_id', 'youtube_id', 'calendar_event_id'])
            assert.equal(Object.hasOwn(actual.item, key), false);
        assert.equal(actual.material.file_version_id, 90);
        assert.equal(actual.session.title, ' Session ');
    });
});
