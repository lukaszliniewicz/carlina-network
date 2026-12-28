import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The translation window, against a server that keeps the subtitle draft and the
// canonical target. The server applies the rules of the subtitle workspace service: a save is
// checked against the hashes it was written on; an apply writes the saved cues as the canonical
// target and moves the saved draft onto that file. The window must follow what the server holds.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;
let state;

const SOURCE = [
    { start: 0, end: 2, text: 'Hello' },
    { start: 2, end: 4, text: 'World' },
];
const timingOf = (cues) => `timing:${cues.map((cue) => `${cue.start}-${cue.end}`).join(',')}`;
const fresh = () => ({
    contentRevision: 91,
    sourceHash: 'source-1',
    sourceCues: SOURCE,
    target: null,
    targetSeq: 0,
    draft: {
        revision: 0,
        cues: SOURCE.map((cue) => ({ ...cue, text: '' })),
        timing: timingOf(SOURCE),
        targetHash: '',
        sourceHash: 'source-1',
    },
});
const liveTiming = (current) =>
    current.target ? current.target.timing : timingOf(current.sourceCues);
const snapshotOf = (current) => ({
    course_id: 101,
    entity_type: 'syllabus',
    entity_id: 10,
    language: 'fr',
    source_language: 'en',
    timeline_group: 'original',
    content_revision: current.contentRevision,
    source_hash: current.sourceHash,
    source_cues: current.sourceCues,
    target_cues: current.target ? current.target.cues : null,
    target_hash: current.target ? current.target.hash : '',
    target_binding: current.target ? 'current' : 'none',
    target_timing_hash: current.target ? current.target.timing : '',
    timing_hash: liveTiming(current),
    timing_mode: current.target ? 'independent' : 'none',
    draft_basis: current.draft.revision && current.target ? 'target' : 'source',
    draft_timing_hash: current.draft.timing,
    draft_target_hash: current.draft.targetHash,
    draft_cues: current.draft.cues,
    draft_revision: current.draft.revision,
    draft_source_hash: current.draft.sourceHash,
    is_stale:
        current.draft.revision > 0 &&
        (current.draft.sourceHash !== current.sourceHash ||
            current.draft.targetHash !== (current.target ? current.target.hash : '')),
    target_track_id: current.target ? 9 : null,
    source_revision_context: null,
    can_save: true,
    can_apply: true,
    pandrator_bound: null,
});
const refusal = (code, message) => ({ status: 409, body: { code, message } });

// The server's answer to a save: the guards of save_workspace, then the draft is written.
const save = (current, body) => {
    const draft = current.draft;
    if (body.expected_draft_revision !== draft.revision)
        return refusal('subtitle_draft_revision_conflict', 'Reload the subtitle workspace.');
    if (body.expected_source_hash !== current.sourceHash)
        return refusal('subtitle_draft_source_conflict', 'The canonical source changed.');
    if (body.expected_timing_hash && body.expected_timing_hash !== liveTiming(current))
        return refusal('subtitle_draft_timing_conflict', 'The subtitle timing changed.');
    if (current.target && body.expected_target_hash !== current.target.hash)
        return refusal('subtitle_draft_target_conflict', 'The canonical target changed.');
    current.draft = {
        revision: draft.revision + 1,
        cues: body.cues,
        timing: liveTiming(current),
        targetHash: current.target ? current.target.hash : '',
        sourceHash: current.sourceHash,
    };
    return { status: 200, body: snapshotOf(current) };
};

// The server's answer to an apply: its guards, the saved cues become the canonical target, and
// the saved draft is moved onto that file as its next revision.
const apply = (current, body) => {
    const draft = current.draft;
    if (body.expected_draft_revision !== draft.revision)
        return refusal('subtitle_draft_revision_conflict', 'Reload the subtitle workspace.');
    if (body.expected_source_hash !== current.sourceHash)
        return refusal('subtitle_draft_source_conflict', 'The canonical source changed.');
    if (current.target && body.expected_target_hash !== current.target.hash)
        return refusal('subtitle_draft_target_conflict', 'The canonical target changed.');
    if (body.expected_timing_hash && body.expected_timing_hash !== draft.timing)
        return refusal('subtitle_draft_timing_conflict', 'The subtitle timing changed.');
    if (body.expected_revision !== current.contentRevision)
        return refusal('course_revision_conflict', 'The course changed.');
    current.targetSeq += 1;
    current.target = {
        hash: `target-${current.targetSeq}`,
        timing: timingOf(draft.cues),
        cues: draft.cues,
    };
    current.contentRevision += 1;
    if (current.failRebind) {
        return {
            status: 500,
            body: {
                code: 'subtitle_draft_rebind_failed',
                message: 'Server text: the draft was not moved.',
            },
        };
    }
    current.draft = {
        revision: draft.revision + 1,
        cues: draft.cues,
        timing: current.target.timing,
        targetHash: current.target.hash,
        sourceHash: current.sourceHash,
    };
    return { status: 200, body: { content_revision: current.contentRevision } };
};

// The upload path the window used before apply went through the server: it writes the target and
// leaves the saved draft bound to what it was saved against.
const upload = (current) => {
    current.targetSeq += 1;
    current.target = {
        hash: `target-${current.targetSeq}`,
        timing: timingOf(current.draft.cues),
        cues: current.draft.cues,
    };
    current.contentRevision += 1;
    return { status: 200, body: { content_revision: current.contentRevision } };
};

