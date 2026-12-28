import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdir, mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { setTimeout as delay } from 'node:timers/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { courseAudience, coursesAudience, wholeTime } from './helpers/audience-fixture.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const screenshots = process.env.IARF_AUDIENCE_SCREENSHOTS;
const styles = process.env.IARF_AUDIENCE_STYLES || path.join(root, 'dist/assets');
const tokens = path.resolve(
    root,
    '../wp-content/plugins/iarf-network/inc/appearance-v1/tokens.css',
);
let directory, server, origin, browser;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-audience-browser-'));
    if (screenshots) await mkdir(screenshots, { recursive: true });
    await build({
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"', 'import.meta.env': '{}' },
        logLevel: 'silent',
        outfile: path.join(directory, 'main.js'),
        stdin: {
            resolveDir: root,
            loader: 'tsx',
            contents: `
import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { Link, MemoryRouter, Route, Routes } from 'react-router';
import AudienceModule from './src/features/lms/audience/AudienceModule';
import CourseAudienceCounter from './src/features/lms/audience/CourseAudienceCounter';
import { CourseContext } from './src/features/lms/pages/CourseView/courseContextState';
import AdminStats from './src/features/directory/pages/AdminStats';
import MaterialCard from './src/features/lms/components/MaterialCard';
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
const course = {
    id: 8, slug: 'freedom', title: 'Freedom of conscience', status: 'published', is_enrolled: true,
    feature_flags: { audience: true, course_structure: true }, capabilities: { can_view_content: true },
    syllabus: [
        { id: 11, slug: 'introduction', title: 'Introduction' },
        { id: 12, slug: 'later', title: 'Later', occurrences: [{ id: 13, slug: 'morning', title: 'Morning' }] },
    ],
    ...window.courseOverrides,
};
const reader = {
    id: 58, title: 'Reader', document_requested_language: 'en',
    document_choices: [{
        library_item_id: 9, title: 'Reader', language_codes: ['en'], label: 'English', suitability: 'exact',
        scope_note: '', metadata_only: false, preferred_languages: [], available: true,
        versions: [{ id: 3, language_codes: ['en'], external_url: 'https://files.test/reader.pdf', accessible: true, available: true }],
    }],
};
const Counted = () => (
    <CourseContext.Provider value={{ course }}>
        <CourseAudienceCounter />
        <Link to="/courses/freedom">Course</Link>
        <Link to="/courses/freedom/content/introduction">Introduction</Link>
        <Link to="/courses/freedom/content/morning">Morning</Link>
        <MaterialCard att={{ id: 57, title: 'Slides', url: 'https://files.test/slides.pdf' }} />
        <MaterialCard att={reader} />
        <button>About</button>
    </CourseContext.Provider>
);
createRoot(document.getElementById('root')).render(
    <QueryClientProvider client={client}>
        <MemoryRouter initialEntries={[location.pathname === '/visit' ? '/courses/freedom' : '/']}>
            <Routes>
                <Route path="/courses/:id" element={<Counted />} />
                <Route path="/courses/:id/content/:session" element={<Counted />} />
                <Route path="*" element={location.pathname === '/admin' ? <AdminStats /> : <AudienceModule course={course} />} />
            </Routes>
        </MemoryRouter>
    </QueryClientProvider>,
);
`,
        },
    });
    const sheets = (await readdir(styles).catch(() => [])).filter(
        (name) => name.endsWith('.css') && !name.startsWith('shell-'),
    );
    server = createServer(async (request, response) => {
        const url = new URL(request.url, 'http://fixture');
        const send = (type, body, status = 200) => {
            response.writeHead(status, { 'Content-Type': type });
            response.end(body);
        };
        if (url.pathname.startsWith('/wp-json/')) {
            const period = url.searchParams.get('period');
            const answer = {
                '/wp-json/iarf-lms/v1/courses/8/management/audience':
                    period === 'all' ? wholeTime : courseAudience,
                '/wp-json/iarf-lms/v1/courses/8/audience': { counted: 1 },
                '/wp-json/iarf/v1/admin/stats/courses': coursesAudience,
            }[url.pathname];
            return send(
                'application/json',
                JSON.stringify(answer ?? { code: 'fixture', message: 'Out of order.' }),
                answer ? 200 : 500,
            );
        }
        if (url.pathname === '/tokens.css') return send('text/css', await readFile(tokens));
        if (/^\/main\.(js|css)$/.test(url.pathname))
            return send(
                url.pathname.endsWith('css') ? 'text/css' : 'text/javascript',
                await readFile(path.join(directory, url.pathname.slice(1))),
            );
        if (url.pathname.startsWith('/css/') && sheets.includes(path.basename(url.pathname)))
            return send('text/css', await readFile(path.join(styles, path.basename(url.pathname))));
        if (!['/', '/admin', '/visit'].includes(url.pathname)) return send('text/plain', '', 404);
        return send(
            'text/html',
            `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${sheets.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}<link rel="stylesheet" href="/tokens.css"><link rel="stylesheet" href="/main.css"><script>${wpI18nStubScript}window.courseOverrides=${url.searchParams.get('course') || '{}'};window.IARF_Settings={root:'/wp-json/',nonce:'fixture',user_id:5,app_root:'/network'};</script></head><body><main class="iarf-network" data-iarf-app="network" data-iarf-appearance="v1" data-iarf-product="network" style="background:var(--iarf-appearance-canvas)"><div id="root" style="padding:16px"></div></main><script type="module" src="/main.js"></script></body></html>`,
        );
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch();
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
    if (directory) await rm(directory, { recursive: true, force: true });
});

