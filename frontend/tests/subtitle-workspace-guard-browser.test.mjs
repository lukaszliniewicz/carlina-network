import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The subtitle editor under the app's router, with its API module answering one saved draft.
// Typing makes the editor hold unsaved edits, and the browser's Back asks first, as the Back
// button of the course editors does.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const cue = (start, end, text) => ({ start, end, text });
const cues = [cue(0, 2, 'First line'), cue(2, 4, 'Second line')];
const snapshot = {
    course_id: 101,
    entity_type: 'syllabus',
    entity_id: 10,
    language: 'en',
    source_language: 'en',
    timeline_group: 'original',
    content_revision: 91,
    source_hash: 'source-1',
    source_cues: cues,
    target_cues: null,
    target_hash: '',
    target_binding: 'none',
    target_timing_hash: '',
    timing_hash: 'timing-1',
    timing_mode: 'none',
    draft_basis: 'source',
    draft_timing_hash: 'timing-1',
    draft_target_hash: '',
    draft_cues: cues,
    draft_revision: 1,
    draft_source_hash: 'source-1',
    is_stale: false,
    target_track_id: null,
    source_revision_context: null,
    can_save: true,
    can_apply: false,
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-subtitle-guard-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Link, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import SubtitleWorkspace from './src/features/lms/pages/CourseWizard/components/SubtitleWorkspace.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                installUnsavedWorkGuard();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                const course = { id: 101, slug: '101', title: 'First course', source_language: 'en', capabilities: { can_manage_course: true }, media_tracks: [] };
                const entities = [{ key: 'syllabus:10', type: 'syllabus', id: 10, title: 'Unit one' }];
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <BrowserRouter>
                            <Routes>
                                <Route path="/network/other" element={<><p>Other page</p><Link to="/network/subs">Open subtitles</Link></>} />
                                <Route path="/network/subs" element={<SubtitleWorkspace course={course} entities={entities} initialEntityKey="syllabus:10" targetLanguage="" onClose={() => undefined} onRevision={() => undefined} onManageMedia={() => undefined} />} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'subtitle-guard-entry.tsx',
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
                name: 'subtitle-api',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/lms$/ }, () => ({
                        path: 'lms-api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        contents: `
                            const answer = async () => structuredClone(${JSON.stringify(snapshot)});
                            export const getSubtitleWorkspace = answer;
                            export const saveSubtitleWorkspace = answer;
                            export const applySubtitleWorkspace = answer;
                            export const replaceCourseSourceSubtitleRevision = answer;
                            export const uploadCourseMediaFile = answer;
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

test('Back asks before it leaves unsaved subtitle edits, and goes back only when told to', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    try {
        await page.goto(origin + '/network/other');
        await page.getByRole('link', { name: 'Open subtitles' }).click();
        const firstCue = page.getByLabel('Subtitle cue 1');
        await firstCue.waitFor();
        await firstCue.fill('Edited first line');

        await page.goBack({ waitUntil: 'commit', timeout: 1500 }).catch(() => null);
        const question = page.getByRole('alertdialog');
        await question.waitFor();
        assert.match(await question.textContent(), /Leave unsaved subtitle edits\?/);
        await question.getByRole('button', { name: 'Keep editing', exact: true }).click();
        await question.waitFor({ state: 'hidden' });
        assert.equal(await firstCue.inputValue(), 'Edited first line');
        assert.equal(new URL(page.url()).pathname, '/network/subs');

        await page.goBack({ waitUntil: 'commit', timeout: 1500 }).catch(() => null);
        await question.waitFor();
        await question.getByRole('button', { name: 'Discard unsaved edits', exact: true }).click();
        await page.getByText('Other page', { exact: true }).waitFor();
        assert.equal(new URL(page.url()).pathname, '/network/other');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
