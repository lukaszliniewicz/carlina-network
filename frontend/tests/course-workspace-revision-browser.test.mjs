import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Actual workspace/router/query lifecycle; heavy child editors are inert probes.
// The probe reads the revision supplied by the parent and retains old callbacks.
const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = process.env.IARF_WORKSPACE_SOURCE_ROOT || root;
let directory, server, browser, origin;
const receipts = [];
const courses = {
    101: { id: 101, slug: '101', title: 'First course', content_revision: 91 },
    102: { id: 102, slug: '102', title: 'Second course', content_revision: 7 },
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-workspace-revision-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import {createRoot} from 'react-dom/client';
                import {BrowserRouter, Routes, Route, useNavigate} from 'react-router';
                import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
                import Workspace from './src/features/lms/pages/CourseManagementWorkspace/index.tsx';
                const client = new QueryClient({defaultOptions:{queries:{retry:false}}});window.queryClient = client;
                function App(){const navigate=useNavigate();return <>
                  <button onClick={()=>navigate('/network/courses/101/manage/content')}>Go first</button>
                  <button onClick={()=>navigate('/network/courses/102/manage/content')}>Go second</button>
                  <button onClick={()=>{const course=client.getQueryData(['lms-course','101']);client.setQueryData(['lms-course','101'],{...course,content_revision:94});}}>Refresh first</button>
                  <button onClick={()=>window.workspaceCallbacks[0]?.(150)}>Acknowledge old save</button>
                  <Routes><Route path="/network/courses/:id/manage/*" element={<Workspace/>}/><Route path="/network/courses" element={<div>Workspace closed</div>}/></Routes>
                </>}
                createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><App/></BrowserRouter></QueryClientProvider>);
            `,
            resolveDir: sourceRoot,
            sourcefile: 'workspace-revision-entry.tsx',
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
                name: 'workspace-child-boundaries',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'fixture',
                    }));
                    b.onResolve(
                        {
                            // The workspace's children, and the course text editor it loads lazily.
                            filter: /^(\.\/modules\/|\.\.\/CourseWizard(?:$|\/components\/)|\.\.\/textEditor\/)/,
                        },
                        ({ path: p }) => ({ path: p, namespace: 'fixture' }),
                    );
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, ({ path: p }) => {
                        if (p === 'api')
                            return {
                                contents: `export const getCourse=async(id)=>{if(window.courseFailNow)throw Error('Course offline');return fetch('/fixture/course/'+id).then(r=>r.json());};export const getLearningProfile=async()=>{throw Error('Unexpected profile query')};export const getLearningSummary=async()=>{throw Error('Unexpected summary query')};`,
                                loader: 'js',
                            };
                        if (p === 'feedback')
                            return {
                                contents: `export const confirmDialog=async()=>true;`,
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
                                contents: `import React from 'react';export default function Panel({course,expectedRevision,onRevisionChange}){return <><output aria-label="Publication revision">{course.id+':'+expectedRevision}</output><button onClick={()=>onRevisionChange(98)}>Accept current revision</button></>}`,
                                loader: 'jsx',
                                resolveDir: root,
                            };
                        return {
                            contents: `import React from 'react';export default function Child({onRevision}){React.useEffect(()=>{if(onRevision)window.workspaceCallbacks.push(onRevision)},[onRevision]);return <div>Inert authoring boundary</div>}`,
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
            if (req.url === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (req.url.startsWith('/fixture/course/')) {
                const course = courses[path.basename(req.url)];
                res.setHeader('Content-Type', 'application/json');
                res.end(
                    JSON.stringify({
                        ...course,
                        status: 'draft',
                        feature_flags: {},
                        capabilities: { can_manage_course: true, can_publish: true },
                    }),
                );
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en" style="overflow:auto;overscroll-behavior:contain"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Course revision fixture</title></head><body style="overflow:auto;overscroll-behavior:contain"><main id="root" class="iarf-app iarf-app--network"></main><script>${wpI18nStubScript}window.IARF_Settings={app_root:'/network',user_id:1};window.workspaceCallbacks=[];</script><script type="module" src="/main.js"></script></body></html>`,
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
    if (process.env.IARF_WORKSPACE_RECEIPT)
        await writeFile(
            process.env.IARF_WORKSPACE_RECEIPT,
            JSON.stringify(receipts, null, 2) + '\n',
        );
    if (directory) await rm(directory, { recursive: true, force: true });
});

async function open(viewport) {
    const page = await browser.newPage({ viewport });
    const errors = [];
    const calls = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    page.on('request', (request) => {
        if (request.url().includes('/fixture/course/'))
            calls.push(path.basename(new URL(request.url()).pathname));
    });
    await page.goto(origin + '/network/courses/101/manage/content');
    await page.getByRole('heading', { name: 'First course' }).waitFor();
    await page.getByRole('button', { name: 'Publish', exact: true }).click();
    await page.getByLabel('Publication revision').waitFor();
    return { page, errors, calls };
}

