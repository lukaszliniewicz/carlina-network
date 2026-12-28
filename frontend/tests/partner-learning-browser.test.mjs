import assert from 'node:assert/strict';
import test, { before, after } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
let calls = 0,
    chunkCalls = 0,
    fail = false,
    empty = false;
const errors = [];
const courses = Array.from({ length: 5 }, (_, i) => ({
    id: i + 1,
    slug: `native-${i + 1}`,
    title: `Native course ${i + 1}`,
    description: 'A native learning opportunity.',
    type: 'live',
    status: 'published',
    access_mode: 'public',
    instructor_id: 1,
    is_completed: false,
    catalogue_group: i < 3 ? 'current' : 'past',
    source_language: 'en',
}));
courses[0].next_session_time = '2035-09-20T12:00:00Z';
courses[1].type = 'series';
courses[1].first_session_time = '2025-06-01T12:00:00Z';
courses[1].next_session_time = '2035-09-11T12:00:00Z';
courses[4].type = 'self-paced';

const catalogue = {
    enabled: true,
    status: 'ready',
    provider_count: 1,
    item_count: 6,
    root: { id: 18, title: 'Partner Learning', permalink: '/library/collection/partner-learning/' },
    providers: [
        {
            id: 19,
            title: 'Example Institute',
            description: 'Externally delivered courses selected for our community.',
            permalink: '/library/collection/example/',
            items: Array.from({ length: 6 }, (_, i) => ({
                id: 100 + i,
                title: `Partner course ${i + 1}`,
                description: 'History, theology and religious plurality.',
                type: 'course',
                authors: [],
                permalink: `/library/item/partner-${i + 1}/`,
            })),
        },
    ],
};

