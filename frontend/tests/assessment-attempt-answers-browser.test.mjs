import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// A learner's answers on the attempt page, from source in a real browser. The server is a stand-in
// that can refuse a save, or store it and lose the reply. What is typed must survive a file being
// added or removed, and a save whose reply was lost must not block the next one.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const entry = `
    import React from 'react';
    import { createRoot } from 'react-dom/client';
    import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
    import { MemoryRouter, Route, Routes } from 'react-router';
    import CourseAssessmentAttempt from './src/features/lms/pages/CourseAssessmentAttempt/index.tsx';
    import { installUnsavedWorkGuard } from '@/shared/unsaved/unsavedWork';
    import { mountFeedbackSystem } from '@/shared/feedback';
    installUnsavedWorkGuard();
    mountFeedbackSystem();
    // A test may give its own attempt, course work item or learner note through window.scenario.
    const scenario = window.scenario || {};
    const item = (uuid, prompt) => ({
        item_uuid: uuid, item_type: 'long_answer', prompt, points: 5, guidance: '', options: [],
        settings: {}, placement_id: 7,
    });
    window.attemptBase = {
        id: 77, status: scenario.status ?? 'in_progress', attempt_number: 1, evaluation_mode: 'practice',
        passed: null, points_earned: null, points_possible: 10,
        server_deadline_at: scenario.deadline_at ?? null, deadline_at: scenario.deadline_at ?? null,
        learner_note: scenario.learner_note ?? null,
        policy: { max_attempts: scenario.max_attempts ?? 1 }, rubric_scores: [], responses: [], artifacts: [],
        assessment: {
            title: 'Two questions', assessment_type: 'quiz', instructions: '', rubric: [],
            items: [
                item('a', 'Explain the first idea.'),
                item('b', 'Explain the second idea.'),
                { ...item('c', 'Attach your notes.'), item_type: 'file_submission' },
            ],
        },
    };
    window.work = {
        groups: {
            'Unit one': [{
                placement_id: 7, title: 'Two questions', state: 'open', assessment_type: 'quiz',
                scope: null, due_at: null, attempt: { id: 77 }, max_attempts: scenario.max_attempts ?? 1,
                attempts_used: 1, ...(scenario.work || {}),
            }],
        },
    };
    window.reads = window.reads || { workFails: 0, attemptFails: 0 };
    window.fixture = {
        revision: 1, responses: scenario.responses ?? {}, savedAt: scenario.saved_at ?? null, artifacts: [], nextArtifactId: 1,
        failSaves: 0, loseAfterStoring: 0, puts: [], submits: 0, refusedAsMoved: 0, submittedWith: null, starts: 0,
        statusOverride: null, submitSucceeds: Boolean(scenario.submitSucceeds),
        refuseAfterDeadline: Boolean(scenario.refuseAfterDeadline),
        nextDeadlineSeconds: scenario.nextDeadlineSeconds ?? null,
        submitStatus: scenario.submitStatus ?? 'needs_grading',
        closedStatus: scenario.closedStatus ?? 'needs_grading',
        failSubmits: scenario.failSubmits ?? 0,
        closeWhileOffline: Boolean(scenario.closeWhileOffline),
    };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    window.client = client;
    createRoot(document.getElementById('root')).render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/courses/' + (scenario.course ?? '1') + '/placements/7']}>
                <Routes>
                    <Route path="/courses/:id/placements/:placementId" element={<CourseAssessmentAttempt />} />
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>,
    );