async function showPublication(page) {
    if (!(await page.getByLabel('Publication revision').isVisible())) {
        await page.getByRole('button', { name: 'Publish', exact: true }).click();
    }
    await page.getByLabel('Publication revision').waitFor();
}

test('a course that fails to reload keeps the workspace and the publication panel open', async () => {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(origin + '/network/courses/101/manage/content');
        await page.getByRole('heading', { name: 'First course' }).waitFor();
        await page.getByRole('button', { name: 'Publish', exact: true }).click();
        await page.getByLabel('Publication revision').waitFor();
        await page.evaluate(() => {
            window.courseFailNow = true;
            return window.queryClient.invalidateQueries({ queryKey: ['lms-course'] });
        });
        await page.waitForFunction(() =>
            window.queryClient
                .getQueryCache()
                .findAll({ queryKey: ['lms-course'] })
                .some((query) => query.state.status === 'error'),
        );
        assert.equal(
            await page.getByText('Course management could not be opened', { exact: false }).count(),
            0,
        );
        await page.getByLabel('Publication revision').waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

for (const viewport of [
    { width: 1280, height: 900 },
    { width: 390, height: 844 },
]) {
    test(`workspace revision follows course identity at ${viewport.width}px`, async () => {
        const { page, errors, calls } = await open(viewport);
        try {
            assert.equal(await page.getByLabel('Publication revision').textContent(), '101:91');
            await page.getByRole('button', { name: 'Go second' }).click();
            await page.getByRole('heading', { name: 'Second course' }).waitFor();
            const publicationWasClosed = !(await page
                .getByLabel('Publication revision')
                .isVisible());
            await showPublication(page);
            const actual = await page.getByLabel('Publication revision').textContent();
            receipts.push({
                name: 'course_identity',
                viewport,
                actual,
                publicationWasClosed,
                calls: [...calls],
                errors: [...errors],
            });
            assert.equal(actual, '102:7');
            assert.equal(publicationWasClosed, true);
            assert.deepEqual(calls, ['101', '102']);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });

    test(`stale revision acknowledgement cannot update another editor lifetime at ${viewport.width}px`, async () => {
        const { page, errors, calls } = await open(viewport);
        try {
            await page.getByRole('button', { name: 'Go second' }).click();
            await page.getByRole('heading', { name: 'Second course' }).waitFor();
            await showPublication(page);
            await page.getByRole('button', { name: 'Acknowledge old save' }).click();
            const otherCourse = await page.getByLabel('Publication revision').textContent();
            await page.getByRole('button', { name: 'Go first' }).click();
            await page.getByRole('heading', { name: 'First course' }).waitFor();
            await showPublication(page);
            await page.getByRole('button', { name: 'Acknowledge old save' }).click();
            const actual = await page.getByLabel('Publication revision').textContent();
            receipts.push({
                name: 'stale_acknowledgement',
                viewport,
                actual,
                otherCourse,
                calls: [...calls],
                errors: [...errors],
            });
            assert.equal(actual, '101:91');
            assert.equal(otherCourse, '102:7');
            assert.deepEqual(calls, ['101', '102']);
            assert.deepEqual(errors, []);
            assert.equal(await page.evaluate(() => document.body.style.overflow), 'hidden');
            await page.getByRole('link', { name: 'Close workspace' }).click();
            await page.getByText('Workspace closed', { exact: true }).waitFor();
            const scroll = await page.evaluate(() =>
                [document.documentElement, document.body].map((element) => ({
                    overflow: element.style.overflow,
                    overscrollBehavior: element.style.overscrollBehavior,
                })),
            );
            receipts.at(-1).scroll = scroll;
            assert.deepEqual(scroll, [
                { overflow: 'auto', overscrollBehavior: 'contain' },
                { overflow: 'auto', overscrollBehavior: 'contain' },
            ]);
        } finally {
            await page.close();
        }
    });

    test(`same-course revision remains monotonic on refresh at ${viewport.width}px`, async () => {
        const { page, errors, calls } = await open(viewport);
        try {
            await page.getByRole('button', { name: 'Accept current revision' }).click();
            await page.getByRole('button', { name: 'Refresh first' }).click();
            const actual = await page.getByLabel('Publication revision').textContent();
            receipts.push({
                name: 'same_course_refresh',
                viewport,
                actual,
                calls: [...calls],
                errors: [...errors],
            });
            assert.equal(actual, '101:98');
            assert.deepEqual(calls, ['101']);
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    });
}