const open = async (address, { width = 1280, colorScheme = 'light' } = {}) => {
    const page = await browser.newPage({
        viewport: { width, height: 1000 },
        colorScheme,
        locale: 'en-GB',
    });
    // Fake timers: a page is counted after a moment in view.
    await page.clock.install();
    page.problems = [];
    page.counted = [];
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === '/wp-json/iarf-lms/v1/courses/8/audience')
            for (const event of request.postDataJSON().events)
                page.counted.push(Object.values(event).join(' '));
    });
    page.on('pageerror', (error) => page.problems.push(error.message));
    await page.goto(origin + address);
    return page;
};
const shoot = (page, name) =>
    screenshots && page.screenshot({ path: path.join(screenshots, `${name}.png`), fullPage: true });
/** What a page has counted, once that many counts were sent and no more follow. */
const countedBy = async (page, expected) => {
    for (let tries = 0; tries < 50 && page.counted.length < expected; tries += 1) await delay(100);
    await delay(250);
    return page.counted.toSorted();
};

test('a course shows how many came, what they opened and how far they watched', async () => {
    for (const [width, colorScheme] of [
        [1280, 'light'],
        [1280, 'dark'],
        [390, 'light'],
    ]) {
        const page = await open('/', { width, colorScheme });
        await page.getByRole('heading', { name: 'Audience' }).waitFor();
        const figures = await page.locator('.audience__figures').innerText();
        assert.match(figures, /Members who opened it\s+63/);
        assert.match(figures, /Times opened\s+251\s+37 by people not signed in/);
        assert.match(figures, /Recordings played\s+96\s+44 to the end/);
        const first = page.getByRole('row', { name: /an introduction/ });
        assert.deepEqual((await first.getByRole('cell').allInnerTexts()).slice(0, 4), [
            '97',
            '49',
            '52',
            '33',
        ]);
        assert.match(
            await first.locator('.audience-curve').getAttribute('title'),
            /^83% got a quarter of the way, 69% half, 60% three quarters and 54% to the end\.$/,
        );
        assert.match(
            await page.getByRole('row', { name: /Session 9/ }).innerText(),
            /No longer in the course/,
        );
        await page.locator('.iarf-chart__slot').nth(14).hover();
        assert.match(
            await page.locator('.iarf-chart__tooltip').innerText(),
            /15 December 2026\s+Members\s+21\s+Not signed in\s+6/,
        );
        await shoot(page, `course-${width}-${colorScheme}`);
        assert.equal(
            await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1),
            false,
        );
        assert.deepEqual(page.problems, []);
        await page.close();
    }
});

test('the whole time says nothing about people, whose markers are gone', async () => {
    const page = await open('/');
    await page.getByLabel('Period').selectOption('all');
    await page.getByRole('heading', { name: 'Opened each month' }).waitFor();
    assert.doesNotMatch(await page.locator('.audience__figures').innerText(), /Members who/);
    assert.equal(await page.getByRole('columnheader', { name: /^Members/ }).count(), 0);
    assert.deepEqual(page.problems, []);
    await page.close();
});

test('administrators compare courses, and a failed overview says so', async () => {
    const page = await open('/admin');
    // The overview has no answer here: an error, never a page of zeros.
    await page.getByRole('alert').waitFor();
    await page.getByRole('button', { name: 'Courses', exact: true }).click();
    const rows = page.locator('.analytics-courses tbody tr');
    await rows.first().waitFor();
    assert.deepEqual(await rows.locator('a').allInnerTexts(), [
        'Freedom of conscience',
        'A quiet course',
    ]);
    assert.equal(
        await rows.locator('a').first().getAttribute('href'),
        '/network/courses/freedom/manage/audience/',
    );
    assert.match(await rows.nth(1).innerText(), /Not published/);
    await shoot(page, 'admin-courses');
    assert.deepEqual(page.problems, []);
    await page.close();
});

test('a visit counts the course, each session seen and each file followed, once', async () => {
    const page = await open('/visit');
    await page.getByText('Slides').waitFor();
    await page.clock.runFor(3200);
    assert.deepEqual(await countedBy(page, 1), ['course 8 open']);
    // Passed through without staying.
    await page.getByRole('link', { name: 'Introduction' }).click();
    await page.clock.runFor(300);
    await page.getByRole('link', { name: 'Morning' }).click();
    await page.getByText('Slides').click();
    await page.getByRole('button', { name: 'About' }).click();
    await page.getByText('Slides').click();
    await page.getByRole('link', { name: /Reader/ }).click();
    await page.clock.runFor(3200);
    await page.getByRole('link', { name: 'Course', exact: true }).click();
    await page.clock.runFor(2800);
    assert.deepEqual(await countedBy(page, 3), [
        'course 8 open',
        'resource 57 open',
        'resource 58 open',
        'session 13 open',
    ]);
    assert.deepEqual(page.problems, []);
    await page.close();
});

test('staff, previews and courses that are not counted send nothing', async () => {
    for (const overrides of [
        { capabilities: { can_manage_course: true } },
        { is_instructor: true },
        { read_only_preview: true },
        { feature_flags: { audience: false } },
    ]) {
        const page = await open(`/visit?course=${encodeURIComponent(JSON.stringify(overrides))}`);
        await page.getByText('Slides').click();
        await page.clock.runFor(2800);
        assert.deepEqual(await countedBy(page, 0), [], JSON.stringify(overrides));
        await page.close();
    }
});