`;

// The attempt API stands in for the server: revisions are checked as the server checks them, a
// refused save is not stored, and a lost reply comes after the save has been stored.
const standIn = `
    export * from ${JSON.stringify(path.join(root, 'src/api/index.ts'))};
    const state = () => window.fixture;
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    const refusal = (status, data) =>
        Object.assign(new Error('The server refused the request.'), {
            isAxiosError: true,
            response: { status, data },
        });
    const lost = () => Object.assign(new Error('Network Error'), { isAxiosError: true });
    const snapshot = () =>
        JSON.parse(
            JSON.stringify({
                ...window.attemptBase,
                attempt_revision: state().revision,
                responses: Object.keys(state().responses).map((item_uuid) => ({
                    item_uuid,
                    response: state().responses[item_uuid],
                    points: null,
                    feedback: null,
                    saved_at: state().savedAt,
                })),
                artifacts: state().artifacts,
                status: state().statusOverride ?? window.attemptBase.status,
                deadline_at: window.attemptBase.server_deadline_at,
                server_now: new Date().toISOString(),
                expired:
                    (state().statusOverride ?? window.attemptBase.status) === 'in_progress' &&
                    Boolean(window.attemptBase.server_deadline_at) &&
                    Date.now() >= Date.parse(window.attemptBase.server_deadline_at),
            }),
        );
    const checkRevision = (expected) => {
        if (Number(expected) !== state().revision)
            throw refusal(409, { code: 'attempt_revision_conflict', current_revision: state().revision });
    };
    // A read that fails while its counter is above zero, as on a poor connection.
    const failRead = async (counter) => {
        if (window.reads[counter] > 0) {
            window.reads[counter] -= 1;
            await wait(50);
            throw lost();
        }
    };
    export const getCourse = async (name) => {
        window.reads.courses = [...(window.reads.courses || []), name];
        await failRead('courseFails');
        return { id: 1, slug: 'first-course' };
    };
    export const getCourseWork = async (courseId) => {
        window.reads.workOf = [...(window.reads.workOf || []), courseId];
        await failRead('workFails');
        return JSON.parse(JSON.stringify(window.work));
    };
    export const getAssessmentAttempt = async () => {
        await failRead('attemptFails');
        return snapshot();
    };
    export const startAssessmentAttempt = async () => {
        state().starts += 1;
        if (!state().nextDeadlineSeconds) throw refusal(409, {});
        const deadline = new Date(Date.now() + state().nextDeadlineSeconds * 1000).toISOString();
        Object.assign(window.attemptBase, {
            id: 78,
            attempt_number: window.attemptBase.attempt_number + 1,
            status: 'in_progress',
            server_deadline_at: deadline,
            deadline_at: deadline,
        });
        Object.assign(state(), { statusOverride: null, responses: {}, artifacts: [] });
        await wait(50);
        return snapshot();
    };
    export const submitAssessmentAttempt = async (courseId, attemptId, expected, atDeadline = false) => {
        // A page that hands in by itself is refused when the deadline has moved; nothing is submitted.
        const end = window.attemptBase.server_deadline_at;
        if (atDeadline && state().failSubmits === 0 && (!end || Date.parse(end) - 30_000 > Date.now())) {
            state().refusedAsMoved += 1;
            await wait(50);
            throw refusal(409, { code: 'assessment_deadline_moved' });
        }
        state().submits += 1;
        state().submittedWith = JSON.parse(JSON.stringify(state().responses));
        if (state().failSubmits > 0) {
            state().failSubmits -= 1;
            // The server may close the attempt while this device cannot reach it.
            if (state().closeWhileOffline) state().statusOverride = state().closedStatus;
            await wait(50);
            throw lost();
        }
        if (!state().submitSucceeds) throw refusal(409, {});
        state().statusOverride = state().submitStatus;
        await wait(50);
        return snapshot();
    };
    export const saveAssessmentResponse = async (courseId, attemptId, itemUuid, value, expected) => {
        checkRevision(expected);
        if (state().refuseAfterDeadline && Date.now() > Date.parse(window.attemptBase.deadline_at)) {
            state().statusOverride = state().closedStatus;
            throw refusal(409, { code: 'assessment_deadline_passed' });
        }
        state().puts.push({ itemUuid, attemptId, value: JSON.parse(JSON.stringify(value)) });
        if (state().failSaves > 0) {
            state().failSaves -= 1;
            await wait(50);
            throw refusal(503, {});
        }
        state().responses[itemUuid] = JSON.parse(JSON.stringify(value));
        state().revision += 1;
        if (state().loseAfterStoring > 0) {
            state().loseAfterStoring -= 1;
            await wait(50);
            throw lost();
        }
        await wait(50);
        return snapshot();
    };
    export const uploadAssessmentArtifact = async (courseId, attemptId, itemUuid, file, expected) => {
        checkRevision(expected);
        state().artifacts.push({
            id: state().nextArtifactId++,
            item_uuid: itemUuid,
            filename: file.name,
            bytes: file.size,
            scan_status: 'clean',
            download_url: '#',
        });
        state().revision += 1;
        await wait(50);
        return snapshot();
    };
    export const removeAssessmentArtifact = async (courseId, attemptId, artifactId, expected) => {
        checkRevision(expected);
        state().artifacts = state().artifacts.filter((artifact) => artifact.id !== Number(artifactId));
        state().revision += 1;
        await wait(50);
        return snapshot();
    };
`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-assessment-answers-'));
    await build({
        stdin: {
            contents: entry,
            resolveDir: root,
            sourcefile: 'assessment-answers-entry.tsx',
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
                name: 'assessment-answers-stand-ins',
                setup(b) {
                    // The API barrel stays real; the attempt calls are replaced by the stand-in server.
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        contents: standIn,
                        loader: 'ts',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    const page = `<!doctype html><html lang="en-GB"><head><meta charset="utf-8"><style>.hidden{display:none}.sticky{position:sticky}</style></head><body><div id="root"></div><script>window.IARF_Settings={user_id:5,root:'/wp-json/',app_root:'/network'};${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`;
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

async function openAttempt() {
    const context = await browser.newContext();
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}/`);
    await page.getByText('Explain the first idea.').waitFor({ timeout: 5000 });
    return { context, page, errors };
}

// Opens the page with reads that fail before the first page load, so the first read fails.
// Opens the page with the scenario the test describes: its course work item, attempt or note.
async function openScenario(scenario) {
    const context = await browser.newContext();
    await context.addInitScript((value) => {
        window.scenario = value;
    }, scenario);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}/`);
    return { context, page, errors };
}

// An attempt with a time limit, on a clock the test moves: it opens with time to spare, however busy the
// host is, and then goes on from just before the end, or past it.
async function openTimed(scenario = {}, left = 50_000) {
    const context = await browser.newContext();
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const deadline = Date.now() + left;
    await page.clock.install({ time: deadline - left });
    await page.addInitScript(
        (value) => {
            window.scenario = value;
        },
        { ...scenario, deadline_at: new Date(deadline).toISOString() },
    );
    await page.goto(`${origin}/`);
    await firstAnswer(page).waitFor({ timeout: 20000 });
    return {
        context,
        page,
        errors,
        // Stands still this many milliseconds before the end, until page.clock.resume().
        stopBefore: (milliseconds) => page.clock.pauseAt(deadline - milliseconds),
        passTheEnd: () => page.clock.fastForward(left),
    };
}

async function openWithReadFailures(reads) {
    const context = await browser.newContext();
    await context.addInitScript((value) => {
        window.reads = value;
    }, reads);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}/`);
    return { context, page, errors };
}

