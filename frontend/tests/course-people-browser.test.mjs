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

// The course students and notification preferences of a course, from source, with their API
// answering two participants and one member's preferences. Each can be made to fail once, so
// the page's own Try again is the only way past the failure.
const root = path.resolve(import.meta.dirname, '..');
let directory,
    server,
    browser,
    origin,
    stylesheet = '';

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-course-students-'));
    const bundle = await build({
        metafile: true,
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { BrowserRouter, Route, Routes } from 'react-router';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import CourseStudents from './src/features/lms/components/CourseStudents.tsx';
                import CourseNotifications from './src/features/lms/components/CourseNotifications.tsx';
                import TeamModule from './src/features/lms/pages/CourseManagementWorkspace/modules/TeamModule.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <BrowserRouter>
                            <Routes>
                                <Route path="/students" element={<CourseStudents courseId={101} isInstructor canAddPeople={!location.search.includes('instructor')} courseType="course" />} />
                                <Route path="/notifications" element={<CourseNotifications courseId={101} />} />
                                <Route path="/team" element={<TeamModule course={{ id: 101, title: 'First course' }} />} />
                            </Routes>
                        </BrowserRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'course-students-entry.tsx',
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
                name: 'students-api',
                setup(b) {
                    b.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'fixture',
                    }));
                    b.onResolve({ filter: /^@\/api\/(directory|groups)$/ }, () => ({
                        path: 'members-api',
                        namespace: 'fixture',
                    }));
                    b.onLoad({ filter: /^members-api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            const people = [21, 22, 23, 24].map((id) => ({ id, name: 'Member ' + id, mention_name: 'member-' + id }));
                            export const getDirectorySchema = async () => ({ schema_version: 1, revision: 'r', details: [], defaults: { sort: 'active', view: 'grid' }, member_types: [], filters: [] });
                            export const getDirectoryMembers = async () => ({ items: people.slice(0, 2), total: 2, page: 1, per_page: 20, total_pages: 1 });
                            export const getGroupsWithReadableMembers = async () => [{ id: 5, name: 'Tree group' }];
                            export const getGroupMembersPage = async (groupId, page) => ({ data: people.slice(page * 2 - 2, page * 2), totalPages: 2 });
                        `,
                        loader: 'js',
                    }));
                    b.onLoad({ filter: /^api$/, namespace: 'fixture' }, () => ({
                        contents: `
                            const enrollments = [
                                { id: 1, user_id: 11, user_name: 'Participant one', user_nicename: 'participant-one', user_email: 'one@example.test', status: 'active', progress_count: 2, date_enrolled: '2026-10-01 10:00:00', avatar_url: '', is_course_instructor: false },
                                { id: 2, user_id: 12, user_name: 'Participant two', user_nicename: 'participant-two', user_email: 'two@example.test', status: 'withdrawn', progress_count: 0, date_enrolled: '2026-10-02 10:00:00', avatar_url: '', is_course_instructor: false },
                            ];
                            window.calls = [];
                            export const getCourseEnrollments = async () => {
                                if (location.search.includes('studentsfail') && !window.studentsFailedOnce) {
                                    window.studentsFailedOnce = true;
                                    throw Error('Students offline');
                                }
                                return structuredClone(enrollments);
                            };
                            const answers = { 21: {}, 22: { code: 'already_enrolled' }, 23: { code: 'left_course' }, 24: { code: 'course_full' } };
                            export const addCourseParticipants = async (courseId, userIds) => {
                                window.calls.push(['add', courseId, userIds]);
                                if (location.search.includes('addfail')) throw Error('Adding offline');
                                const results = userIds.map((id) => ({ user_id: id, name: 'Member ' + id, ok: !answers[id].code, ...answers[id] }));
                                for (const { user_id, name, ok } of results) if (ok) enrollments.unshift({ id: 100 + user_id, user_id, user_name: name, user_nicename: 'member-' + user_id, user_email: '', was_added: true, status: 'active', progress_count: 0, date_enrolled: '2026-12-28 10:00:00', avatar_url: '' });
                                return { results };
                            };
                            export const updateCourseEnrollment = async (courseId, userId, status) => {
                                window.calls.push(['status', userId, status]);
                                enrollments.find((row) => row.user_id === userId).status = status;
                                return {};
                            };
                            export const getNotificationPrefs = async () => {
                                if (location.search.includes('prefsfail') && !window.prefsFailedOnce) {
                                    window.prefsFailedOnce = true;
                                    throw Error('Preferences offline');
                                }
                                return { courses: { 101: 'all_posts' } };
                            };
                            const staffRows = [{ id: 1, user_id: 21, display_name: 'Manager one', slug: 'manager-one', role: 'course_manager', status: 'active', receive_notifications: true, capabilities: {} }];
                            export const getCourseStaff = async () => {
                                if (location.search.includes('stafffail') && !window.staffFailedOnce) {
                                    window.staffFailedOnce = true;
                                    throw Error('Staff offline');
                                }
                                return { staff: structuredClone(staffRows) };
                            };
                            export const searchCourseStaffCandidates = async (courseId, search) => {
                                if (location.search.includes('candidatesfail') && !window.candidatesFailedOnce) {
                                    window.candidatesFailedOnce = true;
                                    throw Error('Search offline');
                                }
                                const term = String(search || '').toLowerCase();
                                return { users: [{ id: 43, display_name: 'Sam Lee', slug: 'sam-lee' }].filter((user) => user.display_name.toLowerCase().includes(term)) };
                            };
                            export const saveCourseStaff = async () => ({});
                            export const deactivateCourseStaff = async () => ({});
                            export const updateNotificationPrefs = async (payload) => {
                                window.calls.push(['prefs', payload]);
                                return {};
                            };
                        `,
                        loader: 'js',
                    }));
                },
            },
        ],
        metafile: true,
    });
    // The layout needs the app's own utilities, so the stylesheet is compiled from the words of the
    // source files in the bundle, as Tailwind scans its sources.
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

async function visit(route) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin + route);
    return { page, errors };
}

test('a participant list that failed says so and offers Try again, never an empty list', async () => {
    const { page, errors } = await visit('/students?studentsfail');
    try {
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(await page.getByRole('combobox').count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByText('Participant one', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('marking a participant as dropped asks first, and cancelling keeps the saved status', async () => {
    const { page, errors } = await visit('/students');
    try {
        const status = page.getByRole('combobox').first();
        await page.getByText('Participant one', { exact: true }).waitFor();
        await status.selectOption('dropped');
        const question = page.getByRole('alertdialog');
        await question.getByText('Mark this participant as dropped?', { exact: true }).waitFor();
        await question.getByRole('button', { name: 'Cancel', exact: true }).click();
        await question.waitFor({ state: 'hidden' });
        assert.equal(await status.inputValue(), 'active');
        assert.deepEqual(await page.evaluate(() => window.calls), []);

        await status.selectOption('dropped');
        await question.getByRole('button', { name: 'Mark as dropped', exact: true }).click();
        await page.waitForFunction(() => window.calls.length === 1);
        assert.deepEqual(await page.evaluate(() => window.calls), [['status', 11, 'dropped']]);
        await page.getByText('Participant status saved.', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('bringing back a participant who left asks first, and then saves the change', async () => {
    const { page, errors } = await visit('/students');
    try {
        const status = page.getByRole('combobox').nth(1);
        await page.getByText('Participant two', { exact: true }).waitFor();
        await status.selectOption('active');
        // Only a dropping question is a danger, so this one is a plain dialog rather than an alert.
        const question = page.getByRole('dialog');
        await question.getByText('Bring this participant back?', { exact: true }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.calls), []);

        await question.getByRole('button', { name: 'Bring back', exact: true }).click();
        await page.waitForFunction(() => window.calls.length === 1);
        assert.deepEqual(await page.evaluate(() => window.calls), [['status', 12, 'active']]);
        await page.getByText('Participant status saved.', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a manager adds a whole group, confirms once, and reads who was not added and why', async () => {
    const { page, errors } = await visit('/students');
    try {
        await page.getByText('Participant one', { exact: true }).waitFor();
        await page.getByRole('button', { name: 'Add people', exact: true }).click();
        const picker = page.getByRole('dialog', { name: 'Add people to this course' });
        await picker.getByLabel('Add everyone from a group').selectOption({ label: 'Tree group' });
        await picker.getByText('4 selected', { exact: true }).waitFor();
        await picker.getByRole('button', { name: 'Continue', exact: true }).click();

        const question = page.getByRole('dialog', { name: 'Add 4 people to this course?' });
        assert.match(await question.innerText(), /gets an email/);
        assert.deepEqual(await page.evaluate(() => window.calls), []);
        await question.getByRole('button', { name: 'Add people', exact: true }).click();

        const result = page.getByRole('status').filter({ hasText: 'was added' });
        await result.getByText('1 person was added.', { exact: true }).waitFor();
        assert.deepEqual(await page.evaluate(() => window.calls), [['add', 101, [21, 22, 23, 24]]]);
        await result
            .getByText('1 person takes part already or runs the course.', { exact: true })
            .waitFor();
        assert.deepEqual(await result.getByRole('listitem').allInnerTexts(), [
            'Member 23 left this course. You can bring them back in the list of participants on the course page.',
            'No place was left for Member 24.',
        ]);

        // The added person is in the list, without an address and with a word about it.
        await page.getByRole('link', { name: 'Member 21', exact: true }).waitFor();
        await page.getByText(/^Added: /).waitFor();
        await page.getByText(/is not shown to the course team/).waitFor();
        await result.getByRole('button', { name: 'Close', exact: true }).click();
        await result.waitFor({ state: 'hidden' });
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('adding that breaks off says so and points to the list', async () => {
    const { page, errors } = await visit('/students?addfail');
    try {
        await page.getByRole('button', { name: 'Add people', exact: true }).click();
        const picker = page.getByRole('dialog', { name: 'Add people to this course' });
        await picker.getByText('Member 21', { exact: true }).click();
        await picker.getByRole('button', { name: 'Continue', exact: true }).click();
        const question = page.getByRole('dialog', { name: 'Add 1 person to this course?' });
        await question.getByRole('button', { name: 'Add people', exact: true }).click();
        await page.getByText('The list could not be finished.', { exact: true }).waitFor();
        await page
            .getByText(
                'The request stopped before everyone was answered. The list of participants shows who was added.',
                { exact: true },
            )
            .waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('somebody who only edits the course is not offered to add people', async () => {
    const { page } = await visit('/students?instructor');
    try {
        await page.getByText('Participant one', { exact: true }).waitFor();
        assert.equal(
            await page.getByRole('button', { name: 'Add people', exact: true }).count(),
            0,
        );
        assert.equal(await page.getByText(/is not shown to the course team/).count(), 0);
    } finally {
        await page.close();
    }
});

test('the course team page names no migration, canary or backfill', async () => {
    const { page, errors } = await visit('/team');
    try {
        await page.getByText('Manager one', { exact: true }).first().waitFor();
        assert.doesNotMatch(await page.locator('body').innerText(), /migration|canary|backfill/i);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a course team that failed to load says so and offers Try again, never that nobody is in it', async () => {
    const { page, errors } = await visit('/team?stafffail');
    try {
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(
            await page.getByText('Nobody is in the course team yet', { exact: true }).count(),
            0,
        );
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByText('Manager one', { exact: true }).first().waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a search for people that failed says so and offers Try again, never that no one matches', async () => {
    const { page, errors } = await visit('/team?candidatesfail');
    try {
        await page
            .getByPlaceholder('Search Network users by name, or type a full email address')
            .fill('Sam L');
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(await page.getByText('No new users match.', { exact: true }).count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page
            .getByRole('button', { name: /Sam Lee/ })
            .first()
            .waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('notification preferences that failed to load say so, and show no choice as saved', async () => {
    const { page, errors } = await visit('/notifications?prefsfail');
    try {
        await page.getByRole('button', { name: 'Try again', exact: true }).waitFor();
        assert.equal(await page.getByRole('radiogroup').count(), 0);

        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByRole('radiogroup').waitFor();
        assert.equal(await page.getByRole('radio', { checked: true }).count(), 1);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
