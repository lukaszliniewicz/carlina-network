import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The learner's record (My Progress), rendered from the real panel with its data served by stand-ins.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, Harness, root, createRoot;
const clients = [];

const stand = {
    api: `export const getMyCertificates = (courseId) => globalThis.__certificates(courseId);
export const renderCertificate = (courseId, awardId) => globalThis.__renderCertificate(courseId, awardId);`,
    Icon: `export default function Icon() { return null; }`,
    feedback: `export const toast = {
        success() {},
        info() {},
        error(message) { globalThis.__toastErrors.push(message); },
    };`,
    ScopedPortal: `export default function ScopedPortal({ children }) { return children ?? null; }`,
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/5/progress',
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import LearningRecordPanel from './src/features/lms/learning/LearningRecordPanel.tsx';
import { QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router';
import React from 'react';
export function Harness({ client, record, course, courseId = 5 }) {
    return React.createElement(
        MemoryRouter,
        { initialEntries: ['/network/courses/' + course.slug + '/progress'] },
        React.createElement(
            QueryClientProvider,
            { client },
            React.createElement(LearningRecordPanel, { courseId, record, course }),
        ),
    );
}`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /^@\/(api|shared\/components\/Icon|shared\/feedback)$|ScopedPortal$/,
                        },
                        (args) => ({
                            path: args.path.split('/').pop(),
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                    }));
                },
            },
        ],
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Harness } = module.exports);
    ({ QueryClient: globalThis.__QueryClient } = require('@tanstack/react-query'));
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    globalThis.__toastErrors = [];
    globalThis.__certificates = async () => ({ awards: [] });
    globalThis.__renderCertificate = async () => ({
        html: '<p>Certificate</p>',
        filename: 'c.html',
    });
});

after(async () => {
    await act(() => root?.unmount());
    for (const client of clients) client.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** A learner's record in the shape the server sends it: the summary, the sessions and the recordings. */
const recordFor = (overrides = {}) => ({
    course_id: 5,
    user_id: 9,
    tracking_visible: true,
    profile: { credential_mode: 'completion', progress_mode: 'sessions' },
    summary: {
        progress_percent: 50,
        progress_basis: 'sessions',
        required_items: 2,
        completed_required_items: 1,
        active_learning_seconds: 600,
        video_active_seconds: 0,
        video_unique_seconds: 0,
        assessments_required: 0,
        assessments_passed: 0,
        assessment_points_earned: 0,
        assessment_points_possible: 0,
        assignments_due: 0,
        assignments_submitted: 0,
        assignments_graded: 0,
        live_minutes_attended: 0,
        completion_status: 'in_progress',
        certificate_status: 'issued',
        last_activity_at: null,
    },
    items: [
        {
            syllabus_id: 1,
            title: 'Week one',
            status: 'completed',
            completed_at: '2026-11-01 10:00:00',
        },
        { syllabus_id: 2, title: 'Week two', status: 'not_started' },
    ],
    media: [],
    ...overrides,
});

/** The course the record belongs to: two sessions, each with its own address. */
const course = {
    id: 5,
    slug: 'spring',
    type: 'live',
    syllabus: [
        { id: 1, slug: 'week-one', title: 'Week one', parent_id: 0 },
        { id: 2, slug: 'week-two', title: 'Week two', parent_id: 0 },
    ],
};

/** One recording of a session, as the server lists it: with the title of its session. */
const mediaRow = (syllabusId, sessionTitle, extra = {}) => ({
    syllabus_id: syllabusId,
    session_title: sessionTitle,
    logical_media_key: `course-5:syllabus-${syllabusId}:timeline-default`,
    active_seconds: 300,
    unique_covered_seconds: 240,
    duration_seconds: 600,
    coverage_percent: 40,
    last_played_at: '2026-11-02 10:00:00',
    ...extra,
});

/** Renders the panel and lets its queries settle. */
async function renderPanel(record, courseForPanel = course) {
    const client = new globalThis.__QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(async () => {
        root.render(React.createElement(Harness, { client, record, course: courseForPanel }));
    });
    await act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
    return dom.window.document.body;
}

test('an issued certificate is described as issued, with its date and no repeated status', async () => {
    globalThis.__certificates = async () => ({
        awards: [
            {
                id: 3,
                public_code: 'abc',
                course_title: 'Spring course',
                credential_mode: 'completion',
                status: 'issued',
                issued_at: '2026-12-09 10:00:00',
            },
        ],
    });
    const body = await renderPanel(recordFor());
    const text = body.textContent;
    assert.match(text, /Issued Dec 9, 2026/);
    assert.doesNotMatch(text, /· issued/);
});

const buttonWith = (text) =>
    Array.from(dom.window.document.querySelectorAll('button')).find((button) =>
        button.textContent.includes(text),
    );

test('a certificate list that failed says so, and Try again loads it', async () => {
    let calls = 0;
    globalThis.__certificates = async () => {
        calls += 1;
        if (calls === 1) throw new Error('connection lost');
        return {
            awards: [
                {
                    id: 4,
                    public_code: 'def',
                    course_title: 'Spring course',
                    credential_mode: 'completion',
                    status: 'issued',
                    issued_at: '2026-12-09 10:00:00',
                },
            ],
        };
    };
    const body = await renderPanel(recordFor());
    assert.match(body.textContent, /Your certificates could not be loaded/);
    assert.doesNotMatch(body.textContent, /No certificate has been issued yet/);

    await act(async () => {
        buttonWith('Try again').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
    assert.equal(calls, 2);
    assert.match(body.textContent, /Spring course/);
    assert.doesNotMatch(body.textContent, /could not be loaded/);
});

const spring = {
    id: 3,
    public_code: 'abc',
    course_title: 'Spring course',
    credential_mode: 'completion',
    status: 'issued',
    issued_at: '2026-12-09 10:00:00',
};

test('a certificate opens in the page, in a frame that runs no scripts, with Print and Download', async () => {
    const opened = [];
    dom.window.open = (...args) => {
        opened.push(args);
        return null;
    };
    globalThis.__certificates = async () => ({ awards: [spring] });
    globalThis.__renderCertificate = async () => ({
        html: '<main><h1>Certificate of completion</h1></main>',
        filename: 'spring-certificate.html',
    });
    await renderPanel(recordFor());
    await act(async () => {
        buttonWith('Spring course').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

    const frame = dom.window.document.querySelector('iframe');
    assert.ok(frame, 'the certificate is shown in a frame on the page');
    assert.equal(frame.getAttribute('sandbox'), 'allow-same-origin allow-modals');
    assert.match(frame.getAttribute('srcdoc') ?? '', /Certificate of completion/);
    assert.ok(buttonWith('Print'), 'Print is offered');
    assert.ok(buttonWith('Download'), 'Download is offered');
    assert.deepEqual(opened, [], 'no new window is opened, so a pop-up blocker cannot stop it');
});

test('a certificate that cannot be fetched says so and opens nothing', async () => {
    globalThis.__certificates = async () => ({ awards: [spring] });
    globalThis.__renderCertificate = async () => {
        throw new Error('offline');
    };
    await renderPanel(recordFor());
    await act(async () => {
        buttonWith('Spring course').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
    assert.equal(dom.window.document.querySelector('iframe'), null);
    assert.equal(globalThis.__toastErrors.length, 1);
});

test('each recording names its session, and the name opens that session', async () => {
    const body = await renderPanel(
        recordFor({ media: [mediaRow(1, 'Week one'), mediaRow(2, 'Week two')] }),
    );
    assert.match(body.textContent, /Week one/);
    assert.match(body.textContent, /Week two/);
    assert.doesNotMatch(body.textContent, /Course media/);
    const hrefs = Array.from(body.querySelectorAll('a')).map((link) => link.getAttribute('href'));
    assert.ok(hrefs.includes('/network/courses/spring/content/week-one/'), JSON.stringify(hrefs));
    assert.ok(hrefs.includes('/network/courses/spring/content/week-two/'), JSON.stringify(hrefs));
});

test('every published session is listed, a time slot inside its session, and the count says what is left', async () => {
    const body = await renderPanel(
        recordFor({
            summary: { ...recordFor().summary, required_items: 3, completed_required_items: 1 },
            items: [
                {
                    syllabus_id: 1,
                    parent_id: 0,
                    title: 'Week one',
                    status: 'completed',
                    completed_at: '2026-11-01 10:00:00',
                },
                { syllabus_id: 11, parent_id: 1, title: 'Tuesday slot', status: 'not_started' },
                { syllabus_id: 2, parent_id: 0, title: 'Week two', status: 'not_started' },
                { syllabus_id: 3, parent_id: 0, title: 'Week three', status: 'not_started' },
            ],
        }),
    );
    assert.match(body.textContent, /Week one/);
    assert.match(body.textContent, /Week two/);
    assert.match(body.textContent, /Week three/);
    assert.doesNotMatch(body.textContent, /Tuesday slot/);
    assert.match(body.textContent, /1 done, 2 left/);
});

test('a completed course with no tiles to fill shows no empty figures or empty messages', async () => {
    const body = await renderPanel(
        recordFor({
            summary: {
                ...recordFor().summary,
                progress_percent: 100,
                completed_required_items: 2,
                completion_status: 'completed',
                active_learning_seconds: 0,
                video_active_seconds: 0,
                video_unique_seconds: 0,
                assessments_required: 0,
                assignments_submitted: 0,
            },
            items: [
                {
                    syllabus_id: 1,
                    parent_id: 0,
                    title: 'Week one',
                    status: 'completed',
                    completed_at: '2026-11-01 10:00:00',
                },
                {
                    syllabus_id: 2,
                    parent_id: 0,
                    title: 'Week two',
                    status: 'completed',
                    completed_at: '2026-11-08 10:00:00',
                },
            ],
            media: [],
        }),
    );
    const text = body.textContent;
    assert.match(text, /2 done, 0 left/);
    assert.doesNotMatch(text, /Active learning/);
    assert.doesNotMatch(text, /Media coverage/);
    assert.doesNotMatch(text, /Course Work/);
    assert.doesNotMatch(text, /Media timelines/);
    assert.doesNotMatch(text, /No required plan items/);
});

test('a course with assignments only shows how many are graded, not a figure of none', async () => {
    const body = await renderPanel(
        recordFor({
            summary: {
                ...recordFor().summary,
                assessments_required: 0,
                assessments_passed: 0,
                assignments_submitted: 2,
                assignments_graded: 1,
            },
        }),
    );
    assert.match(body.textContent, /1 of 2 submissions graded/);
    assert.doesNotMatch(body.textContent, /0\/0/);
});

test('a course with quizzes only counts no submissions', async () => {
    const body = await renderPanel(
        recordFor({
            summary: {
                ...recordFor().summary,
                assessments_required: 1,
                assessments_passed: 1,
                assignments_submitted: 0,
                assignments_graded: 0,
            },
        }),
    );
    assert.match(body.textContent, /Course Work1\/1/);
    assert.doesNotMatch(body.textContent, /submissions? graded/);
});

test('the record opens with a plain sentence, and its certificate comes before the sessions', async () => {
    globalThis.__certificates = async () => ({ awards: [spring] });
    const body = await renderPanel(recordFor());
    const text = body.textContent;
    assert.doesNotMatch(text, /timeline coverage|eligible playback/);
    assert.ok(text.indexOf('Certificates') > -1, 'the certificate block is shown');
    assert.ok(text.indexOf('Certificates') < text.indexOf('Sessions'), 'certificates come first');
});

test('the sessions with a register say where the learner was, and nothing shows without one', async () => {
    const body = await renderPanel(
        recordFor({
            attendance: [
                {
                    session_id: 1,
                    title: 'Week one',
                    start: '2026-11-01T18:00:00Z',
                    present: true,
                    minutes: 90,
                },
                {
                    session_id: 2,
                    title: 'Week two',
                    start: '2026-11-08T18:00:00Z',
                    present: false,
                    minutes: 0,
                },
            ],
        }),
    );
    assert.match(body.textContent, /You were at 1 of 2 sessions, 1h 30m in all\./);
    assert.match(body.textContent, /Week two.*not present/);
    for (const attendance of [[], undefined]) {
        const without = await renderPanel(recordFor({ attendance }));
        assert.doesNotMatch(without.textContent, /Attendance/);
    }
});