const firstAnswer = (page) => page.getByPlaceholder('Write your response…').nth(0);
const secondAnswer = (page) => page.getByPlaceholder('Write your response…').nth(1);
// Clicking the prompt takes the focus out of the answer, which saves it.
const leaveAnswer = (page) => page.getByText('Explain the first idea.').click();
const attachNotes = (page) =>
    page.locator('input[type=file]').setInputFiles({
        name: 'notes.pdf',
        mimeType: 'application/pdf',
        buffer: Buffer.from('notes'),
    });
const serverAnswer = (page, uuid) =>
    page.evaluate((key) => window.fixture.responses[key]?.text ?? null, uuid);

// Saves the first answer as "First words", so that the server holds an older copy of it.
async function saveFirstAnswer(page) {
    await firstAnswer(page).fill('First words');
    await leaveAnswer(page);
    await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
}

test('text typed after a save was lost stays when a file is added', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await saveFirstAnswer(page);
        await firstAnswer(page).fill('First words and more');
        await page.evaluate(() => {
            window.fixture.failSaves = 1;
        });
        await leaveAnswer(page);
        await attachNotes(page);
        await page.getByText('notes.pdf', { exact: true }).waitFor({ timeout: 5000 });
        assert.equal(await firstAnswer(page).inputValue(), 'First words and more');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('adding or removing a file does not touch typed text', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await saveFirstAnswer(page);
        await firstAnswer(page).fill('First words and more');
        await page.evaluate(() => {
            window.fixture.failSaves = 1;
        });
        await leaveAnswer(page);
        await attachNotes(page);
        await page.getByText('notes.pdf', { exact: true }).waitFor({ timeout: 5000 });
        assert.equal(await firstAnswer(page).inputValue(), 'First words and more');
        await page.getByRole('button', { name: 'Remove notes.pdf' }).click();
        await page
            .getByText('notes.pdf', { exact: true })
            .waitFor({ state: 'detached', timeout: 5000 });
        assert.equal(await firstAnswer(page).inputValue(), 'First words and more');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a save whose reply was lost, and that the server stored, counts as saved', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Kept words');
        await page.evaluate(() => {
            window.fixture.loseAfterStoring = 1;
        });
        await leaveAnswer(page);
        await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('Save failed', { exact: true }).count(), 0);
        assert.equal(
            await page.evaluate(() => window.fixture.puts.length),
            1,
            'the stored answer is not sent again',
        );
        assert.equal(await serverAnswer(page, 'a'), 'Kept words');

        // The next answer goes through with the revision the server now has.
        await secondAnswer(page).fill('Second words');
        await leaveAnswer(page);
        await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
        assert.equal(await serverAnswer(page, 'b'), 'Second words');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the first press on Submit goes through while the cursor is in a text answer', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await secondAnswer(page).fill('Second words');
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        await page.getByRole('dialog').waitFor({ timeout: 3000 });
        await page.getByRole('dialog').getByRole('button', { name: 'Submit attempt' }).click();
        await page.waitForFunction(() => window.fixture.submits > 0, undefined, { timeout: 3000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('leaving an answer that has not changed sends nothing', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await saveFirstAnswer(page);
        const sent = await page.evaluate(() => window.fixture.puts.length);
        await firstAnswer(page).click();
        await leaveAnswer(page);
        await page.waitForTimeout(300);
        assert.equal(await page.evaluate(() => window.fixture.puts.length), sent);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a course work that fails to load says so and can be tried again', async () => {
    const { context, page, errors } = await openWithReadFailures({ workFails: 1, attemptFails: 0 });
    try {
        await page.getByText('Your course work could not be loaded.').waitFor({ timeout: 5000 });
        assert.equal(
            await page
                .getByText('This activity is not part of the current published course.')
                .count(),
            0,
        );
        await page.getByRole('button', { name: 'Try again' }).click();
        await page.getByText('Explain the first idea.').waitFor({ timeout: 5000 });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an address with the name of the course opens the activity', async () => {
    const { context, page, errors } = await openScenario({ course: 'first-course' });
    try {
        await page.getByText('Explain the first idea.').waitFor({ timeout: 5000 });
        assert.deepEqual(await page.evaluate(() => window.reads.courses), ['first-course']);
        assert.deepEqual(
            await page.evaluate(() => [...new Set(window.reads.workOf)]),
            [1],
            'the course work is asked for by the number of the course',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an address with a number does not ask for the course first', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        assert.equal(await page.evaluate(() => window.reads.courses), undefined);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an attempt that fails to load says so and can be tried again', async () => {
    const { context, page, errors } = await openWithReadFailures({ workFails: 0, attemptFails: 1 });
    try {
        await page.getByText('The attempt could not be loaded.').waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('Opening your saved work…').count(), 0);
        await page.getByRole('button', { name: 'Try again' }).click();
        await page.getByText('Explain the first idea.').waitFor({ timeout: 5000 });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a file can be added from a button the keyboard reaches', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        // The system's file dialog is the browser's own; what the page does is press its file field.
        await page.locator('input[type=file]').evaluate((field) => {
            field.addEventListener('click', (event) => {
                event.preventDefault();
                window.askedForFile = true;
            });
        });
        const button = page.getByRole('button', { name: 'Add file' });
        await button.focus();
        assert.equal(await button.evaluate((node) => node === document.activeElement), true);
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => window.askedForFile === true, undefined, {
            timeout: 20000,
        });
        await attachNotes(page);
        await page.getByText('notes.pdf', { exact: true }).waitFor({ timeout: 10000 });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('instructions and question text are block boxes, so a border is drawn once', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(async () => {
            window.attemptBase.assessment.instructions = 'Read the chapter first.';
            await window.client.invalidateQueries({ queryKey: ['lms-assessment-attempt'] });
        });
        const instructions = page.getByText('Read the chapter first.', { exact: true });
        await instructions.waitFor({ timeout: 5000 });
        const display = (locator) =>
            locator.evaluate((element) => getComputedStyle(element).display);
        assert.equal(await display(instructions), 'block');
        assert.equal(
            await display(page.getByText('Explain the first idea.', { exact: true })),
            'block',
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the activity type is shown as a translated label, not as the stored value', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.getByText(/^Quiz ·/).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText(/^quiz ·/).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a graded attempt says the result is shown and that feedback follows when it is returned', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(async () => {
            window.attemptBase.status = 'graded';
            window.attemptBase.feedback_pending = true;
            await window.client.invalidateQueries({ queryKey: ['lms-assessment-attempt'] });
        });
        await page
            .getByText('Written feedback follows when the work is returned.', { exact: false })
            .waitFor({ timeout: 5000 });
        assert.equal(
            await page
                .getByText('The course team has not released the result and feedback yet.')
                .count(),
            0,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a graded attempt promises no written feedback where the activity never releases any', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(async () => {
            window.attemptBase.status = 'graded';
            window.attemptBase.feedback_pending = false;
            await window.client.invalidateQueries({ queryKey: ['lms-assessment-attempt'] });
        });
        await page
            .getByText('Your work has been reviewed.', { exact: true })
            .waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('feedback follows', { exact: false }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the options of a question are one group named by its question, and arrow keys move between them', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(async () => {
            window.attemptBase.assessment.items.push({
                item_uuid: 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
                item_type: 'single_choice',
                prompt: 'Pick the best answer.',
                points: 1,
                guidance: '',
                settings: {},
                placement_id: 7,
                options: [
                    { option_uuid: 'o1', option_text: 'Yes', is_correct: true },
                    { option_uuid: 'o2', option_text: 'No', is_correct: false },
                ],
            });
            await window.client.invalidateQueries({ queryKey: ['lms-assessment-attempt'] });
        });
        const group = page.getByRole('group', { name: 'Pick the best answer.' });
        await group.waitFor({ timeout: 5000 });
        const yes = group.getByRole('radio', { name: 'Yes' });
        await yes.focus();
        await page.keyboard.press('ArrowDown');
        assert.equal(await group.getByRole('radio', { name: 'No' }).isChecked(), true);
        assert.equal(
            await page.getByRole('textbox', { name: 'Explain the first idea.' }).count(),
            1,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the attempt bar stays under the site header while the page scrolls', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(() => {
            const masthead = document.createElement('div');
            masthead.id = 'masthead';
            masthead.setAttribute(
                'style',
                'position:fixed;top:0;left:0;right:0;height:150px;background:#fff;z-index:100',
            );
            document.body.prepend(masthead);
            const spacer = document.createElement('div');
            spacer.setAttribute('style', 'height:3000px');
            document.querySelector('main').append(spacer);
            window.scrollTo(0, 800);
        });
        await page.waitForFunction(
            () => Math.round(document.querySelector('header').getBoundingClientRect().top) === 150,
            undefined,
            { timeout: 3000 },
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('Submit does not go ahead while an answer cannot be sent, and says why', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Kept words');
        await page.evaluate(() => {
            window.fixture.failSaves = 100;
        });
        await leaveAnswer(page);
        await page.getByText('Save failed', { exact: true }).waitFor({ timeout: 5000 });
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        await page.getByText('was not submitted', { exact: false }).waitFor({ timeout: 5000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('Submit sends an answer the server does not hold before it submits', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Kept words');
        await page.evaluate(() => {
            window.fixture.failSaves = 2;
        });
        await leaveAnswer(page);
        await page.getByText('Save failed', { exact: true }).waitFor({ timeout: 5000 });
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Submit attempt' }).click();
        await page.waitForFunction(() => window.fixture.submittedWith !== null, undefined, {
            timeout: 3000,
        });
        assert.equal(await page.evaluate(() => window.fixture.submittedWith.a.text), 'Kept words');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an answer sent by Submit after a failed save no longer counts as unsaved', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Kept words');
        await page.evaluate(() => {
            window.fixture.failSaves = 2;
        });
        await leaveAnswer(page);
        await page.getByText('Save failed', { exact: true }).waitFor({ timeout: 5000 });
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
        assert.equal(await serverAnswer(page, 'a'), 'Kept words');
        await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
        const asked = [];
        page.on('dialog', (dialog) => {
            asked.push(dialog.type());
            void dialog.accept();
        });
        await page.goto(`${origin}/elsewhere`);
        assert.deepEqual(asked, [], 'the browser does not warn about work the server holds');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('Submit asks once, says that answers are final and how many questions are empty', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        const dialog = page.getByRole('dialog');
        await dialog
            .getByText('Your answers cannot be changed after you submit.')
            .waitFor({ timeout: 5000 });
        await dialog.getByText('3 questions are empty.').waitFor({ timeout: 5000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 0);
        await dialog.getByRole('button', { name: 'Submit attempt' }).click();
        await page.waitForFunction(() => window.fixture.submits > 0, undefined, { timeout: 3000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('Cancel in the submit question leaves the attempt open and sends nothing', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await dialog.waitFor({ state: 'detached', timeout: 5000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the link to the first empty question closes the question and leaves the reader in that answer', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('link', { name: 'Go to the first one' }).click();
        await dialog.waitFor({ state: 'detached', timeout: 5000 });
        assert.equal(
            await page.evaluate(() => document.activeElement?.getAttribute('aria-labelledby')),
            'question-a',
        );
        assert.equal(await page.evaluate(() => window.fixture.submits), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('typed words are saved a few seconds after typing stops, without leaving the answer', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Pausing words');
        await page.waitForFunction(
            () => window.fixture.responses.a?.text === 'Pausing words',
            undefined,
            { timeout: 4000 },
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('typed words are sent when the page is hidden, without waiting for the pause', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await firstAnswer(page).fill('Hidden words');
        await page.evaluate(() => window.dispatchEvent(new Event('pagehide')));
        await page.waitForFunction(
            () => window.fixture.responses.a?.text === 'Hidden words',
            undefined,
            { timeout: 1000 },
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('text the server does not hold is kept on this device and restored after a reload', async () => {
    const { context, page, errors } = await openAttempt();
    try {
        await page.evaluate(() => {
            window.fixture.failSaves = 100;
        });
        await firstAnswer(page).fill('Kept on device');
        await page.waitForFunction(() =>
            Object.keys(window.localStorage).some((key) => key.startsWith('iarf-draft:')),
        );
        // Leaving the page with unsent words asks the browser, and the reload is allowed to go ahead.
        page.on('dialog', (dialog) => void dialog.accept());
        await page.reload();
        await page.getByText('Kept on this device', { exact: false }).waitFor({ timeout: 5000 });
        assert.equal(await firstAnswer(page).inputValue(), 'Kept on device');
        await page.waitForFunction(
            () => window.fixture.responses.a?.text === 'Kept on device',
            undefined,
            { timeout: 5000 },
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const [name, minutes, shown, held] of [
    [
        'an answer saved later on another device is not replaced by older words kept here',
        10,
        'Server',
        'Server words',
    ],
    [
        'words typed while an earlier save was on its way win over that save',
        1,
        'Device',
        'Server words',
    ],
    [
        'words kept here return after a reopening, though closing the attempt recorded an empty answer later',
        10,
        'Device',
        '',
    ],
])
    test(name, async () => {
        const { context, page, errors } = await openAttempt();
        try {
            await page.evaluate(() => {
                window.fixture.failSaves = 100;
            });
            await firstAnswer(page).fill('Device words');
            await page.waitForFunction(() =>
                Object.keys(window.localStorage).some((key) => key.startsWith('iarf-draft:')),
            );
            await page.addInitScript(
                ([savedAt, text]) => {
                    window.scenario = {
                        responses: { a: { text } },
                        saved_at: savedAt,
                    };
                },
                [new Date(Date.now() + minutes * 60_000).toISOString(), held],
            );
            page.on('dialog', (dialog) => void dialog.accept());
            await page.reload();
            await firstAnswer(page).waitFor({ timeout: 5000 });
            await page.waitForTimeout(3000);
            assert.equal(await firstAnswer(page).inputValue(), `${shown} words`);
            assert.equal(await serverAnswer(page, 'a'), `${shown} words`);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test('leaving the page while typed text is not saved asks the browser first', async () => {
    const { context, page } = await openAttempt();
    try {
        await page.evaluate(() => {
            window.fixture.failSaves = 100;
        });
        await firstAnswer(page).fill('Unsaved words');
        const asked = [];
        page.on('dialog', (dialog) => {
            asked.push(dialog.type());
            void dialog.accept();
        });
        await page.goto(`${origin}/elsewhere`);
        assert.deepEqual(asked, ['beforeunload']);
    } finally {
        await context.close();
    }
});

test('the start card says how long the activity takes, how many attempts there are, and when it is due', async () => {
    const due = new Date(Date.now() + 3 * 86_400_000).toISOString();
    const { context, page, errors } = await openScenario({
        work: {
            attempt: null,
            state: 'available',
            time_limit_minutes: 30,
            max_attempts: 2,
            attempts_used: 1,
            result_kind: 'pass_fail',
            due_at: due,
        },
    });
    try {
        await page.getByText('Time limit', { exact: true }).waitFor({ timeout: 5000 });
        assert.ok(await page.getByText('30 minutes', { exact: true }).isVisible());
        assert.ok(await page.getByText('1 of 2 used', { exact: true }).isVisible());
        assert.ok(await page.getByText('Pass/fail', { exact: true }).isVisible());
        assert.ok(await page.getByText('Due', { exact: true }).isVisible());
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a timed activity asks before it starts, and cancelling starts nothing', async () => {
    const { context, page, errors } = await openScenario({
        work: {
            attempt: null,
            state: 'available',
            time_limit_minutes: 30,
            max_attempts: 1,
            attempts_used: 0,
            result_kind: 'points',
            due_at: null,
        },
    });
    try {
        await page.getByRole('button', { name: 'Begin activity' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByText('Start the timed activity?').waitFor({ timeout: 5000 });
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await dialog.waitFor({ state: 'detached', timeout: 5000 });
        assert.equal(await page.evaluate(() => window.fixture.starts), 0);
        await page.getByRole('button', { name: 'Begin activity' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Begin activity' }).click();
        await page.waitForFunction(() => window.fixture.starts === 1, undefined, { timeout: 5000 });
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a locked activity says why it cannot be begun, and offers no start button', async () => {
    const opens = new Date(Date.now() + 2 * 86_400_000).toISOString();
    for (const [lock, sentence] of [
        [{ reason: 'date', opens_at: opens }, /This lesson opens on /],
        [
            { reason: 'order', after_unit_id: 3 },
            /This lesson opens when you finish the lessons before it\./,
        ],
    ]) {
        const { context, page, errors } = await openScenario({
            work: { attempt: null, state: 'available', lock },
        });
        try {
            await page.getByText(sentence).waitFor({ timeout: 5000 });
            assert.equal(await page.getByRole('button', { name: 'Begin activity' }).count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});

test('an activity that is closed says when it closed, and an activity not yet open says when it opens', async () => {
    const day = 86_400_000;
    for (const [work, sentence] of [
        [
            { state: 'closed', due_at: new Date(Date.now() - day).toISOString() },
            /This activity closed on /,
        ],
        [
            { state: 'upcoming', available_at: new Date(Date.now() + day).toISOString() },
            /This activity opens on /,
        ],
    ]) {
        const { context, page, errors } = await openScenario({ work: { attempt: null, ...work } });
        try {
            await page.getByText(sentence).waitFor({ timeout: 5000 });
            assert.equal(await page.getByRole('button', { name: 'Begin activity' }).count(), 0);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    }
});

test('another attempt is offered after teacher grading, by the number the activity allows now', async () => {
    const open = await openScenario({
        status: 'graded',
        max_attempts: 1,
        work: { state: 'completed', max_attempts: 3, attempts_used: 1 },
    });
    try {
        await open.page
            .getByRole('button', { name: 'Try another attempt' })
            .waitFor({ timeout: 5000 });
        assert.deepEqual(open.errors, []);
    } finally {
        await open.context.close();
    }
    const used = await openScenario({
        status: 'graded',
        max_attempts: 3,
        work: { state: 'completed', max_attempts: 1, attempts_used: 1 },
    });
    try {
        await used.page.getByRole('heading', { name: 'Attempt status' }).waitFor({ timeout: 5000 });
        assert.equal(
            await used.page.getByRole('button', { name: 'Try another attempt' }).count(),
            0,
        );
    } finally {
        await used.context.close();
    }
});

test('a locked activity offers no try-another-attempt button either', async () => {
    const opens = new Date(Date.now() + 2 * 86_400_000).toISOString();
    const base = { status: 'auto_graded', max_attempts: 2 };
    const open = await openScenario({ ...base, work: { state: 'available' } });
    try {
        await open.page
            .getByRole('button', { name: 'Try another attempt' })
            .waitFor({ timeout: 5000 });
    } finally {
        await open.context.close();
    }
    const locked = await openScenario({
        ...base,
        work: { state: 'available', lock: { reason: 'date', opens_at: opens } },
    });
    try {
        await locked.page
            .getByRole('heading', { name: 'Attempt status' })
            .waitFor({ timeout: 5000 });
        assert.equal(
            await locked.page.getByRole('button', { name: 'Try another attempt' }).count(),
            0,
        );
        assert.deepEqual(locked.errors, []);
    } finally {
        await locked.context.close();
    }
});

test('the note of a returned or reopened attempt stands above the answers, as plain text', async () => {
    const note = 'Please expand the second answer. Use <b>these</b> words.';
    const { context, page, errors } = await openScenario({ learner_note: note });
    try {
        await page
            .getByText('Note from the course team', { exact: true })
            .waitFor({ timeout: 5000 });
        const noteBox = await page.getByText(note, { exact: true }).boundingBox();
        const questionBox = await page.getByText('Explain the first idea.').boundingBox();
        assert.ok(noteBox && questionBox, 'the note and the first question are shown');
        assert.ok(noteBox.y < questionBox.y, 'the note is above the first question');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the time left is announced at five minutes and at one minute, and words typed before the minute are sent', async () => {
    const { context, page, errors, stopBefore } = await openTimed({}, 120_000);
    try {
        await page.getByText('Five minutes left.', { exact: true }).waitFor({ timeout: 5000 });
        await stopBefore(61_500);
        await page.clock.resume();
        const typing = firstAnswer(page)
            .pressSequentially('Minute words', { delay: 250 })
            .catch(() => undefined);
        await page.getByText('One minute left.', { exact: true }).waitFor({ timeout: 5000 });
        await page.waitForFunction(
            () => (window.fixture.responses.a?.text || '').length > 0,
            undefined,
            { timeout: 3000 },
        );
        const held = await serverAnswer(page, 'a');
        assert.ok(
            held && 'Minute words'.startsWith(held),
            `the server holds the words typed by the minute, got ${JSON.stringify(held)}`,
        );
        await typing;
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('when the time ends the fields lock, the saved answers are submitted, and the page says so', async () => {
    const { context, page, errors, stopBefore } = await openTimed({
        submitSucceeds: true,
    });
    try {
        await page.getByText('One minute left.', { exact: true }).waitFor({ timeout: 5000 });
        await stopBefore(700);
        await firstAnswer(page).fill('Last words');
        await page.clock.resume();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await firstAnswer(page).isDisabled(), true);
        assert.equal(
            await page.getByText('Some of the words you typed did not reach the server.').count(),
            0,
        );
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.equal(await page.evaluate(() => window.fixture.submittedWith.a?.text), 'Last words');
        assert.equal(
            await page.evaluate(
                () => window.fixture.puts.filter((put) => put.itemUuid === 'a').length,
            ),
            1,
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a save refused after the time has ended leaves the attempt as the server closed it, with no error and no submission', async () => {
    const { context, page, errors, stopBefore } = await openTimed({
        refuseAfterDeadline: true,
    });
    try {
        await page.getByText('One minute left.', { exact: true }).waitFor({ timeout: 5000 });
        await stopBefore(700);
        await firstAnswer(page).fill('Too late');
        await page.clock.resume();
        await page
            .getByText('Your submission is safely recorded and is waiting for a course grader.')
            .waitFor({ timeout: 10000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 0);
        assert.equal(await serverAnswer(page, 'a'), null);
        assert.equal(await firstAnswer(page).inputValue(), 'Too late');
        assert.equal(await page.getByRole('alert').count(), 0);
        assert.equal(await page.getByText('Save failed', { exact: true }).count(), 0);
        assert.ok(
            await page
                .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
                .isVisible(),
        );
        assert.ok(
            await page
                .getByText('Some of the words you typed did not reach the server.', { exact: true })
                .isVisible(),
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an attempt opened after its time has ended is submitted with the answers it holds', async () => {
    const { context, page, errors } = await openScenario({
        deadline_at: new Date(Date.now() - 2_000).toISOString(),
        submitSucceeds: true,
    });
    try {
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('after a timed attempt is submitted, another attempt opens with editable fields and its own time limit is acted on', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        max_attempts: 2,
        submitSucceeds: true,
        submitStatus: 'auto_graded',
        nextDeadlineSeconds: 50,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        await page.getByRole('button', { name: 'Try another attempt' }).click();
        await page.waitForFunction(
            () => {
                const field = document.querySelector('textarea');
                return Boolean(field) && !field.disabled;
            },
            undefined,
            { timeout: 5000 },
        );
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        await passTheEnd();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await firstAnswer(page).isDisabled(), true);
        assert.equal(await page.evaluate(() => window.fixture.submits), 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('words left unsent when the time ran out do not reach the next attempt', async () => {
    const { context, page, errors, stopBefore, passTheEnd } = await openTimed({
        max_attempts: 2,
        refuseAfterDeadline: true,
        closedStatus: 'auto_graded',
        submitSucceeds: true,
        nextDeadlineSeconds: 50,
    });
    try {
        await page.getByText('One minute left.', { exact: true }).waitFor({ timeout: 5000 });
        await stopBefore(700);
        await firstAnswer(page).fill('Lost words');
        await page.clock.resume();
        await page.getByRole('button', { name: 'Try another attempt' }).click({ timeout: 10000 });
        await page.waitForFunction(
            () => {
                const field = document.querySelector('textarea');
                return Boolean(field) && !field.disabled && field.value === '';
            },
            undefined,
            { timeout: 5000 },
        );
        await passTheEnd();
        await page.waitForFunction(() => window.fixture.submits === 1, undefined, {
            timeout: 10000,
        });
        const carried = await page.evaluate(
            () =>
                window.fixture.puts.filter(
                    (put) => put.attemptId === 78 && put.value?.text === 'Lost words',
                ).length,
        );
        assert.equal(carried, 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

for (const [name, moved] of [
    ['moved to a later time', () => new Date(Date.now() + 60_000 * 90).toISOString()],
    ['taken away', () => null],
])
    test(`a deadline ${name} while the page is open lets the learner go on, and hands nothing in`, async () => {
        const { context, page, errors, passTheEnd } = await openTimed({
            submitSucceeds: true,
        });
        try {
            // Saved before the date moves, so nothing but the end of the time can bring the new date.
            await firstAnswer(page).fill('Still writing');
            await leaveAnswer(page);
            await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 4000 });
            const next = moved();
            await page.evaluate((value) => {
                window.attemptBase.server_deadline_at = value;
                window.attemptBase.deadline_at = value;
            }, next);
            await passTheEnd();
            await page
                .getByText('The deadline has been moved. You can go on.')
                .first()
                .waitFor({ timeout: 8000 });
            assert.equal(await firstAnswer(page).isDisabled(), false);
            assert.equal(await firstAnswer(page).inputValue(), 'Still writing');
            assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
            assert.equal(await page.evaluate(() => window.fixture.submits), 0);
            await firstAnswer(page).fill('Still writing, and more');
            await leaveAnswer(page);
            await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
            assert.equal(await serverAnswer(page, 'a'), 'Still writing, and more');
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });

test('a deadline that moved is found by the server when the page could not ask, and nothing is handed in', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
    });
    try {
        await firstAnswer(page).fill('Still writing');
        await leaveAnswer(page);
        await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 4000 });
        await page.evaluate(
            (value) => {
                window.attemptBase.server_deadline_at = value;
                window.attemptBase.deadline_at = value;
                window.reads.attemptFails = 1;
            },
            new Date(Date.now() + 60_000 * 90).toISOString(),
        );
        await passTheEnd();
        await page
            .getByText('The deadline has been moved. You can go on.')
            .first()
            .waitFor({ timeout: 9000 });
        assert.deepEqual(
            await page.evaluate(() => [window.fixture.refusedAsMoved, window.fixture.submits]),
            [1, 0],
        );
        assert.equal(await firstAnswer(page).isDisabled(), false);
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        await firstAnswer(page).fill('Still writing, and more');
        await leaveAnswer(page);
        await page.getByText('All changes saved', { exact: true }).waitFor({ timeout: 5000 });
        assert.equal(await serverAnswer(page, 'a'), 'Still writing, and more');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an ending that could not be sent does not hand in later, when the deadline has moved by then', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
        failSubmits: 1,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your answers could not be sent yet.', { exact: true })
            .waitFor({ timeout: 8000 });
        await page.evaluate(
            (value) => {
                window.attemptBase.server_deadline_at = value;
                window.attemptBase.deadline_at = value;
            },
            new Date(Date.now() + 60_000 * 90).toISOString(),
        );
        await page.getByRole('button', { name: 'Try again' }).click();
        await page
            .getByText('The deadline has been moved. You can go on.')
            .first()
            .waitFor({ timeout: 8000 });
        assert.equal(await firstAnswer(page).isDisabled(), false);
        assert.deepEqual(
            await page.evaluate(() => [window.fixture.refusedAsMoved, window.fixture.submits]),
            [1, 1],
        );
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a reopened attempt with a new deadline is editable again, and its own end is acted on', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        await page.evaluate(async () => {
            const reopened = new Date(Date.now() + 50_000).toISOString();
            window.fixture.statusOverride = null;
            window.attemptBase.status = 'reopened';
            window.attemptBase.server_deadline_at = reopened;
            window.attemptBase.deadline_at = reopened;
            await window.client.invalidateQueries({ queryKey: ['lms-assessment-attempt'] });
        });
        await page.waitForFunction(
            () => {
                const field = document.querySelector('textarea');
                return Boolean(field) && !field.disabled;
            },
            undefined,
            { timeout: 5000 },
        );
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        await passTheEnd();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await firstAnswer(page).isDisabled(), true);
        assert.equal(await page.evaluate(() => window.fixture.submits), 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a submission that cannot be sent when the time runs out says so, and can be tried again', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
        failSubmits: 1,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your answers could not be sent yet.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await page.getByText('Saving your answers', { exact: false }).count(), 0);
        assert.equal(await firstAnswer(page).isDisabled(), true);
        assert.ok(
            await page
                .getByText('The words you typed stay on this device until they reach the server.', {
                    exact: true,
                })
                .isVisible(),
        );
        await page.getByRole('button', { name: 'Try again' }).click();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a submission that failed at the time limit is tried once more when the browser comes back online', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
        failSubmits: 1,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your answers could not be sent yet.', { exact: true })
            .waitFor({ timeout: 8000 });
        await page.evaluate(() => {
            window.fixture.failSubmits = 0;
            window.dispatchEvent(new Event('online'));
        });
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        await page.waitForTimeout(1500);
        assert.equal(await page.evaluate(() => window.fixture.submits), 2);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('without a connection the end of the time says that the words are kept, and they go out by themselves', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
    });
    try {
        await context.setOffline(true);
        await passTheEnd();
        await page
            .getByText('Time is up. Your answers could not be sent yet.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.ok(await page.getByText('stay on this device', { exact: false }).isVisible());
        assert.equal(await page.getByRole('button', { name: 'Try again' }).count(), 0);
        await context.setOffline(false);
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a submission that fails at the time limit shows the attempt as closed when the server closed it meanwhile', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
        failSubmits: 1,
        closeWhileOffline: true,
    });
    try {
        await passTheEnd();
        await page
            .getByText('Time is up. Your saved answers have been submitted.', { exact: true })
            .waitFor({ timeout: 8000 });
        assert.equal(await page.getByText('could not be sent yet', { exact: false }).count(), 0);
        assert.equal(await page.getByRole('button', { name: 'Try again' }).count(), 0);
        assert.equal(await page.getByRole('alert').count(), 0);
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an attempt the learner submits before its time ends shows no time notice when that time passes', async () => {
    const { context, page, errors, passTheEnd } = await openTimed({
        submitSucceeds: true,
    });
    try {
        await page.getByText('One minute left.', { exact: true }).waitFor({ timeout: 5000 });
        await page.getByRole('button', { name: 'Submit attempt' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Submit attempt' }).click();
        await page
            .getByText('Your submission is safely recorded and is waiting for a course grader.')
            .waitFor({ timeout: 5000 });
        await passTheEnd();
        await page.waitForTimeout(500);
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        assert.equal(await page.evaluate(() => window.fixture.submits), 1);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an attempt handed in before its time ended shows no time notice, now or after a reload', async () => {
    const handedIn = 'Your submission is safely recorded and is waiting for a course grader.';
    const { context, page, errors } = await openScenario({
        status: 'needs_grading',
        deadline_at: new Date(Date.now() + 120_000).toISOString(),
    });
    try {
        await page.getByText(handedIn).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        assert.equal(await page.getByText(/minutes? left\./).count(), 0);
        await page.reload();
        await page.getByText(handedIn).waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('an attempt that ended long ago shows no time notice when it is opened again', async () => {
    const { context, page, errors } = await openScenario({
        status: 'graded',
        deadline_at: new Date(Date.now() - 3_600_000).toISOString(),
    });
    try {
        await page
            .getByText('Your work has been reviewed', { exact: false })
            .waitFor({ timeout: 5000 });
        assert.equal(await page.getByText('Time is up', { exact: false }).count(), 0);
        assert.equal(await page.getByText(/minutes? left\./).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
