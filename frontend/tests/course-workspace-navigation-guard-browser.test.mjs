import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The real course workspace under the app's declarative BrowserRouter, with
// the heavy child editors as inert probes (the revision fixture's pattern).
// The wizard probe reports dirty through the real onDirtyChange wiring, and the
// confirmation dialog is the real FeedbackHost dialog. Back and Forward go
// through Playwright's history navigation, which Chrome treats like its own
// toolbar buttons, so the anti back-trapping rule applies as it does for people.
const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_WORKSPACE_GUARD_SOURCE_ROOT || root;
let directory, server, browser, origin;
const courses = {
    101: { id: 101, slug: '101', title: 'First course', content_revision: 91 },
    102: {
        id: 102,
        slug: '102',
        title: 'Course with registers',
        content_revision: 4,
        feature_flags: { learning_rollups: true },
        capabilities: { can_manage_course: true, can_take_register: true },
    },
    // Somebody who grades and sees none of the course's figures. The fixture refuses a request for them.
    103: {
        id: 103,
        slug: '103',
        title: 'Course with a grader',
        content_revision: 7,
        feature_flags: { learning_rollups: true, learning_profiles: true, assessments: true },
        capabilities: { can_grade_assessments: true },
    },
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-workspace-traversal-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import {createRoot} from 'react-dom/client';
                import {BrowserRouter, Routes, Route, useNavigate, useLocation} from 'react-router';
                import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
                import Workspace from './src/features/lms/pages/CourseManagementWorkspace/index.tsx';
                import CourseCreationWorkspace from './src/features/lms/pages/CourseManagementWorkspace/CourseCreationWorkspace.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                installUnsavedWorkGuard();
                const client = new QueryClient({defaultOptions:{queries:{retry:false}}});
                const basename = location.pathname.startsWith('/pl/') ? '/pl' : undefined;
                function WorkspaceApp(){
                    const navigate=useNavigate();
                    const loc=useLocation();
                    return <>
                      <button onClick={()=>navigate(loc.pathname+'?view=working_draft')}>Change search only</button>
                      <button onClick={()=>navigate('/network/courses/101/manage/plan')}>Open plan</button>
                      <Routes>
                        <Route path="/network/courses/:id/manage/*" element={<Workspace/>}/>
                        <Route path="/network/courses/create" element={<CourseCreationWorkspace/>}/>
                        <Route path="/network/courses/:id" element={<div>Participant view fixture</div>}/>
                        <Route path="/network/courses" element={<><div>Course list fixture</div><button onClick={()=>navigate('/network/courses/101/manage/content')}>Open workspace</button><button onClick={()=>navigate('/network/courses/create')}>Create course</button></>}/>
                      </Routes>
                    </>;
                }
                createRoot(document.getElementById('root')).render(
                  <QueryClientProvider client={client}>
                    <BrowserRouter basename={basename}><WorkspaceApp/></BrowserRouter>
                    <FeedbackHost/>
                  </QueryClientProvider>,
                );
            `,
            resolveDir: sourceRoot,
            sourcefile: 'workspace-guard-entry.tsx',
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
                name: 'workspace-guard-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        {
                            filter: /^(\.\/modules\/|\.\.\/CourseWizard(?:$|\/components\/)|\.\.\/textEditor\/)/,
                        },
                        ({ path: p }) => ({ path: p, namespace: 'fixture' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => {
                        if (p === 'api')
                            return {
                                contents: `export const getCourse=async(id)=>fetch('/fixture/course/'+id).then(r=>r.json());export const getLearningProfile=async()=>{throw Error('Unexpected profile query')};export const getLearningSummary=async()=>{throw Error('Unexpected summary query')};export default {delete:async()=>({})};`,
                                loader: 'js',
                            };
                        if (p.endsWith('useCoursePublication'))
                            return {
                                contents:
                                    'export const canPublishCourse=()=>true;export const canManagePublication=()=>true;',
                                loader: 'js',
                            };
                        if (p.endsWith('CoursePublicationPanel'))
                            return {
                                contents: `import React from 'react';export default function Panel({publishDisabledReason}){return <output aria-label="Publication block">{publishDisabledReason||"Ready"}</output>}`,
                                loader: 'jsx',
                                resolveDir: root,
                            };
                        if (p === '../CourseWizard')
                            return {
                                contents: `import React,{useState} from 'react';export default function CourseWizard({onDirtyChange}){const [value,setValue]=useState('');return <label>Draft title <input aria-label="Draft title" value={value} onChange={e=>{setValue(e.target.value);onDirtyChange?.(e.target.value!=='');}}/></label>}`,
                                loader: 'jsx',
                                resolveDir: root,
                            };
                        if (p === './modules/AttendanceModule')
                            return {
                                contents: `import React from 'react';import {Link,useSearchParams} from 'react-router';export default function Attendance({onDirtyChange}){const [params]=useSearchParams();return params.get('session')?<><Link to={{search:''}}>All sessions</Link><label>Anna <input type="checkbox" onChange={e=>onDirtyChange(e.target.checked)}/></label></>:<Link to={{search:'?session=5'}}>Opening evening</Link>}`,
                                loader: 'jsx',
                                resolveDir: root,
                            };
                        return {
                            contents: `import React from 'react';export default function Child(){return <div>Inert authoring boundary</div>}`,
                            loader: 'jsx',
                            resolveDir: root,
                        };
                    });
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (url.pathname.startsWith('/fixture/course/')) {
                const course = courses[path.basename(url.pathname)];
                res.setHeader('Content-Type', 'application/json');
                res.end(
                    JSON.stringify({
                        status: 'draft',
                        feature_flags: {},
                        capabilities: { can_manage_course: true, can_publish: true },
                        ...course,
                    }),
                );
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Workspace guard fixture</title></head><body><main id="root"></main><script>${wpI18nStubScript}window.IARF_Settings={app_root:'/network',user_id:1};</script><script type="module" src="/main.js"></script></body></html>`,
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

const draftTitle = (page) => page.getByRole('textbox', { name: 'Draft title' });
const blockDialog = (page) => page.getByRole('alertdialog');
const stayButton = (page) => page.getByRole('button', { name: 'Keep editing', exact: true });
const leaveButton = (page) =>
    page.getByRole('button', { name: 'Discard unsaved changes', exact: true });

async function newPage() {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    return { page, errors };
}

async function openWorkspace(page, { prefixed = false } = {}) {
    await page.goto(origin + (prefixed ? '/pl' : '') + '/network/courses');
    await page.getByRole('button', { name: 'Open workspace' }).click();
    await draftTitle(page).waitFor();
    const prefix = prefixed ? '/pl' : '';
    assert.equal(new URL(page.url()).pathname, `${prefix}/network/courses/101/manage/content`);
}

async function makeDirty(page) {
    await draftTitle(page).fill('Unsaved title');
    await page.waitForFunction(() =>
        [...document.querySelectorAll('[role="status"]')].some((node) =>
            node.textContent.includes('Unsaved changes'),
        ),
    );
}

// A refused traversal never commits, so wait only briefly for a commit that
// is not meant to come.
const back = (page) => page.goBack({ waitUntil: 'commit', timeout: 1500 }).catch(() => null);
const forward = (page) => page.goForward({ waitUntil: 'commit', timeout: 1500 }).catch(() => null);

async function expectBlockDialog(page) {
    await blockDialog(page).waitFor();
    assert.equal(await blockDialog(page).count(), 1);
    assert.match(await blockDialog(page).textContent(), /Leave unsaved course changes\?/);
}

test('Back is blocked while dirty: stay keeps the edits, leave goes back', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        await makeDirty(page);

        await back(page);
        await expectBlockDialog(page);
        assert.match(page.url(), /\/network\/courses\/101\/manage\/content$/);
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');
        assert.match(page.url(), /\/network\/courses\/101\/manage\/content$/);

        await back(page);
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/courses');

        await forward(page);
        await draftTitle(page).waitFor();
        assert.equal(await draftTitle(page).inputValue(), '');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Forward is blocked while dirty: stay keeps the edits, leave goes forward', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        await page.getByRole('link', { name: 'Close workspace' }).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();

        await back(page);
        await draftTitle(page).waitFor();
        await makeDirty(page);

        await forward(page);
        await expectBlockDialog(page);
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');
        assert.match(page.url(), /\/network\/courses\/101\/manage\/content$/);

        await forward(page);
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/courses');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a sidebar link shows the same single dialog', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        await makeDirty(page);

        await page.getByRole('link', { name: /Plan & sessions/ }).click();
        await expectBlockDialog(page);
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');
        assert.match(page.url(), /\/network\/courses\/101\/manage\/content$/);

        await page.getByRole('link', { name: /Plan & sessions/ }).click();
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.waitForURL(/\/network\/courses\/101\/manage\/plan$/);
        await draftTitle(page).waitFor();
        // The transition keeps the old module mounted until the new one is
        // ready; wait for the remounted editor's fresh value.
        await page.waitForFunction(
            () => document.querySelector('input[aria-label="Draft title"]')?.value === '',
        );
        assert.equal(await draftTitle(page).inputValue(), '');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a header link shows the same single dialog', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        await makeDirty(page);

        await page.getByRole('link', { name: /Participant view/ }).click();
        await expectBlockDialog(page);
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');

        await page.getByRole('link', { name: 'Close workspace' }).click();
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/courses');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('reloading the workspace asks the browser first, while an editor holds edits', async () => {
    const { page, errors } = await newPage();
    const native = [];
    page.on('dialog', async (dialog) => {
        native.push(dialog.type());
        await dialog.dismiss();
    });
    try {
        await openWorkspace(page);
        await makeDirty(page);

        await page.reload({ timeout: 1500 }).catch(() => undefined);
        assert.deepEqual(native, ['beforeunload']);
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Back and reload ask on the new-course screen too', async () => {
    const { page, errors } = await newPage();
    const native = [];
    page.on('dialog', async (dialog) => {
        native.push(dialog.type());
        await dialog.dismiss();
    });
    try {
        await page.goto(origin + '/network/courses');
        await page.getByRole('button', { name: 'Create course' }).click();
        await draftTitle(page).waitFor();
        await draftTitle(page).fill('A new course');

        await back(page);
        await blockDialog(page).waitFor();
        assert.match(await blockDialog(page).textContent(), /Discard the new course\?/);
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'A new course');
        assert.equal(new URL(page.url()).pathname, '/network/courses/create');

        await page.reload({ timeout: 1500 }).catch(() => undefined);
        assert.deepEqual(native, ['beforeunload']);
        assert.equal(await draftTitle(page).inputValue(), 'A new course');

        await back(page);
        await blockDialog(page).waitFor();
        await leaveButton(page).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/courses');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('with nothing dirty Back passes silently, and a search-only move is not blocked', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        await back(page);
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(await blockDialog(page).count(), 0);

        await page.getByRole('button', { name: 'Open workspace' }).click();
        await draftTitle(page).waitFor();
        await makeDirty(page);
        await page.getByRole('button', { name: 'Change search only' }).click();
        await page.waitForURL(/view=working_draft/);
        assert.equal(await blockDialog(page).count(), 0);
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the prefixed basename mode blocks Back the same way', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page, { prefixed: true });
        await makeDirty(page);

        await back(page);
        await expectBlockDialog(page);
        assert.equal(new URL(page.url()).pathname, '/pl/network/courses/101/manage/content');
        await stayButton(page).click();
        await blockDialog(page).waitFor({ state: 'hidden' });
        assert.equal(await draftTitle(page).inputValue(), 'Unsaved title');

        await back(page);
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.getByText('Course list fixture', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/pl/network/courses');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('after leaving with Back for a module without an editor, the next Back does not ask', async () => {
    const { page, errors } = await newPage();
    try {
        await openWorkspace(page);
        // Translations replaces the workspace shell and reports no dirty state.
        await page.getByRole('link', { name: /Translations/ }).click();
        await page.waitForURL(/\/manage\/translations$/);
        await page.getByRole('button', { name: 'Open plan', exact: true }).click();
        await draftTitle(page).waitFor();
        await makeDirty(page);

        await back(page);
        await expectBlockDialog(page);
        await leaveButton(page).click();
        await page.waitForURL(/\/manage\/translations$/);

        // A stale dirty flag would block this one; the click above armed the guard.
        await back(page);
        await page.waitForURL(/\/manage\/content$/);
        await draftTitle(page).waitFor();
        assert.equal(await blockDialog(page).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('ticks in a register are asked about before the way back to the sessions', async () => {
    const { page, errors } = await newPage();
    try {
        await page.goto(origin + '/network/courses/102/manage/attendance');
        await page.getByRole('link', { name: 'Opening evening' }).click();
        const tick = page.getByRole('checkbox', { name: 'Anna' });
        await tick.check();
        for (const leave of [
            () => page.getByRole('link', { name: 'All sessions' }).click(),
            () => back(page),
        ]) {
            await leave();
            await expectBlockDialog(page);
            await stayButton(page).click();
            await blockDialog(page).waitFor({ state: 'hidden' });
            assert.equal(await tick.isChecked(), true);
            assert.equal(new URL(page.url()).search, '?session=5');
        }
        await page.getByRole('link', { name: 'All sessions' }).click();
        await leaveButton(page).click();
        await page.getByRole('link', { name: 'Opening evening' }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('somebody who only grades gets the grading list, without a request for figures they may not see', async () => {
    const { page, errors } = await newPage();
    try {
        await page.goto(`${origin}/network/courses/103/manage/grading`);
        await page.getByText('Inert authoring boundary').waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/courses/103/manage/grading');
        assert.equal(await page.getByText('No management modules are assigned').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
