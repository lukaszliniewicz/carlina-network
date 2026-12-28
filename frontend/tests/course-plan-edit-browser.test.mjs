import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The course plan of the wizard, from source, with its LMS API answered by Playwright. Edits
// to a unit's dates, Zoom link and materials must mark the plan unsaved, and text typed while
// a plan save is being answered must stay in the form.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

const zeroSummary = { create: 0, update: 0, delete: 0, unchanged: 0 };

const unitFixture = (id, title, extra = {}) => ({
    id,
    title,
    description: '',
    start_time: '2027-01-10T10:00:00Z',
    start_date: '2027-01-10T10:00:00Z',
    duration_minutes: 60,
    recording_plan: 'inherit',
    library_sync_mode: 'owned',
    zoom_meeting_id: '',
    zoom_join_url: '',
    zoom_passcode: '',
    publish_to_calendar: false,
    notify_changes: false,
    contributors: [],
    attachments: [],
    occurrences: [],
    ...extra,
});

const initialState = (items, sections = []) => ({
    contentRevision: 91,
    syllabusRevision: 's1',
    revision: 1,
    nextId: 12,
    structureRevision: '',
    structure: sections
        ? { pages: [], sections, no_meeting: [], empty_sections: [] }
        : { pages: [] },
    items,
    saves: [],
});

const courseOf = (state) => ({
    id: 101,
    slug: '101',
    title: 'First course',
    type: 'course',
    status: 'draft',
    timezone: state.timezone || 'UTC',
    source_language: 'en',
    content_revision: state.contentRevision,
    syllabus_revision: state.syllabusRevision,
    structure_revision: state.structureRevision,
    structure: state.structure,
    recording_plan: 'inherit',
    access_mode: 'members',
    units_open: 'all',
    capabilities: { can_manage_course: true, can_manage_completion_rules: true },
    feature_flags: {},
    contributors: [],
    organisers: [],
    syllabus: state.items,
});

// The server's replacement of the plan: new units get ids, the revision moves on.
function applySave(state, body) {
    state.saves.push(body);
    state.items = body.items.map((item) => {
        const id = Number(item.id) || state.nextId++;
        const kept = state.items.find((existing) => Number(existing.id) === id);
        return {
            ...(kept || unitFixture(id, '')),
            id,
            title: item.title,
            description: item.description,
            start_time: item.start_time,
            start_date: item.start_time,
            duration_minutes: item.duration,
            generate_zoom: item.generate_zoom,
            zoom_meeting_id: item.zoom_meeting_id,
            zoom_join_url: item.manual_zoom_url,
            recording_plan: item.recording_plan,
            attachments: item.attachments ?? kept?.attachments ?? [],
        };
    });
    state.revision += 1;
    state.syllabusRevision = `s${state.revision}`;
    state.contentRevision += 1;
    return {
        success: true,
        mode: 'replace',
        applied_revision: state.syllabusRevision,
        summary: zeroSummary,
        content_revision: state.contentRevision,
        save_state: 'saved',
        queued_work: [],
    };
}

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-plan-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import CourseWizard from './src/features/lms/pages/CourseWizard/index.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                installUnsavedWorkGuard();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                window.dirtyReports = [];
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <BrowserRouter>
                            <Routes>
                                <Route
                                    path="/network/courses/:id/edit"
                                    element={
                                        <CourseWizard
                                            initialStep={2}
                                            onDirtyChange={(dirty) => window.dirtyReports.push(dirty)}
                                        />
                                    }
                                />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'course-plan-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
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
            `<!doctype html><div id="root"></div><script>${wpI18nStubScript}</script><script>window.IARF_Settings = { root: location.origin + '/wp-json/', nonce: '' };</script><script type="module" src="/main.js"></script>`,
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