before(async () => {
    directory = await mkdtemp(path.join(os.tmpdir(), 'partner-disclosure-browser-'));
    const apiNames = [
        'addLmsInstructor',
        'createContentLanguage',
        // The catalogue editor's media library (MediaLibraryModal), never opened here.
        'deleteMedia',
        'getMedia',
        'uploadMedia',
        'updateMedia',
        'getContentLanguages',
        'getLmsInstructorCandidates',
        'getImportableCourses',
        'getLmsInstructors',
        'importCourse',
        'removeLmsInstructor',
        'updateContentLanguage',
        'updateLmsSettings',
    ];
    const mockApi = `export const getCourses = () => fetch('/fixture/courses').then(r=>r.json());
    export const getCatalogue = getCourses;
    export const getMyCourseWork = async () => ({ items: [], grading: [], server_now: new Date().toISOString() });
export const getLmsSettings = () => fetch('/fixture/settings').then(r=>r.json());
export const getPartnerLearning = async () => { const r=await fetch('/fixture/partners'); if(!r.ok) throw Error('Unavailable'); return r.json(); };
${apiNames.map((name) => `export const ${name}=async()=>[];`).join('\n')}`;
    await build({
        stdin: {
            contents: `import React from 'react'; import {createRoot} from 'react-dom/client'; import {QueryClient,QueryClientProvider} from '@tanstack/react-query'; import {BrowserRouter} from 'react-router'; import Catalogue from './src/features/lms/pages/CourseCatalog/index.tsx';
const client=new QueryClient({defaultOptions:{queries:{retry:false}}}); createRoot(document.getElementById('root')).render(<QueryClientProvider client={client}><BrowserRouter><Catalogue/></BrowserRouter></QueryClientProvider>);`,
            resolveDir: root,
            sourcefile: 'partner-browser-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        splitting: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        chunkNames: '[name]-[hash]',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'isolate-unrelated-services',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'fixture' }, (args) => ({
                        contents:
                            args.path === 'api'
                                ? mockApi
                                : args.path === 'loading'
                                  ? 'export const RouteLoading=()=>null;'
                                  : 'export default function UnrelatedPanel(){return null}',
                        loader: 'js',
                    }));
                    builder.onResolve({ filter: /\/RouteLoading$/ }, () => ({
                        path: 'loading',
                        namespace: 'fixture',
                    }));
                    builder.onResolve(
                        {
                            filter: /(?:RichTextEditor|UserSearchModal|UpcomingSessionsRibbon|SafeHtml)$/,
                        },
                        () => ({ path: 'unrelated', namespace: 'fixture' }),
                    );
                },
            },
        ],
    });
    const assets = path.join(root, 'dist/assets');
    const names = await readdir(assets);
    const css = names
        .filter((name) => name.endsWith('.css'))
        .map((name) => `<link rel="stylesheet" href="/built-assets/${name}">`)
        .join('');
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://test');
            if (url.pathname === '/fixture/partners') {
                calls++;
                response.setHeader('Content-Type', 'application/json');
                response.statusCode = fail ? 503 : 200;
                response.end(
                    JSON.stringify(
                        empty
                            ? { ...catalogue, providers: [], item_count: 0, provider_count: 0 }
                            : catalogue,
                    ),
                );
                return;
            }
            if (url.pathname.startsWith('/fixture/')) {
                response.setHeader('Content-Type', 'application/json');
                response.end(
                    JSON.stringify(
                        url.pathname.endsWith('courses')
                            ? courses
                            : {
                                  partner_learning_enabled: true,
                                  partner_learning_collection_id: 18,
                                  partner_learning_status: 'not_loaded',
                                  partner_learning_ready: false,
                                  intro_html: '',
                              },
                    ),
                );
                return;
            }
            if (url.pathname.endsWith('.js')) {
                if (url.pathname.includes('PartnerLearningSection-')) chunkCalls++;
                response.setHeader('Content-Type', 'text/javascript');
                response.end(await readFile(path.join(directory, path.basename(url.pathname))));
                return;
            }
            if (
                url.pathname.startsWith('/built-assets/') &&
                names.includes(path.basename(url.pathname))
            ) {
                response.setHeader(
                    'Content-Type',
                    url.pathname.endsWith('.css') ? 'text/css' : 'application/octet-stream',
                );
                response.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${css}</head><body><script>${wpI18nStubScript}window.IARF_Settings={app_root:'/network',user_id:0,is_site_admin:false,locale:'en'};</script><main id="root" class="iarf-network iarf-app--network" style="max-width:1280px;margin:auto;padding:24px"></main><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            response.statusCode = 500;
            response.end(String(error));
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
async function openPage(fragment = '') {
    calls = 0;
    chunkCalls = 0;
    errors.length = 0;
    const context = await browser.newContext({ viewport: { width: 1360, height: 1000 } });
    const page = await context.newPage();
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/network/courses/${fragment}`);
    try {
        await page.locator('#partner-learning-heading').waitFor({ timeout: 6000 });
    } catch (error) {
        const detail = JSON.stringify({ errors, body: await page.locator('body').innerText() });
        await context.close();
        throw new Error(String(error) + ' ' + detail);
    }
    return { context, page };
}

test('real catalogue defers partner data/code, expands in-row, and preserves archive richness', async () => {
    fail = false;
    empty = false;
    const { context, page } = await openPage();
    try {
        await page.waitForTimeout(200);
        assert.equal(calls, 0);
        assert.equal(chunkCalls, 0);
        assert.equal(await page.getByRole('heading', { name: 'At your own pace' }).count(), 1);
        assert.equal(await page.getByRole('heading', { name: 'Native course 5' }).count(), 1);
        const gateway = page.locator('#partner-learning-heading');
        const running = page.locator('section[aria-labelledby="current-learning-heading"]');
        assert.deepEqual(await running.locator('h3').allTextContents(), [
            'Native course 2',
            'Native course 1',
            'Native course 3',
        ]);
        assert.equal(await running.getByText('Started:', { exact: true }).count(), 1);
        assert.equal(await running.getByText(/Next:/).count(), 2);
        const heading = page.locator('#current-learning-heading');
        const style = await heading.evaluate((h) => ({
            weight: getComputedStyle(h).fontWeight,
            size: parseFloat(getComputedStyle(h).fontSize),
            gap:
                h.parentElement.nextElementSibling.getBoundingClientRect().top -
                h.getBoundingClientRect().bottom,
        }));
        assert.equal(style.weight, '300');
        assert(style.size >= 28);
        assert(style.gap >= 32, `Catalogue spacing: ${JSON.stringify(style)}`);
        assert.equal(
            await page
                .getByRole('heading', { name: 'Native course 5' })
                .locator('xpath=../../..')
                .getByText('Concluded', { exact: true })
                .count(),
            0,
        );
        await gateway.focus();
        await page.keyboard.press('Enter');
        await page.getByRole('heading', { name: 'Partner course 6', exact: true }).waitFor();
        assert.equal(calls, 1);
        assert.equal(chunkCalls, 1);
        assert.equal(await gateway.getAttribute('aria-expanded'), 'true');
        assert.equal(
            await page.locator('#partner-learning-panel a[href^="/library/item/"]').count(),
            6,
        );
        const desktopIndex = await page
            .locator('#partner-learning-panel')
            .evaluate((panel) =>
                Array.from(panel.parentElement.parentElement.children).indexOf(panel.parentElement),
            );
        assert.equal(
            desktopIndex,
            4,
            'desktop panel follows all three native courses and the final gateway',
        );
        await page.setViewportSize({ width: 390, height: 844 });
        await page.waitForTimeout(80);
        const mobileIndex = await page
            .locator('#partner-learning-panel')
            .evaluate((panel) =>
                Array.from(panel.parentElement.parentElement.children).indexOf(panel.parentElement),
            );
        assert.equal(mobileIndex, 4, 'mobile panel follows the final-position gateway immediately');
        const overflow = await page.evaluate(
            () => document.documentElement.scrollWidth > innerWidth + 2,
        );
        assert.equal(overflow, false, 'mobile layout does not overflow horizontally');
        await page.getByRole('button', { name: 'Hide partner courses', exact: true }).click();
        await page.waitForFunction(
            () =>
                document
                    .getElementById('partner-learning-heading')
                    ?.getAttribute('aria-expanded') === 'false',
            { timeout: 6000 },
        );
        assert.equal(await gateway.getAttribute('aria-expanded'), 'false');
        assert.equal(await gateway.evaluate((button) => button === document.activeElement), true);
        assert.equal(await page.locator('#partner-learning-panel a').count(), 0);
        await gateway.click();
        await page.getByRole('heading', { name: 'Partner course 6', exact: true }).waitFor();
        assert.equal(calls, 1, 'fresh cached data is reused on re-expansion');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('existing preview fragment opens the real partner section on a cold visit', async () => {
    fail = false;
    empty = false;
    const { context, page } = await openPage('#partner-learning-heading');
    try {
        await page.getByRole('heading', { name: 'Partner course 6', exact: true }).waitFor();
        assert.equal(calls, 1);
        assert.equal(
            await page.locator('#partner-learning-heading').getAttribute('aria-expanded'),
            'true',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('failed partner requests expose an accessible retry rather than breaking native courses', async () => {
    fail = true;
    empty = false;
    const { context, page } = await openPage('#partner-learning');
    try {
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(calls, 1);
        fail = false;
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByRole('heading', { name: 'Partner course 6', exact: true }).waitFor();
        assert.equal(calls, 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
