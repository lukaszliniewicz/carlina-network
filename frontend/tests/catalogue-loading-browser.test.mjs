import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';
import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { expect } from '@playwright/test';
import { chromium } from 'playwright';
import { collectStaticAssets } from '../scripts/bundle-report.mjs';

// Mount the actual release entry and route. No esbuild substitutions or live APIs.
const root = path.resolve(import.meta.dirname, '..');
const dist = process.env.IARF_BUILD_DIR || path.join(root, 'dist');
const packagePrefix = '/wp-content/plugins/iarf-network/frontend/dist/';
const catalogueKey = 'src/features/lms/pages/CourseCatalog/index.tsx';
const surfaceNames = [
    'CatalogueIntroEditor',
    'CatalogueLanguageRegistry',
    'CatalogueInstructorsPanel',
    'CatalogueSettingsPanel',
];
let browser, server, origin, manifest, styles, state, editorFile;
const initialSettings = () => ({
    intro_html: '<p>Server introduction</p>',
    localization_migration_ready: false,
    localization_editor_enabled: false,
    localized_public_reads_enabled: false,
    async_publication_enabled: false,
    partner_learning_enabled: false,
    partner_learning_collection_id: null,
    partner_learning_ready: false,
    partner_learning_status: 'disabled',
});
const course = {
    id: 1,
    slug: '1',
    title: 'Fixture course',
    description: '<p>Fixture description</p>',
    type: 'recorded',
    status: 'published',
    access_mode: 'public',
    source_language: 'en',
    available_languages: [],
    syllabus: [],
    organisers: [],
    contributors: [],
    capabilities: {},
    feature_flags: {},
};
const language = {
    code: 'en',
    language_code: 'en',
    english_name: 'English',
    native_name: 'English',
    text_direction: 'ltr',
    enabled: true,
    is_default: true,
    sort_order: 0,
};
const ANALYTICS_PATHS = new Set(['/wp-json/iarf/v1/analytics/visit']);
function reset() {
    state = {
        settings: initialSettings(),
        courses: [course],
        languages: [language],
        instructors: [
            { id: 11, name: 'Current author', email: 'author@example.invalid', avatar: '' },
        ],
        candidates: [
            { id: 12, name: 'Eligible author', email: 'eligible@example.invalid', avatar: '' },
        ],
        calls: [],
        unexpected: [],
        assets: [],
        introFailure: false,
        documents: [],
    };
}
const surfaceFile = (name) => manifest[`src/features/lms/pages/CourseCatalog/${name}.tsx`].file;
async function json(response, value, status = 200) {
    response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(value));
}
before(async () => {
    manifest = JSON.parse(await readFile(path.join(dist, '.vite/manifest.json'), 'utf8'));
    styles = collectStaticAssets(manifest, 'index.html').css;
    const editorKeys = Object.keys(manifest).filter(
        (key) => /^_RichTextEditor-.*\.js$/.test(key) || key.endsWith('/RichTextEditor.tsx'),
    );
    assert.equal(editorKeys.length, 1, 'Exact editor chunk identity');
    editorFile = manifest[editorKeys[0]].file;
    assert.equal(
        collectStaticAssets(manifest, catalogueKey).javascript.includes(editorFile),
        false,
        'Viewer catalogue static graph excludes editor',
    );
    server = createServer(async (request, response) => {
        try {
            const url = new URL(request.url, 'http://fixture');
            response.setHeader(
                'Content-Security-Policy',
                "default-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self'; frame-src 'none'",
            );
            if (url.pathname.startsWith(`${packagePrefix}assets/`)) {
                const name = path.basename(url.pathname);
                state.assets.push(`assets/${name}`);
                response.setHeader(
                    'Content-Type',
                    name.endsWith('.css') ? 'text/css' : 'text/javascript',
                );
                response.end(await readFile(path.join(dist, 'assets', name)));
                return;
            }
            if (url.pathname.startsWith(packagePrefix)) {
                const name = path.basename(url.pathname);
                response.setHeader(
                    'Content-Type',
                    name.endsWith('.js')
                        ? 'text/javascript'
                        : name.endsWith('.png')
                          ? 'image/png'
                          : 'application/json',
                );
                if (name === 'sw.js') response.setHeader('Service-Worker-Allowed', '/');
                response.end(await readFile(path.join(dist, name)));
                return;
            }
            if (url.pathname.startsWith('/wp-json/')) {
                let raw = '';
                for await (const chunk of request) raw += chunk;
                const body = raw ? JSON.parse(raw) : undefined;
                const method = request.method;
                state.calls.push({ path: url.pathname, search: url.search, method, body });
                // Analytics telemetry: a visit on load, and a session end on pagehide once the
                // page has been open five seconds (a reload after a slow service worker start).
                if (ANALYTICS_PATHS.has(url.pathname) && method === 'POST')
                    return json(response, { success: true });
                if (url.pathname === '/wp-json/iarf-lms/v1/settings') {
                    if (method === 'GET') return json(response, state.settings);
                    if (method === 'POST') {
                        if (state.introFailure && 'intro_html' in body)
                            return json(response, { message: 'Fixture save rejected.' }, 500);
                        Object.assign(state.settings, body);
                        if ('intro_html' in body && state.saveBarrier) await state.saveBarrier;
                        return json(response, { success: true });
                    }
                }
                if (url.pathname === '/wp-json/iarf-lms/v1/courses' && method === 'GET')
                    return json(response, state.courses);
                if (url.pathname === '/wp-json/iarf-lms/v1/import/candidates' && method === 'GET') {
                    const search = (url.searchParams.get('search') || '').toLowerCase();
                    const found = ['Course of the Library', 'Webinar of the Library']
                        .map((title, index) => ({
                            id: 501 + index,
                            title,
                            type: 'course',
                            date: '2026-12-01T10:00:00Z',
                            thumbnail: '',
                        }))
                        .filter((item) => item.title.toLowerCase().includes(search));
                    response.setHeader('X-WP-Total', String(found.length));
                    response.setHeader('X-WP-TotalPages', '1');
                    return json(response, found);
                }
                if (url.pathname === '/wp-json/iarf-lms/v1/languages') {
                    if (method === 'GET') return json(response, state.languages);
                    if (method === 'POST') {
                        const entry = { ...body, code: body.language_code };
                        state.languages.push(entry);
                        return json(response, entry);
                    }
                }
                if (
                    url.pathname.startsWith('/wp-json/iarf-lms/v1/languages/') &&
                    method === 'PATCH'
                ) {
                    const entry = state.languages.find(
                        (item) => item.code === url.pathname.split('/').at(-1),
                    );
                    Object.assign(entry, body);
                    return json(response, entry);
                }
                if (url.pathname === '/wp-json/iarf-lms/v1/admin/instructors') {
                    if (method === 'GET') return json(response, state.instructors);
                    if (method === 'POST') {
                        state.instructors.push(
                            state.candidates.find((item) => item.id === body.user_id),
                        );
                        state.candidates = state.candidates.filter(
                            (item) => item.id !== body.user_id,
                        );
                        return json(response, { success: true });
                    }
                }
                if (
                    url.pathname.startsWith('/wp-json/iarf-lms/v1/admin/instructors/') &&
                    method === 'DELETE'
                ) {
                    const id = Number(url.pathname.split('/').at(-1));
                    const removed = state.instructors.find((item) => item.id === id);
                    state.instructors = state.instructors.filter((item) => item.id !== id);
                    state.candidates.push(removed);
                    return json(response, { success: true });
                }
                if (
                    url.pathname === '/wp-json/iarf-lms/v1/admin/instructor-candidates' &&
                    method === 'GET'
                )
                    return json(response, state.candidates);
                if (method === 'GET') {
                    if (url.pathname.endsWith('/partner-learning'))
                        return json(response, { status: 'disabled', items: [] });
                    if (url.pathname.endsWith('/sidebar/groups')) return json(response, []);
                    if (url.pathname.endsWith('/unread-count')) return json(response, { count: 0 });
                    if (url.pathname.endsWith('/work') || url.pathname.endsWith('/learning-record'))
                        return json(response, { items: [] });
                    if (url.pathname.endsWith('/capabilities'))
                        return json(response, { actions: {} });
                }
                state.unexpected.push(`${method} ${url.pathname}`);
                return json(response, { message: 'Unspecified fixture request' }, 501);
            }
            if (request.headers['sec-fetch-dest'] === 'document') state.documents.push(url.href);
            const role = url.searchParams.get('fixture_role') || 'anonymous';
            const settings = {
                root: '/wp-json/',
                rest_url: '/wp-json/',
                base_path: '/',
                app_root: '/network',
                user_id: role === 'anonymous' ? 0 : 7,
                user_slug: 'fixture',
                user_name: 'Fixture member',
                approval_status: 'approved',
                is_site_admin: role === 'admin',
                has_free_library: true,
                is_lms_instructor: false,
                locale: 'en',
                initial_groups: [],
                capabilities: { actions: {} },
            };
            response.setHeader('Content-Type', 'text/html');
            response.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="${packagePrefix}${file}">`).join('')}</head><body class="iarf-app-page ${role === 'anonymous' ? '' : 'has-app-sidebar'}"><main class="content-area"><div id="iarf-network-app-root"></div></main><script>${wpI18nStubScript}window.IARF_Settings=${JSON.stringify(settings)};</script><script type="module" src="${packagePrefix}${manifest['index.html'].file}"></script></body></html>`,
            );
        } catch (error) {
            state.unexpected.push(String(error));
            response.writeHead(500).end(String(error));
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});
async function open(role, width, query = '', serviceWorkers = 'block', courses = [course]) {
    reset();
    state.courses = courses;
    const context = await browser.newContext({
        viewport: { width, height: width === 390 ? 844 : 1000 },
        serviceWorkers,
    });
    await context.route('**/*', (route) =>
        route
            .request()
            .url()
            .startsWith(origin + '/')
            ? route.continue()
            : route.abort(),
    );
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/network/courses?fixture_role=${role}${query}`);
    await page.getByRole('heading', { name: 'E-Learning Platform', exact: true }).waitFor();
    await page.mouse.move(width - 10, 10);
    return { page, context, errors };
}
async function openHeaderEditor(page) {
    for (const dismiss of await page.getByRole('button', { name: /^Dismiss / }).all()) {
        if (await dismiss.isVisible()) await dismiss.click();
    }
    await page.getByRole('button', { name: 'Catalogue actions', exact: true }).click();
    await page.getByRole('button', { name: 'Edit header', exact: true }).click();
}
const headerPayload = (intro_html) => ({
    intro_html,
    catalogue_title: 'E-Learning Platform',
    catalogue_image_attachment_id: 0,
    catalogue_image_position: { x: 50, y: 50 },
    catalogue_overlay_color: '#000000',
    catalogue_overlay_intensity: 80,
});

async function chooseScope(page, label) {
    const catalogue = page.locator('.iarf-lms-catalog');
    const target = catalogue
        .getByRole('group', { name: 'E-Learning sections', exact: true })
        .getByRole('button', { name: label, exact: true });
    if (await target.isVisible()) {
        await target.click();
        return;
    }
    await catalogue.getByRole('button', { name: /^More sections/ }).click();
    await catalogue
        .getByRole('group', { name: 'E-Learning sections more choices', exact: true })
        .getByRole('button', { name: label, exact: true })
        .click();
}
function mutations() {
    return state.calls.filter((call) => call.method !== 'GET' && !ANALYTICS_PATHS.has(call.path));
}
function clean(errors) {
    assert.deepEqual(errors, []);
    assert.deepEqual(state.unexpected, []);
}
test('another search in the import window starts without a chosen course', async () => {
    const { page, context, errors } = await open('admin', 1280);
    try {
        await page.getByRole('button', { name: 'Catalogue actions', exact: true }).click();
        await page.getByRole('button', { name: 'Import', exact: true }).click();
        const submit = page.getByRole('button', { name: 'Import Selected', exact: true });
        await page.getByRole('button', { name: /^Course of the Library/ }).click();
        assert.equal(await submit.isEnabled(), true);
        const search = page.getByRole('searchbox', { name: 'Search the Library' });
        await search.fill('webinar');
        await search.press('Enter');
        await page
            .getByRole('button', { name: /^Course of the Library/ })
            .waitFor({ state: 'detached' });
        await page.getByRole('button', { name: /^Webinar of the Library/ }).waitFor();
        assert.equal(await submit.isEnabled(), false);
        assert.deepEqual(mutations(), []);
        clean(errors);
    } finally {
        await context.close();
    }
});
test('header text that arrives after the courses does not push them down', async () => {
    reset();
    state.courses = [course];
    state.settings.intro_html = `<p>${'Study with people of many traditions. '.repeat(12)}</p>`;
    const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        serviceWorkers: 'block',
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.addInitScript(() => {
        window.moved = 0;
        new PerformanceObserver((list) => {
            for (const entry of list.getEntries()) window.moved += entry.value;
        }).observe({ type: 'layout-shift', buffered: true });
    });
    await page.route('**/iarf-lms/v1/settings**', async (route) => {
        await page.waitForTimeout(1200);
        await route.continue();
    });
    try {
        await page.goto(`${origin}/network/courses?fixture_role=anonymous`);
        await page.getByText('Study with people of many traditions.').first().waitFor();
        await page.getByRole('heading', { name: 'Fixture course', exact: true }).waitFor();
        await page.waitForTimeout(300);
        assert.ok((await page.evaluate(() => window.moved)) < 0.02);
        clean(errors);
    } finally {
        await context.close();
    }
});
for (const width of [1440, 390]) {
    test(`catalogue filters ${width}px preserve placement, normalized search and local reads`, async () => {
        const courses = [
            course,
            { ...course, id: 2, slug: '2', title: 'Archived fixture', catalogue_group: 'past' },
            {
                ...course,
                id: 3,
                slug: '3',
                title: 'Scheduled fixture',
                next_session_time: '2035-09-20T12:00:00Z',
            },
        ];
        const { page, context, errors } = await open('member', width, '', 'block', courses);
        try {
            const current = page.getByRole('heading', { name: 'Fixture course', exact: true });
            const archived = page.getByRole('heading', { name: 'Archived fixture', exact: true });
            await current.waitFor();
            await archived.waitFor();
            assert.deepEqual(
                await page
                    .locator('section[aria-labelledby="current-learning-heading"] h3')
                    .allTextContents(),
                ['Scheduled fixture', 'Fixture course'],
            );
            const reads = state.calls.filter(
                (call) => call.path === '/wp-json/iarf-lms/v1/courses',
            ).length;
            if (!(await page.getByPlaceholder('Title, description, or instructor').isVisible()))
                await page.getByRole('button', { name: 'Filters', exact: true }).click();
            const filters = page.getByRole('group', { name: 'Status', exact: true });
            await filters.getByRole('button', { name: 'Running', exact: true }).click();
            await archived.waitFor({ state: 'hidden' });
            assert.equal(await current.count(), 1);
            await filters.getByRole('button', { name: 'Archive', exact: true }).click();
            await current.waitFor({ state: 'hidden' });
            assert.equal(await archived.count(), 1);
            await filters.getByRole('button', { name: 'All', exact: true }).click();
            await current.waitFor();
            const search = page.getByPlaceholder('Title, description, or instructor');
            await search.fill('  aRCHIVED fiXTURE  ');
            await current.waitFor({ state: 'hidden' });
            assert.equal(await archived.count(), 1);
            await search.fill('');
            await current.waitFor();
            assert.equal(
                state.calls.filter((call) => call.path === '/wp-json/iarf-lms/v1/courses').length,
                reads,
            );
            assert.deepEqual(mutations(), []);
            clean(errors);
        } finally {
            await context.close();
        }
    });
    for (const role of ['anonymous', 'member'])
        test(`${role} catalogue ${width}px avoids optional admin/editor chunks even with admin deep link`, async () => {
            const { page, context, errors } = await open(role, width, '&panel=settings');
            try {
                await page
                    .getByRole('link', { name: /Fixture course/ })
                    .first()
                    .waitFor();
                for (const name of surfaceNames)
                    assert.equal(state.assets.includes(surfaceFile(name)), false, name);
                assert.equal(
                    state.assets.includes(editorFile),
                    false,
                    'Viewer never requests editor',
                );
                assert.equal(await page.getByRole('button', { name: 'Edit header' }).count(), 0);
                assert.equal(
                    state.calls.some((call) => call.path.includes('/admin/')),
                    false,
                );
                assert.deepEqual(mutations(), []);
                clean(errors);
            } finally {
                await context.close();
            }
        });
    test(`intro ${width}px retains draft across mode and panel changes, rejection and explicit retry`, async () => {
        const { page, context, errors } = await open('admin', width);
        try {
            assert.equal(state.assets.includes(surfaceFile('CatalogueIntroEditor')), false);
            await openHeaderEditor(page);
            await page.getByRole('button', { name: 'HTML / Code', exact: true }).click();
            assert.equal(state.assets.includes(surfaceFile('CatalogueIntroEditor')), true);
            const html = '<p>Unsaved catalogue introduction</p>';
            await page.locator('.iarf-lms-catalog textarea').fill(html);
            await page.getByRole('button', { name: 'Visual', exact: true }).click();
            await page
                .locator('.iarf-lms-catalog [contenteditable=true]')
                .getByText('Unsaved catalogue introduction')
                .waitFor();
            await page.getByRole('button', { name: 'HTML / Code', exact: true }).click();
            await chooseScope(page, 'Languages');
            await page.getByRole('heading', { name: 'Content languages', exact: true }).waitFor();
            await chooseScope(page, 'Catalog');
            assert.equal(await page.locator('.iarf-lms-catalog textarea').inputValue(), html);
            state.introFailure = true;
            await Promise.all([
                page.waitForResponse(
                    (response) =>
                        new URL(response.url()).pathname.endsWith('/iarf-lms/v1/settings') &&
                        response.request().method() === 'POST',
                ),
                page.getByRole('button', { name: 'Save Changes', exact: true }).click(),
            ]);
            await page.getByRole('button', { name: 'Save Changes', exact: true }).waitFor();
            assert.equal(await page.locator('.iarf-lms-catalog textarea').inputValue(), html);
            assert.deepEqual(
                mutations().map((call) => call.body),
                [headerPayload(html)],
            );
            state.introFailure = false;
            await page.getByRole('button', { name: 'Save Changes', exact: true }).click();
            await page.locator('.catalogue-header-editor').waitFor({ state: 'hidden' });
            await page.getByRole('button', { name: 'Catalogue actions', exact: true }).waitFor();
            assert.equal(state.settings.intro_html, html);
            await openHeaderEditor(page);
            assert.equal(await page.locator('.iarf-lms-catalog textarea').inputValue(), html);
            await page.locator('.iarf-lms-catalog textarea').fill('<p>Discard me</p>');
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await openHeaderEditor(page);
            assert.equal(await page.locator('.iarf-lms-catalog textarea').inputValue(), html);
            assert.equal(mutations().length, 2);
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`intro ${width}px late save acknowledgements preserve newer typing and a reopened session`, async () => {
        const { page, context, errors } = await open('admin', width);
        try {
            await openHeaderEditor(page);
            await page.getByRole('button', { name: 'HTML / Code', exact: true }).click();
            const input = page.locator('.iarf-lms-catalog textarea');
            await input.fill('<p>First submitted value</p>');
            let release;
            state.saveBarrier = new Promise((resolve) => {
                release = resolve;
            });
            await page.getByRole('button', { name: 'Save Changes', exact: true }).click();
            await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
            await input.fill('<p>Typed while saving</p>');
            const response = page.waitForResponse(
                (reply) =>
                    new URL(reply.url()).pathname.endsWith('/iarf-lms/v1/settings') &&
                    reply.request().method() === 'POST',
            );
            release();
            await response;
            await page.waitForFunction(
                () =>
                    !Array.from(document.querySelectorAll('.iarf-lms-catalog button')).some(
                        (button) => button.textContent === 'Saving...',
                    ),
            );
            assert.equal(await input.count(), 1, 'New typing survives saved-value acknowledgement');
            assert.equal(await input.inputValue(), '<p>Typed while saving</p>');
            state.saveBarrier = new Promise((resolve) => {
                release = resolve;
            });
            await page.getByRole('button', { name: 'Save Changes', exact: true }).click();
            await page.getByRole('button', { name: 'Saving...', exact: true }).waitFor();
            await page.getByRole('button', { name: 'Cancel', exact: true }).click();
            await openHeaderEditor(page);
            await input.fill('<p>New editing session</p>');
            const second = page.waitForResponse(
                (reply) =>
                    new URL(reply.url()).pathname.endsWith('/iarf-lms/v1/settings') &&
                    reply.request().method() === 'POST',
            );
            release();
            await second;
            await page.waitForFunction(
                () =>
                    !Array.from(document.querySelectorAll('.iarf-lms-catalog button')).some(
                        (button) => button.textContent === 'Saving...',
                    ),
            );
            assert.equal(await input.count(), 1, 'Old save cannot close a reopened editor');
            assert.equal(await input.inputValue(), '<p>New editing session</p>');
            assert.deepEqual(
                mutations().map((call) => call.body),
                [
                    headerPayload('<p>First submitted value</p>'),
                    headerPayload('<p>Typed while saving</p>'),
                ],
            );
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`language registry ${width}px retains canonical create, disable and default payloads`, async () => {
        const { page, context, errors } = await open('admin', width, '&panel=languages');
        try {
            await page.getByRole('heading', { name: 'Content languages', exact: true }).waitFor();
            await page.getByLabel('BCP 47 code').fill('pl');
            await page.getByLabel('English name', { exact: true }).first().fill('Polish');
            await page.getByLabel('Native name', { exact: true }).first().fill('Polski');
            await page.getByRole('button', { name: 'Add language', exact: true }).click();
            await page.getByRole('button', { name: 'Make default', exact: true }).waitFor();
            const row = page
                .locator('div')
                .filter({ has: page.locator('input[value="pl"]') })
                .filter({ has: page.getByRole('button', { name: 'Make default', exact: true }) })
                .last();
            await row.getByLabel('Enabled', { exact: true }).uncheck();
            await row.getByRole('button', { name: 'Save', exact: true }).click();
            await page.waitForFunction(
                () =>
                    document
                        .querySelector('input[value="pl"]')
                        ?.closest('div')
                        ?.querySelector('button')?.disabled === false,
            );
            await expect
                .poll(() => state.languages.find((item) => item.code === 'pl').enabled)
                .toBe(false);
            await row.getByRole('button', { name: 'Make default', exact: true }).click();
            await page.waitForFunction(() => document.querySelectorAll('button').length > 0);
            await page
                .getByRole('button', { name: 'Make default', exact: true })
                .waitFor({ state: 'hidden' });
            assert.deepEqual(
                mutations().map((call) => [call.method, call.body]),
                [
                    [
                        'POST',
                        {
                            language_code: 'pl',
                            english_name: 'Polish',
                            native_name: 'Polski',
                            text_direction: 'ltr',
                            youtube_code: '',
                            enabled: true,
                            sort_order: 10,
                        },
                    ],
                    [
                        'PATCH',
                        {
                            english_name: 'Polish',
                            native_name: 'Polski',
                            text_direction: 'ltr',
                            youtube_code: '',
                            enabled: false,
                            sort_order: 10,
                        },
                    ],
                    [
                        'PATCH',
                        {
                            english_name: 'Polish',
                            native_name: 'Polski',
                            text_direction: 'ltr',
                            youtube_code: '',
                            enabled: true,
                            sort_order: 10,
                            is_default: true,
                        },
                    ],
                ],
            );
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`instructors ${width}px preserve parent search/reason across tabs and grant/revoke audit bodies`, async () => {
        const { page, context, errors } = await open('admin', width, '&panel=instructors');
        try {
            await page
                .getByRole('heading', { name: 'Global LMS Course Authors', exact: true })
                .waitFor();
            await page
                .getByLabel('Audit reason (optional)', { exact: true })
                .fill('  Fixture reason  ');
            await page
                .getByRole('searchbox', { name: 'Search eligible LMS course authors' })
                .fill('Eligible');
            await chooseScope(page, 'Catalog');
            await chooseScope(page, 'Manage Instructors');
            assert.equal(
                await page.getByLabel('Audit reason (optional)', { exact: true }).inputValue(),
                '  Fixture reason  ',
            );
            assert.equal(
                await page
                    .getByRole('searchbox', { name: 'Search eligible LMS course authors' })
                    .inputValue(),
                'Eligible',
            );
            await page.getByRole('button', { name: 'Grant access', exact: true }).click();
            await page.getByText('Eligible author', { exact: true }).waitFor();
            await page.waitForFunction(
                () =>
                    document.querySelector(
                        'input[placeholder="Why is this user receiving author access?"]',
                    )?.value === '',
            );
            await page
                .getByLabel('Audit reason (optional)', { exact: true })
                .fill('A reason for the next grant');
            const authorRow = page
                .locator('div')
                .filter({ has: page.getByText('Eligible author', { exact: true }) })
                .filter({ has: page.getByRole('button', { name: 'Revoke Access', exact: true }) })
                .last();
            await authorRow.getByRole('button', { name: 'Revoke Access', exact: true }).click();
            // The removal has a reason of its own; the one typed for a grant is not sent with it.
            const removal = page.getByRole('alertdialog');
            await removal
                .getByLabel('Reason for removing access (optional)', { exact: true })
                .fill('Revoke fixture grant');
            await removal.getByRole('button', { name: 'Revoke access', exact: true }).click();
            await page.getByRole('button', { name: 'Grant access', exact: true }).waitFor();
            assert.deepEqual(
                mutations().map((call) => [call.method, call.body]),
                [
                    ['POST', { user_id: 12, reason: 'Fixture reason' }],
                    ['DELETE', { reason: 'Revoke fixture grant' }],
                ],
            );
            clean(errors);
        } finally {
            await context.close();
        }
    });
    test(`settings ${width}px preserve migration gating and canonical toggle body`, async () => {
        const { page, context, errors } = await open('admin', width, '&panel=settings');
        try {
            const toggle = page.getByLabel(/Translation workspace/);
            await toggle.waitFor();
            assert.equal(await toggle.isDisabled(), true);
            assert.deepEqual(mutations(), []);
            state.settings.localization_migration_ready = true;
            await page.reload();
            await toggle.waitFor();
            await Promise.all([
                page.waitForResponse(
                    (response) =>
                        new URL(response.url()).pathname.endsWith('/iarf-lms/v1/settings') &&
                        response.request().method() === 'POST',
                ),
                toggle.click(),
            ]);
            await page.waitForFunction(
                () =>
                    Array.from(document.querySelectorAll('label'))
                        .find((label) => label.textContent.includes('Translation workspace'))
                        ?.querySelector('input')?.checked === true,
            );
            await page.waitForFunction(
                () =>
                    !Array.from(document.querySelectorAll('input[type=checkbox]')).some(
                        (input) => input.disabled && input.checked,
                    ),
            );
            assert.deepEqual(
                mutations().map((call) => call.body),
                [{ localization_editor_enabled: true }],
            );
            clean(errors);
        } finally {
            await context.close();
        }
    });
}
test('failed first intro chunk recovers once before dirty controls are available', async () => {
    const { page, context, errors } = await open('admin', 390);
    try {
        let blocked = false;
        let releaseFailure;
        let reportRequested;
        const requested = new Promise((resolve) => {
            reportRequested = resolve;
        });
        await page.route(`**/${surfaceFile('CatalogueIntroEditor')}`, async (route) => {
            if (!blocked) {
                blocked = true;
                await new Promise((resolve) => {
                    releaseFailure = resolve;
                    reportRequested();
                });
                return route.abort('failed');
            }
            return route.continue();
        });
        await openHeaderEditor(page);
        await requested;
        await page.getByRole('status').filter({ hasText: 'Opening header editor' }).waitFor();
        assert.equal(
            await page.getByRole('button', { name: 'HTML / Code', exact: true }).count(),
            0,
        );
        assert.equal(
            await page.getByRole('button', { name: 'Save Changes', exact: true }).count(),
            0,
        );
        assert.equal(await page.locator('.iarf-lms-catalog textarea').count(), 0);
        releaseFailure();
        await page.waitForURL((url) => url.searchParams.has('_iarf_chunk_recovery'));
        await page.locator('.catalogue-header-editor').waitFor({ state: 'hidden' });
        await page.getByRole('button', { name: 'Catalogue actions', exact: true }).waitFor();
        assert.equal(blocked, true);
        assert.equal(state.documents.length, 2);
        assert.equal(
            state.documents.filter((url) => url.includes('_iarf_chunk_recovery=')).length,
            1,
        );
        assert.equal(await page.locator('.iarf-lms-catalog textarea').count(), 0);
        assert.deepEqual(mutations(), []);
        await openHeaderEditor(page);
        await page.getByRole('button', { name: 'HTML / Code', exact: true }).click();
        assert.equal(
            await page.locator('.iarf-lms-catalog textarea').inputValue(),
            '<p>Server introduction</p>',
        );
        clean(errors);
    } finally {
        await context.close();
    }
});

test('service-worker-controlled phone catalogue defers editor until intent and retains editing after reload', async () => {
    const { page, context, errors } = await open('admin', 390, '', 'allow');
    try {
        await page.evaluate(async (prefix) => {
            await navigator.serviceWorker.register(`${prefix}sw.js`, { scope: '/' });
            await navigator.serviceWorker.ready;
        }, packagePrefix);
        await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
        await page.reload();
        await page.locator('.catalogue-header-editor').waitFor({ state: 'hidden' });
        await page.getByRole('button', { name: 'Catalogue actions', exact: true }).waitFor();
        const before = await page.evaluate(async () => {
            const entries = await Promise.all(
                (await caches.keys()).map(async (name) =>
                    (await (await caches.open(name)).keys()).map((request) => request.url),
                ),
            );
            return entries.flat();
        });
        assert.equal(
            before.some((url) => url.endsWith(editorFile)),
            false,
            'App precache excludes editor',
        );
        assert.equal(state.assets.includes(editorFile), false);
        await openHeaderEditor(page);
        await page.getByRole('button', { name: 'HTML / Code', exact: true }).click();
        assert.equal(
            await page.locator('.iarf-lms-catalog textarea').inputValue(),
            '<p>Server introduction</p>',
        );
        assert.equal(state.assets.includes(editorFile), true);
        assert.deepEqual(mutations(), []);
        clean(errors);
    } finally {
        await context.close();
    }
});