async function open(state, device = {}) {
    const page = await browser.newPage(device);
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const dialogs = [];
    page.on('dialog', (dialog) => {
        dialogs.push(dialog.type());
        dialog.dismiss().catch(() => undefined);
    });
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        if (request.headers()['content-type']?.startsWith('multipart/form-data')) {
            state.heldUpload = route;
            return undefined;
        }
        const pathname = new URL(request.url()).pathname.replace(/^.*\/wp-json\//, '');
        const reply = (body) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(body),
            });
        if (request.method() === 'GET' && pathname === 'iarf-lms/v1/courses/101') {
            if (state.holdCourseReads) {
                state.heldCourseRead = route;
                return undefined;
            }
            return reply(courseOf(state));
        }
        if (request.method() === 'GET' && pathname === 'iarf-lms/v1/settings')
            return reply({ user_id: 1, timezone: 'UTC', feature_flags: {}, lms_features: {} });
        if (request.method() === 'PUT' && pathname === 'iarf-lms/v1/courses/101/structure') {
            const body = request.postDataJSON();
            state.revision += 1;
            state.contentRevision += 1;
            state.structureRevision = `r${state.revision}`;
            state.structure = {
                pages: [],
                sections: body.sections.map((section, index) => ({
                    id: section.id || 100 + index,
                    title: section.title,
                    description: section.description || '',
                    unit_ids: section.unit_ids,
                    split: false,
                })),
                no_meeting: [],
                empty_sections: [],
            };
            return reply({
                structure: state.structure,
                content_revision: state.contentRevision,
                checks: [],
                dry_run: false,
                structure_revision: state.structureRevision,
            });
        }
        if (
            request.method() === 'POST' &&
            pathname === 'iarf-lms/v1/courses/101/delivery/preflight'
        )
            return reply({ ready_to_upload: true, blockers: [] });
        if (request.method() === 'POST' && pathname === 'iarf-lms/v1/courses/101/syllabus/preview')
            return reply({
                summary: zeroSummary,
                content_revision: state.contentRevision,
                current_revision: state.syllabusRevision,
            });
        if (request.method() === 'POST' && pathname === 'iarf-lms/v1/courses/101/syllabus') {
            if (state.holdSaves) {
                state.heldSave = { route, body: request.postDataJSON() };
                return undefined;
            }
            return reply(applySave(state, request.postDataJSON()));
        }
        return reply([]);
    });
    await page.goto(`${origin}/network/courses/101/edit?open=11`);
    await page.waitForFunction(() =>
        [...document.querySelectorAll('input')].some((node) => node.value === 'Unit one'),
    );
    const dirty = () => page.evaluate(() => window.dirtyReports.at(-1));
    const titles = page.getByPlaceholder('Session Title');
    const savePlan = () => page.getByRole('button', { name: 'Save plan', exact: true }).click();
    return { page, errors, dialogs, dirty, titles, savePlan };
}

