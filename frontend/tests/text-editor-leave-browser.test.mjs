import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The text editor from source, under the app's router, with its page API answering one text.
// Leaving with unsaved typing saves first (the Back link and the browser's Back alike), a
// reload asks the browser, and a re-read that fails once the text is open keeps the editor.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const page = {
    id: 1,
    syllabus_id: 10,
    title: 'Opening text',
    language: 'en',
    source_language: 'en',
    fallback: false,
    body: '<p>Hello there</p>',
    body_hash: 'hash-1',
    word_count: 2,
    reading_minutes: 1,
    outline: [],
    state: 'draft',
    differs_from_published: null,
    updated_at: '2026-12-25T08:00:00Z',
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-text-editor-leave-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Link, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import PageEditorScreen from './src/features/lms/pages/textEditor/PageEditorScreen.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                installUnsavedWorkGuard();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                window.queryClient = client;
                const course = { id: 101, slug: '101', title: 'First course', source_language: 'en', language: 'en', content_revision: 91, capabilities: { can_manage_course: true }, feature_flags: { course_structure: true }, syllabus: [], structure: { pages: [] }, media_tracks: [] };
                function Editor() {
                    return <PageEditorScreen course={course} pageId={1} language="" onRevision={() => undefined} />;
                }
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <BrowserRouter>
                            <Routes>
                                <Route path="/network/other" element={<><p>Second page</p><Link to="/network/texts/1" state={{ returnTo: '/network/other', returnLabel: 'Other page' }}>Open text</Link></>} />
                                <Route path="/network/texts/1" element={<Editor />} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'text-editor-leave-entry.tsx',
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
                name: 'text-editor-api',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/lms$/ }, () => ({
                        path: 'lms-api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/lms\/pages$/ }, () => ({
                        path: 'pages-api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^lms-api$/, namespace: 'fixture' }, () => ({
                        contents: `export const getCourse = async () => structuredClone(${JSON.stringify(courseFixture())});`,
                        loader: 'js',
                    }));
                    b.onLoad({ filter: /^pages-api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            const fail = (status) => Object.assign(new Error('Unavailable'), { status });
                            window.attempts = 0;
                            window.writes = [];
                            window.failReads = false;
                            let page = structuredClone(${JSON.stringify(page)});
                            let revision = 91;
                            export const getCoursePageDraft = async () => {
                                window.attempts += 1;
                                if (window.failReads) throw fail(503);
                                return structuredClone(page);
                            };
                            export const updateCoursePage = async (courseId, pageId, params) => {
                                // A write takes a network round trip; the browser's Back is replayed after it.
                                await new Promise((resolve) => setTimeout(resolve, 150));
                                window.writes.push(params);
                                revision += 1;
                                page = { ...page, title: params.title ?? page.title, body: params.body ?? page.body, body_hash: 'hash-' + revision };
                                return { ...structuredClone(page), content_revision: revision, removed: [], checks: [], dry_run: false };
                            };
                            export const getPageTranslation = async () => { throw fail(404); };
                            export const savePageTranslation = async () => { throw fail(503); };
                            export const pageApiError = (error) => (error && typeof error.status === 'number' ? { status: error.status, code: '' } : null);
                            export const FIGURE_FILE_TYPES = [];
                            export const startFigureUpload = async () => { throw fail(503); };
                            export const putFigureBytes = async () => { throw fail(503); };
                            export const completeFigureUpload = async () => { throw fail(503); };
                        `,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script>`,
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

function courseFixture() {
    return {
        id: 101,
        slug: '101',
        title: 'First course',
        source_language: 'en',
        language: 'en',
        content_revision: 91,
        capabilities: { can_manage_course: true },
        feature_flags: { course_structure: true },
        syllabus: [],
        structure: { pages: [] },
        media_tracks: [],
    };
}

const titleField = (view) => view.getByLabel('Text:', { exact: true });
const backLink = (view) => view.getByRole('link', { name: 'Other page', exact: true });
const failure = () => 'The text could not be opened';

async function openEditor() {
    const view = await browser.newPage();
    view.setDefaultTimeout(10_000);
    const errors = [];
    const native = [];
    view.on('pageerror', (error) => errors.push(String(error)));
    view.on('dialog', async (dialog) => {
        native.push(dialog.type());
        await dialog.dismiss();
    });
    await view.goto(origin + '/network/other');
    await view.getByRole('link', { name: 'Open text' }).click();
    await titleField(view).waitFor();
    // Typed by the keyboard: a browser counts that as the member's own action, so its Back is
    // not refused as a repeat after the save.
    await titleField(view).click();
    await view.keyboard.press('End');
    await view.keyboard.type(', edited');
    return { view, errors, native };
}

test('a reload with unsaved typing asks the browser first', async () => {
    const { view, errors, native } = await openEditor();
    try {
        await view.reload({ timeout: 1500 }).catch(() => undefined);
        assert.deepEqual(native, ['beforeunload']);
        assert.equal(await titleField(view).inputValue(), 'Opening text, edited');
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});

test('the Back link saves the text first, then goes back', async () => {
    const { view, errors } = await openEditor();
    try {
        await backLink(view).click();
        await view.waitForURL(/\/network\/other$/);
        assert.equal(new URL(view.url()).pathname, '/network/other');
        const writes = await view.evaluate(() => window.writes.length);
        assert.equal(writes, 1);
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});

test('the browser\u2019s Back saves the text first, then goes back', async () => {
    const { view, errors } = await openEditor();
    try {
        await view.goBack({ waitUntil: 'commit', timeout: 5000 }).catch(() => null);
        await view.waitForURL(/\/network\/other$/);
        assert.equal(new URL(view.url()).pathname, '/network/other');
        assert.equal(await view.evaluate(() => window.writes.length), 1);
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});

test('a re-read that fails after the connection returns keeps the open text', async () => {
    const { view, errors } = await openEditor();
    try {
        // Whether or not the text is read again, the open editor stays: a failed read is not a
        // reason to replace a text that is on screen.
        await view.evaluate(() => {
            window.failReads = true;
            window.dispatchEvent(new Event('offline'));
            window.dispatchEvent(new Event('online'));
        });
        await view.waitForTimeout(500);
        assert.equal(await view.getByText(failure(), { exact: true }).count(), 0);
        assert.equal(await titleField(view).inputValue(), 'Opening text, edited');
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});

test('a background re-read that fails keeps the open text', async () => {
    const { view, errors } = await openEditor();
    try {
        const before = await view.evaluate(() => window.attempts);
        await view.evaluate(() => {
            window.failReads = true;
            void window.queryClient.invalidateQueries({ queryKey: ['lms-page-draft'] });
        });
        await view.waitForFunction((count) => window.attempts > count, before);
        await view.waitForTimeout(200);
        assert.equal(await view.getByText(failure(), { exact: true }).count(), 0);
        assert.equal(await titleField(view).inputValue(), 'Opening text, edited');
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});

test('a copy kept on a phone opens as "Your version", and the toolbar keeps a way back to it', async () => {
    const view = await browser.newPage();
    view.setDefaultTimeout(10_000);
    const errors = [];
    view.on('pageerror', (error) => errors.push(String(error)));
    try {
        await view.setViewportSize({ width: 375, height: 760 });
        await view.goto(origin + '/network/other');
        // A draft kept against an earlier server copy of this text (its hash is not the page's).
        await view.evaluate(() =>
            localStorage.setItem(
                'iarf-lms-text-draft:101:1',
                JSON.stringify({
                    courseId: 101,
                    pageId: 1,
                    baseHash: 'hash-0',
                    title: 'Opening text',
                    body: '<p>A passage typed on the phone</p>',
                    keptAt: Date.now(),
                }),
            ),
        );
        await view.getByRole('link', { name: 'Open text' }).click();
        await titleField(view).waitFor();
        await view.getByRole('button', { name: 'Show them to copy from' }).click();
        const copy = view.getByRole('dialog', { name: 'Your version' });
        await copy.waitFor();
        assert.match(await copy.innerText(), /A passage typed on the phone/);
        await view.keyboard.press('Escape');
        await copy.waitFor({ state: 'detached' });
        assert.equal(
            await view.getByRole('button', { name: 'Your version', exact: true }).count(),
            1,
        );
        assert.deepEqual(errors, []);
    } finally {
        await view.close();
    }
});
