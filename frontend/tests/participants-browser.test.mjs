import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { compile } from '@tailwindcss/node';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The participant list of the course workspace, from source. Its API answers five participants
// two at a time, so that paging, the name sort, a failed load and the export can be driven.
const root = path.resolve(import.meta.dirname, '..');
let directory,
    server,
    browser,
    origin,
    stylesheet = '';

const names = ['one', 'two', 'three', 'four', 'five'];
const participant = (index) => ({
    participant_key: `user-${index}`,
    enrollment_id: index,
    user_id: index,
    display_name: `Participant ${names[index - 1]}`,
    email: `participant${index}@example.test`,
    avatar_url: '',
    enrollment_status: 'active',
    progress_percent: 10 * index,
    active_learning_seconds: 600,
    video_active_seconds: 120,
    video_unique_seconds: 120,
    live_minutes_attended: 0,
    assessments_passed: 0,
    assessments_required: 1,
    assignments_submitted: 0,
    assignments_graded: 0,
    completion_status: 'in_progress',
    certificate_status: 'none',
    last_activity_at: '2026-12-20T10:00:00Z',
});
const people = [1, 2, 3, 4, 5].map(participant);

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-participants-'));
    const bundle = await build({
        metafile: true,
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import ParticipantsModule from './src/features/lms/pages/CourseManagementWorkspace/modules/ParticipantsModule.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                window.requests = [];
                const course = { id: 101, slug: '101', title: 'Fixture course' };
                const capabilities = {
                    can_view_participant_identity: true,
                    can_export_learning_data: true,
                    can_manage_completion_rules: location.search.includes('evidence'),
                };
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <div className="p-6">
                            <ParticipantsModule course={course} capabilities={capabilities} />
                        </div>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'participants-entry.tsx',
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
                name: 'participants-api',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            const people = ${JSON.stringify(people)};
                            export const addCourseParticipants = async () => ({ results: [] });
                            export const getLearningParticipants = async (courseId, params = {}) => {
                                window.requests.push(params);
                                if (location.search.includes('failed') && !window.failedOnce) {
                                    window.failedOnce = true;
                                    throw Error('Participants offline');
                                }
                                const start = Number(params.cursor || 0);
                                const items = people.slice(start, start + 2);
                                const next = start + 2 < people.length ? String(start + 2) : null;
                                return { items, next_cursor: next, has_more: Boolean(next) };
                            };
                            export const getLearningParticipant = async (courseId, userId) => ({
                                ...people.find((row) => row.user_id === userId),
                                approval: location.search.includes('noapproval') ? null : { granted: true, changed_at: '2026-12-20 09:30:00', changed_by: 'Staff Manager' },
                                summary: { progress_percent: 10, active_learning_seconds: 600, video_unique_seconds: 120, live_minutes_attended: 0 },
                                media: location.search.includes('media') ? [{ logical_media_key: 'media-7f3a2c91', session_title: 'Week 2: Reading the text', active_seconds: 600, coverage_percent: 80 }, { logical_media_key: 'media-untitled-19', session_title: '', active_seconds: 60, coverage_percent: 10 }] : [],
                                register: location.search.includes('register') ? { sessions: 4, present: 3 } : { sessions: 0, present: 0 },
                                attempts: [],
                                activity: [],
                            });
                            export const updateParticipantEvidence = async (courseId, userId, payload) => {
                                window.evidence = payload;
                                (window.sentEvidence ??= []).push(payload);
                                if (location.search.includes('lost') && window.sentEvidence.length === 1) throw new Error('no answer');
                                return {};
                            };
                        `,
                        loader: 'js',
                    }));
                },
            },
        ],
    });
    const words = new Set();
    for (const file of Object.keys(bundle.metafile.inputs)) {
        const relative = path.relative(root, path.resolve(file));
        if (!relative.startsWith(`src${path.sep}`)) continue;
        for (const word of (await readFile(path.resolve(file), 'utf8')).split(/[\s"'`{}<>;,=]+/)) {
            words.add(word);
        }
    }
    const compiler = await compile(await readFile(path.join(root, 'src/index.css'), 'utf8'), {
        base: path.join(root, 'src'),
        onDependency() {},
    });
    stylesheet = compiler.build([...words]);
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><html><head><style>${stylesheet}</style></head><body><div id="root" class="iarf-network"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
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

async function open(flags = '') {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin + (flags ? `?${flags}` : ''));
    return { page, errors };
}