async function waitUntil(predicate) {
    for (let attempt = 0; attempt < 200; attempt += 1) {
        if (predicate()) return;
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    assert.fail('the condition was not reached in time');
}

// Typed by the keyboard, as a member types, after the cursor goes to the end of the field.
async function typeAtEnd(page, locator, text) {
    await locator.click();
    await page.keyboard.press('End');
    await page.keyboard.type(text);
}

test('clearing a unit date marks the plan unsaved', async () => {
    const state = initialState([unitFixture(11, 'Unit one')]);
    const { page, errors, dirty } = await open(state);
    try {
        await page.getByRole('button', { name: 'Clear the date' }).click();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
        assert.equal(await dirty(), true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a start time names the course zone and shows the teacher their own time', async () => {
    const state = initialState([
        unitFixture(11, 'Unit one', {
            start_time: '2027-01-12T17:00:00Z',
            start_date: '2027-01-12T17:00:00Z',
        }),
    ]);
    state.timezone = 'Europe/Berlin';
    const away = await open(state, { timezoneId: 'America/New_York', locale: 'en-GB' });
    try {
        const field = away.page.getByLabel('Start time (Europe/Berlin)');
        assert.equal(await field.inputValue(), '2027-01-12T18:00');
        await away.page.getByText(/^Your time: .*12 January 2027.*12:00/).waitFor();
        await away.page.getByRole('button', { name: 'Change the time zone' }).click();
        await away.page.getByLabel('Course Timezone').waitFor();
        assert.deepEqual(away.errors, []);
    } finally {
        await away.page.close();
    }
    const near = await open(state, { timezoneId: 'Europe/Paris' });
    try {
        await near.page.getByLabel('Start time (Europe/Berlin)').waitFor();
        assert.equal(await near.page.getByText(/^Your time:/).count(), 0);
    } finally {
        await near.page.close();
    }
});

test('disconnecting a unit Zoom meeting marks the plan unsaved', async () => {
    const state = initialState([
        unitFixture(11, 'Unit one', { zoom_meeting_id: '5551234', generate_zoom: true }),
    ]);
    const { page, errors, dirty } = await open(state);
    try {
        await page.getByRole('button', { name: /Disconnect/ }).click();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
        assert.equal(await dirty(), true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('editing a unit material title marks the plan unsaved', async () => {
    const state = initialState([
        unitFixture(11, 'Unit one', {
            attachments: [
                {
                    id: 21,
                    library_item_id: 0,
                    context: 'resource',
                    title: 'Reading',
                    url: 'https://example.org/reading',
                    description: '',
                    library_sync_mode: 'owned',
                    document_options: {},
                    reading_starts: [],
                },
            ],
        }),
    ]);
    const { page, errors, dirty } = await open(state);
    try {
        await page
            .getByRole('button', { name: /Materials/ })
            .first()
            .click();
        const materialTitle = page.getByPlaceholder('Title', { exact: true }).first();
        await typeAtEnd(page, materialTitle, ' (2027)');
        await page.waitForFunction(() => window.dirtyReports.at(-1) === true);
        assert.equal(await dirty(), true);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('text typed while the saved plan is read stays, and a new unit gets its id', async () => {
    const state = initialState([unitFixture(11, 'Unit one')], []);
    const { page, errors, dirty, titles, savePlan } = await open(state);
    try {
        await page.getByRole('button', { name: '+ Add session', exact: true }).click();
        await titles.nth(1).click();
        await page.keyboard.type('Unit two');

        state.holdCourseReads = true;
        await savePlan();
        await waitUntil(() => state.heldCourseRead);

        await typeAtEnd(page, titles.nth(0), ' edited while the plan is read');
        const route = state.heldCourseRead;
        state.heldCourseRead = null;
        state.holdCourseReads = false;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(courseOf(state)),
        });
        await page.getByText('Course plan saved.', { exact: true }).waitFor();
        await page.waitForTimeout(500);

        assert.equal(await titles.nth(0).inputValue(), 'Unit one edited while the plan is read');
        assert.equal(await titles.nth(1).inputValue(), 'Unit two');
        assert.equal(await dirty(), true, 'the typed text is still unsaved');

        await savePlan();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        assert.equal(state.saves.length, 2);
        assert.equal(state.items.length, 2, 'the second save updates the units, not a new copy');
        assert.equal(state.saves[1].items[0].title, 'Unit one edited while the plan is read');
        assert.equal(
            state.saves[1].items[1].id,
            12,
            'the saved unit keeps the id the server gave it',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test("text typed while a section's saved plan is read stays, and a new unit gets its id", async () => {
    const state = initialState(
        [unitFixture(11, 'Unit one')],
        [{ id: 1, title: 'Part one', description: '', unit_ids: [11], split: false }],
    );
    const { page, errors, dirty, titles, savePlan } = await open(state);
    try {
        await page
            .getByRole('button', { name: '+ Add session to this section', exact: true })
            .click();
        await titles.nth(1).click();
        await page.keyboard.type('Unit two');

        state.holdCourseReads = true;
        await savePlan();
        await waitUntil(() => state.heldCourseRead);

        await typeAtEnd(page, titles.nth(0), ' edited while the plan is read');
        const route = state.heldCourseRead;
        state.heldCourseRead = null;
        state.holdCourseReads = false;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(courseOf(state)),
        });
        await page.getByText('Course plan saved.', { exact: true }).waitFor();
        await page.waitForTimeout(500);

        assert.equal(await titles.nth(0).inputValue(), 'Unit one edited while the plan is read');
        assert.equal(await titles.nth(1).inputValue(), 'Unit two');
        assert.equal(await dirty(), true, 'the typed text is still unsaved');

        await savePlan();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        assert.equal(state.saves.length, 2);
        assert.equal(state.items.length, 2, 'the second save updates the units, not a new copy');
        assert.equal(
            state.saves[1].items[1].id,
            12,
            'the saved unit keeps the id the server gave it',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('text typed while the saved plan is read stays on a course without sections', async () => {
    const state = initialState([unitFixture(11, 'Unit one')], null);
    const { page, errors, dirty, titles, savePlan } = await open(state);
    try {
        await page.getByRole('button', { name: '+ Add session', exact: true }).click();
        await titles.nth(1).click();
        await page.keyboard.type('Unit two');

        state.holdCourseReads = true;
        await savePlan();
        await waitUntil(() => state.heldCourseRead);

        await typeAtEnd(page, titles.nth(0), ' edited while the plan is read');
        const route = state.heldCourseRead;
        state.heldCourseRead = null;
        state.holdCourseReads = false;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(courseOf(state)),
        });
        await page.getByText('Course plan saved.', { exact: true }).waitFor();
        await page.waitForTimeout(500);

        assert.equal(await titles.nth(0).inputValue(), 'Unit one edited while the plan is read');
        assert.equal(await dirty(), true, 'the typed text is still unsaved');

        await savePlan();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        assert.equal(state.items.length, 2, 'the second save updates the units, not a new copy');
        assert.equal(
            state.saves[1].items[1].id,
            12,
            'the saved unit keeps the id the server gave it',
        );
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a saved plan listed in another order still gives each unit its own id', async () => {
    const state = initialState([unitFixture(11, 'Unit one')], null);
    const { page, errors, dirty, titles, savePlan } = await open(state);
    try {
        await page.getByRole('button', { name: '+ Add session', exact: true }).click();
        await titles.nth(1).click();
        await page.keyboard.type('Unit two');

        state.holdCourseReads = true;
        await savePlan();
        await waitUntil(() => state.heldCourseRead);
        await typeAtEnd(page, titles.nth(0), ' edited while the plan is read');
        const route = state.heldCourseRead;
        state.heldCourseRead = null;
        state.holdCourseReads = false;
        // The server lists the saved units in the reverse of the order the save sent them.
        const course = courseOf(state);
        course.syllabus = [...course.syllabus].reverse();
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(course),
        });
        await page.getByText('Course plan saved.', { exact: true }).waitFor();
        await page.waitForTimeout(500);
        assert.equal(await dirty(), true, 'the typed text is still unsaved');

        await typeAtEnd(page, titles.nth(1), ' again');
        await savePlan();
        await page.waitForFunction(() => window.dirtyReports.at(-1) === false);
        const unitById = (id) => state.items.find((item) => Number(item.id) === id);
        assert.equal(state.items.length, 2);
        assert.equal(unitById(11).title, 'Unit one edited while the plan is read');
        assert.equal(unitById(12).title, 'Unit two again');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('the plan takes no typing while its save is being answered, and takes it again after', async () => {
    const state = initialState([unitFixture(11, 'Unit one')], null);
    const { page, errors, dirty, titles, savePlan } = await open(state);
    try {
        await typeAtEnd(page, titles.nth(0), ' edited');
        state.holdSaves = true;
        await savePlan();
        await waitUntil(() => state.heldSave);

        // The form is inert while its save is pending, so its field cannot take focus or text.
        const focused = await titles.nth(0).evaluate((node) => {
            node.focus();
            return document.activeElement === node;
        });
        assert.equal(focused, false, 'the field cannot take focus while the save is answered');
        await page.keyboard.type('held');

        const { route, body } = state.heldSave;
        state.heldSave = null;
        state.holdSaves = false;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(applySave(state, body)),
        });
        await page.getByText('Course plan saved.', { exact: true }).waitFor();
        await page.waitForTimeout(500);

        assert.equal(
            await titles.nth(0).inputValue(),
            'Unit one edited',
            'nothing typed during the save landed',
        );
        assert.equal(state.saves[0].items[0].title, 'Unit one edited');
        await typeAtEnd(page, titles.nth(0), ' after the save');
        assert.equal(await titles.nth(0).inputValue(), 'Unit one edited after the save');
        assert.equal(await dirty(), true, 'the text typed after the save is unsaved');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('leaving the plan while a recording is being sent asks first', async () => {
    const state = initialState([unitFixture(11, 'Unit one')], []);
    const { page, errors, dialogs } = await open(state);
    try {
        await page
            .getByRole('button', { name: /^Recording/ })
            .first()
            .click();
        await page
            .locator('input[type=file][accept="video/*"]')
            .first()
            .setInputFiles({
                name: 'session.mp4',
                mimeType: 'video/mp4',
                buffer: Buffer.from('not really a video, but enough to be sent'),
            });
        await waitUntil(() => state.heldUpload);

        await page.reload({ waitUntil: 'commit' }).catch(() => undefined);
        await new Promise((resolve) => setTimeout(resolve, 500));

        assert.deepEqual(
            dialogs,
            ['beforeunload'],
            'the browser asks before the upload is stopped',
        );
        assert.deepEqual(errors, []);
    } finally {
        await state.heldUpload?.abort().catch(() => undefined);
        await page.close();
    }
});