const readBody = (request) =>
    new Promise((resolve) => {
        let text = '';
        request.on('data', (chunk) => {
            text += chunk;
        });
        request.on('end', () => resolve(text ? JSON.parse(text) : {}));
    });

const answer = (response, result) => {
    response.setHeader('Content-Type', 'application/json');
    response.statusCode = result.status ?? 200;
    response.end(JSON.stringify(result.body ?? result));
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-subtitle-apply-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Route, Routes } from 'react-router';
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
                                <Route path="*" element={<SubtitleWorkspace course={course} entities={entities} initialEntityKey="syllabus:10" targetLanguage="fr" onClose={() => undefined} onRevision={() => undefined} onManageMedia={() => undefined} />} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'subtitle-apply-entry.tsx',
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
                name: 'subtitle-server',
                setup(b) {
                    b.onResolve({ filter: /^@\/api\/lms$/ }, () => ({
                        path: 'lms-api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({
                        contents: `
                            const call = async (method, url, body) => {
                                const response = await fetch(url, {
                                    method,
                                    headers: body ? { 'Content-Type': 'application/json' } : {},
                                    body: body ? JSON.stringify(body) : undefined,
                                });
                                const data = await response.json();
                                if (!response.ok) {
                                    throw Object.assign(new Error(data.message), { isAxiosError: true, response: { status: response.status, data } });
                                }
                                return data;
                            };
                            export const getSubtitleWorkspace = () => call('GET', '/__server/workspace');
                            export const saveSubtitleWorkspace = (courseId, identity, draft) => call('PUT', '/__server/workspace', draft);
                            export const applySubtitleWorkspace = (courseId, identity, input) => call('POST', '/__server/apply', input);
                            export const uploadCourseMediaFile = (courseId, file, context) => call('POST', '/__server/upload', context);
                            export const replaceCourseSourceSubtitleRevision = () => { throw new Error('Not used by the translation window.'); };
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
        if (pathname === '/__server/workspace' && request.method === 'GET') {
            answer(response, { status: 200, body: snapshotOf(state) });
            return;
        }
        if (pathname === '/__server/workspace' && request.method === 'PUT') {
            answer(response, save(state, await readBody(request)));
            return;
        }
        if (pathname === '/__server/apply' && request.method === 'POST') {
            answer(response, apply(state, await readBody(request)));
            return;
        }
        if (pathname === '/__server/upload' && request.method === 'POST') {
            answer(response, upload(state));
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

async function until(check, message) {
    for (let attempt = 0; attempt < 200; attempt += 1) {
        if (check()) return;
        await new Promise((resolve) => setTimeout(resolve, 25));
    }
    assert.fail(message);
}

test('a translation applied to the course can be corrected, saved and reopened as current', async () => {
    state = fresh();
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const failures = [];
    page.on('pageerror', (error) => failures.push(String(error)));
    try {
        await page.goto(origin + '/');
        await page.getByLabel('Subtitle cue 1').waitFor();

        await page.getByLabel('Subtitle cue 1').fill('Bonjour');
        await page.getByLabel('Subtitle cue 2').fill('Le monde');
        await page.getByRole('button', { name: 'Save subtitle draft' }).click();
        await until(() => state.draft.revision === 1, 'the first save is stored');

        await page.getByRole('button', { name: 'Apply to course' }).click();
        await page
            .getByRole('dialog', { name: 'Apply translated subtitles?' })
            .getByRole('button', { name: 'Apply to course' })
            .click();
        await until(() => state.target !== null, 'apply writes the canonical target');
        assert.equal(state.draft.revision, 2, 'apply moves the saved draft onto the new file');
        await page
            .getByLabel('Notifications')
            .getByText('Subtitles applied to the course')
            .waitFor();

        await page.getByLabel('Subtitle cue 1').fill('Bonjour !');
        await page.getByRole('button', { name: 'Save subtitle draft' }).click();
        await until(() => state.draft.revision === 3, 'the correction after apply is stored');
        assert.equal(state.draft.cues[0].text, 'Bonjour !');

        await page.goto(origin + '/?reopened=1');
        await page.getByLabel('Subtitle cue 1').waitFor();
        assert.equal(await page.getByLabel('Subtitle cue 1').inputValue(), 'Bonjour !');
        const reopened = await page.evaluate(() =>
            fetch('/__server/workspace').then((response) => response.json()),
        );
        assert.equal(reopened.is_stale, false, 'the reopened draft is current on the applied file');
        assert.deepEqual(failures, []);
    } finally {
        await page.close();
    }
});

test("a saved draft that could not be moved after apply tells the user to reload, in the screen's own words", async () => {
    state = fresh();
    state.failRebind = true;
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    try {
        await page.goto(origin + '/');
        await page.getByLabel('Subtitle cue 1').waitFor();
        await page.getByLabel('Subtitle cue 1').fill('Bonjour');
        await page.getByLabel('Subtitle cue 2').fill('Le monde');
        await page.getByRole('button', { name: 'Save subtitle draft' }).click();
        await until(() => state.draft.revision === 1, 'the first save is stored');
        await page.getByRole('button', { name: 'Apply to course' }).click();
        await page
            .getByRole('dialog', { name: 'Apply translated subtitles?' })
            .getByRole('button', { name: 'Apply to course' })
            .click();
        await page
            .getByText(
                'The subtitles were applied, but the saved draft could not be moved to them.',
            )
            .waitFor();
        assert.equal(
            await page.getByText('Server text: the draft was not moved.').count(),
            0,
            'the server sentence is not shown',
        );
    } finally {
        await page.close();
    }
});
