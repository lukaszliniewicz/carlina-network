import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The text a learner is reading, from source in a real browser. A background reload that fails
// keeps the text on the screen with a notice and a retry; only a text that was never loaded shows
// the error screen. The text request is a stand-in that refuses with 403, so the query does not
// retry and the failure comes at once.
const root = path.resolve(import.meta.dirname, '..');
const TITLE = 'Reading one';
const PARAGRAPH = 'The paragraph the learner is reading.';
const NOTICE = `“${TITLE}” could not be loaded.`;
let directory, server, browser, origin;

const entry = `
    import React from 'react';
    import { createRoot } from 'react-dom/client';
    import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
    import { BrowserRouter } from 'react-router';
    import CourseTextPage from './src/features/lms/pages/CourseView/texts/CourseTextPage.tsx';
    const text = {
        id: 501, syllabus_id: 10, title: '${TITLE}', language: 'en', source_language: 'en',
        fallback: false, body: '<p>${PARAGRAPH}</p>', body_hash: 'hash-1', word_count: 6,
        reading_minutes: 1, outline: [], state: 'published', differs_from_published: null,
        updated_at: '2026-12-01T10:00:00Z',
    };
    const course = {
        id: 1, slug: '1', title: 'Course', description: '', status: 'published', type: 'self-paced',
        source_language: 'en', instructor_id: 0, content_revision: 7, published_revision: 7,
        structure: { pages: [{ id: 501, syllabus_id: 10, title: '${TITLE}', language: 'en' }] },
    };
    const unit = { id: 10, title: 'Unit one', slug: 'unit-one' };
    window.textBody = text;
    window.fixture = { failure: new URLSearchParams(location.search).has('fail') };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    window.client = client;
    createRoot(document.getElementById('root')).render(
        <QueryClientProvider client={client}>
            <BrowserRouter>
                <CourseTextPage
                    course={course}
                    unit={unit}
                    textId="501"
                    language="en"
                    previewDraft={false}
                    canViewContent
                    contentLanguagePath={(value) => value}
                    nextSessionLine={null}
                    draftNotice={null}
                    accessNotice={() => null}
                />
            </BrowserRouter>
        </QueryClientProvider>,
    );
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-text-refresh-'));
    await build({
        stdin: {
            contents: entry,
            resolveDir: root,
            sourcefile: 'course-text-refresh-entry.tsx',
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
                name: 'course-text-refresh-stand-ins',
                setup(b) {
                    // The API barrel stays real; only the text read is replaced.
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            export * from ${JSON.stringify(path.join(root, 'src/api/index.ts'))};
                            export const getCourseText = (courseId, textId) => {
                                if (window.fixture.failure) {
                                    return Promise.reject(Object.assign(new Error('Forbidden'), {
                                        isAxiosError: true,
                                        response: { status: 403, data: {} },
                                    }));
                                }
                                return Promise.resolve(JSON.parse(JSON.stringify(window.textBody)));
                            };
                        `,
                        loader: 'ts',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    const page = `<!doctype html><html lang="en-GB"><head><meta charset="utf-8"></head><body><div id="root"></div><script>window.IARF_Settings={user_id:0,root:'/wp-json/',app_root:'/network'};${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`;
    server = createServer(async (request, response) => {
        if (new URL(request.url, 'http://localhost').pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(page);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
});

async function openText(query = '') {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${origin}/network/courses/1/content/unit-one/text/501/${query}`);
    return { context, page };
}

test('a failed background reload keeps the text being read, and a retry brings it back', async () => {
    const { context, page } = await openText();
    try {
        await page.getByText(PARAGRAPH).waitFor({ timeout: 5000 });

        await page.evaluate(() => {
            window.fixture.failure = true;
            return window.client.invalidateQueries({ queryKey: ['lms-course-text'] });
        });
        await page.getByText(NOTICE).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText(PARAGRAPH).isVisible(), true, 'the text stays');

        await page.evaluate(() => {
            window.fixture.failure = false;
        });
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByText(NOTICE).waitFor({ state: 'detached', timeout: 5000 });
        assert.equal(await page.getByText(PARAGRAPH).isVisible(), true);
    } finally {
        await context.close();
    }
});

test('a text that was never loaded shows the error screen', async () => {
    const { context, page } = await openText('?fail=1');
    try {
        await page.getByText(NOTICE).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText(PARAGRAPH).count(), 0);
        assert.equal(await page.getByRole('button', { name: 'Try again', exact: true }).count(), 1);
    } finally {
        await context.close();
    }
});