test("a participant's name opens the record from the keyboard", async () => {
    const { page, errors } = await open();
    try {
        const name = page.getByRole('button', { name: 'Participant one', exact: true });
        await name.waitFor();
        await name.focus();
        await page.keyboard.press('Enter');
        await page.getByLabel('Participant details for Participant one').waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

// Records the text domain of each translation call, as the translators' export reads it.
async function recordTranslationDomains(page) {
    await page.evaluate(() => {
        const original = window.wp.i18n.__;
        window.translationDomains = [];
        window.wp.i18n.__ = (text, domain) => {
            window.translationDomains.push([text, domain]);
            return original(text, domain);
        };
    });
}

// The approval line is translated under the plugin's text domain, or it never reaches translators.
async function assertApprovalDomains(page) {
    const domains = await page.evaluate(() =>
        window.translationDomains
            .filter(([text]) => /approval/.test(text))
            .map(([, domain]) => domain),
    );
    assert.ok(domains.length > 0, 'the approval line is translated');
    assert.deepEqual([...new Set(domains)], ['iarf-network']);
}

test('the record says who gave the manager approval and when, or that none was given', async () => {
    const { page, errors } = await open();
    try {
        await recordTranslationDomains(page);
        await page.getByRole('button', { name: 'Participant one', exact: true }).click();
        await page.getByText(/^Manager approval was given on .* by Staff Manager\.$/).waitFor();
        await assertApprovalDomains(page);
        await page.goto(`${origin}?noapproval`);
        await recordTranslationDomains(page);
        await page.getByRole('button', { name: 'Participant one', exact: true }).click();
        await page
            .getByText('No manager approval has been recorded for this participant.', {
                exact: true,
            })
            .waitFor();
        await assertApprovalDomains(page);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a recording is named by its session, and its key shows only where the session has no title', async () => {
    const { page, errors } = await open('media');
    try {
        await page.getByRole('button', { name: 'Participant one', exact: true }).click();
        await page.getByText('Week 2: Reading the text', { exact: true }).waitFor();
        assert.equal(await page.getByText('media-7f3a2c91', { exact: true }).count(), 0);
        await page.getByText('media-untitled-19', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the name sort lists the participants from A to Z', async () => {
    const { page, errors } = await open();
    try {
        await page.getByText('Showing 2 participants', { exact: true }).waitFor();
        await page
            .locator('select', { has: page.locator('option[value="name"]') })
            .selectOption('name');
        await page.waitForFunction(() =>
            window.requests.some((request) => request.sort === 'name'),
        );
        const sorted = await page.evaluate(() =>
            window.requests.filter((request) => request.sort === 'name'),
        );
        assert.equal(sorted.at(-1).direction, 'asc');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the participant list loads further pages on request and says how many it shows', async () => {
    const { page, errors } = await open();
    try {
        await page.getByText('Showing 2 participants', { exact: true }).waitFor();
        await page.getByRole('button', { name: 'Load more', exact: true }).click();
        await page.getByText('Showing 4 participants', { exact: true }).waitFor();
        await page.getByRole('button', { name: 'Load more', exact: true }).click();
        await page.getByText('Showing 5 participants', { exact: true }).waitFor();
        assert.equal(await page.getByRole('button', { name: 'Load more', exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a participant list that failed says so and offers Try again, without saying that nobody matches', async () => {
    const { page, errors } = await open('failed');
    try {
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(
            await page.getByText('No participant records match', { exact: true }).count(),
            0,
        );
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByRole('button', { name: 'Participant one', exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the export holds every participant, not only the first page', async () => {
    const { page, errors } = await open();
    try {
        await page.getByText('Showing 2 participants', { exact: true }).waitFor();
        await page.evaluate(() => {
            window.exported = [];
            const createObjectURL = URL.createObjectURL.bind(URL);
            URL.createObjectURL = (blob) => {
                window.exported.push(blob);
                return createObjectURL(blob);
            };
        });
        await page.getByRole('button', { name: 'Export current view', exact: true }).click();
        await page.waitForFunction(() => window.exported.length === 1);
        const lines = await page.evaluate(async () =>
            (await window.exported[0].text()).split('\r\n'),
        );
        assert.equal(lines.length, 6, 'the heading and five participants');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('attendance from the registers cannot be typed over, and an approval alone sends no minutes', async () => {
    for (const [search, field] of [
        ['evidence&register', 0],
        ['evidence', 1],
    ]) {
        const { page, errors } = await open(search);
        try {
            await page.getByRole('button', { name: 'Participant one', exact: true }).click();
            await page.getByText('Trusted evidence adjustment', { exact: true }).waitFor();
            assert.equal(await page.getByLabel('Verified attendance minutes').count(), field);
            assert.equal(
                await page.getByText('present at 3 of 4 sessions').count(),
                1 - field,
                'the drawer says where the attendance comes from',
            );
            await page.getByLabel('Manager approval').selectOption('grant');
            await page.getByLabel('Reason', { exact: true }).fill('Finished the course');
            await page.getByRole('button', { name: 'Update evidence' }).click();
            await page.waitForFunction(() => window.evidence);
            assert.deepEqual(await page.evaluate(() => window.evidence), {
                manager_approved: true,
                reason: 'Finished the course',
            });
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});

test('a typed total can be put back to what it was when the record was opened', async () => {
    // The first answer may be lost after the server has stored the number.
    for (const search of ['evidence', 'evidence&lost']) {
        const { page, errors } = await open(search);
        try {
            await page.getByRole('button', { name: 'Participant one', exact: true }).click();
            const minutes = page.getByLabel('Verified attendance minutes');
            const before = await minutes.inputValue();
            for (const [value, count] of [
                ['120', 1],
                [before, 2],
            ]) {
                await minutes.fill(value);
                await page.getByLabel('Reason', { exact: true }).fill('From the sheet');
                await page.getByRole('button', { name: 'Update evidence' }).click();
                await page.waitForFunction((sent) => window.sentEvidence?.length === sent, count);
            }
            assert.deepEqual(
                await page.evaluate(() =>
                    window.sentEvidence.map((sent) => sent.attendance_minutes),
                ),
                [120, Number(before)],
            );
            assert.deepEqual(errors, []);
        } finally {
            await page.close();
        }
    }
});
