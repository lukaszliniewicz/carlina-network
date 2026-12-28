import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// Course work on a session page and in the Course Work tab, from the real components.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, Harness, root, createRoot;
const clients = [];

const stand = {
    api: `export const getSyllabusActivities = (courseId, sessionId) => globalThis.__syllabusActivities(courseId, sessionId);
export const getOccurrenceActivities = (courseId, sessionId) => globalThis.__occurrenceActivities(courseId, sessionId);`,
    Icon: `export default function Icon() { return null; }`,
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/5/work',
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
            contents: `import { QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router';
import React from 'react';
import CourseWorkPanel, { SessionActivities } from './src/features/lms/learning/CourseWorkPanel.tsx';
export function Harness({ client, mode, data, source }) {
    const inner = mode === 'panel'
        ? React.createElement(CourseWorkPanel, { data, courseId: 5 })
        : React.createElement(SessionActivities, source);
    return React.createElement(
        MemoryRouter,
        { initialEntries: ['/network/courses/5/work'] },
        React.createElement(QueryClientProvider, { client }, inner),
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
        external: [
            'react',
            'react/jsx-runtime',
            'react-dom',
            '@tanstack/react-query',
            'react-router',
        ],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        { filter: /^@\/(api|shared\/components\/Icon)$/ },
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
    globalThis.__syllabusActivities = async () => ({ has_course_work: false, groups: {} });
    globalThis.__occurrenceActivities = async () => ({ has_course_work: false, groups: {} });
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

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

/** One activity of a session, as the work list has it. */
const activity = (extra = {}) => ({
    placement_id: 1,
    title: 'Reading quiz',
    assessment_type: 'quiz',
    required: false,
    state: 'available',
    scope: null,
    attempt: null,
    ...extra,
});

const workData = (upcoming) => ({
    course_id: 5,
    has_course_work: true,
    groups: {
        available: [],
        upcoming,
        in_progress: [],
        awaiting_feedback: [],
        returned: [],
        completed: [],
        closed: [],
    },
});

test('an activity that is not open yet says when it opens', async () => {
    const client = new globalThis.__QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(async () => {
        root.render(
            React.createElement(Harness, {
                client,
                mode: 'panel',
                data: workData([
                    activity({
                        state: 'upcoming',
                        title: 'Final quiz',
                        available_at: '2099-06-01 10:00:00',
                        due_at: '2099-06-08 10:00:00',
                    }),
                ]),
            }),
        );
    });
    await act(flush);
    const text = dom.window.document.body.textContent;
    assert.match(text, /Opens .*2099/, 'the opening time is shown');
    assert.match(text, /Due .*2099/, 'the due date is still shown');
});

test('an open attempt shows its own deadline, and a quiz that can be tried again says so', async () => {
    const client = new globalThis.__QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    const data = workData([]);
    const due = '2099-06-08T10:00:00Z';
    data.groups.in_progress = [
        activity({
            title: 'Timed quiz',
            state: 'in_progress',
            due_at: due,
            effective_due_at: '2098-05-01T10:00:00Z',
            timed: true,
        }),
        activity({
            placement_id: 2,
            title: 'Reopened quiz',
            state: 'in_progress',
            due_at: due,
            effective_due_at: null,
            timed: false,
        }),
    ];
    data.groups.completed = [
        activity({ placement_id: 3, title: 'Missed quiz', state: 'completed', can_retry: true }),
        activity({ placement_id: 4, title: 'Passed quiz', state: 'completed', can_retry: false }),
    ];
    await act(async () => {
        root.render(React.createElement(Harness, { client, mode: 'panel', data }));
    });
    await act(flush);
    const cards = [...dom.window.document.querySelectorAll('a')].map((link) => link.textContent);
    assert.match(cards[0], /Your time ends .*2098/);
    assert.doesNotMatch(cards[1], /Due|2099/, 'a reopened attempt without a deadline shows none');
    assert.match(cards[2], /Try again/);
    assert.match(cards[3], /Review result/);
});

test('an activity in a lesson that is still locked says so and leads nowhere', async () => {
    const client = new globalThis.__QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    const data = workData([]);
    data.groups.available = [
        activity({ title: 'Locked quiz', lock: { reason: 'order', after_unit_id: 4 } }),
        activity({ placement_id: 2, title: 'Open quiz', lock: null }),
    ];
    await act(async () => {
        root.render(React.createElement(Harness, { client, mode: 'panel', data }));
    });
    await act(flush);
    const { body } = dom.window.document;
    assert.match(body.textContent, /This lesson opens when you finish the lessons before it\./);
    assert.match(body.textContent, /Not open yet/);
    const links = [...body.querySelectorAll('a')].map((link) => link.textContent);
    assert.equal(links.length, 1, 'only the open activity is a link');
    assert.match(links[0], /Open quiz/);
});

test('activities that could not be loaded say so, with Try again, and the section stays', async () => {
    let calls = 0;
    globalThis.__syllabusActivities = async () => {
        calls += 1;
        throw new Error('connection lost');
    };
    const client = new globalThis.__QueryClient();
    clients.push(client);
    await act(async () => {
        root.render(
            React.createElement(Harness, {
                client,
                mode: 'session',
                source: { courseId: 5, sessionId: 11, occurrence: false },
            }),
        );
    });
    // One automatic retry follows the first failure, after about a second.
    await act(() => new Promise((resolve) => setTimeout(resolve, 1500)));
    const text = dom.window.document.body.textContent;
    assert.equal(calls, 2, 'the request was retried once');
    assert.match(text, /Activities could not be loaded/);
    assert.ok(
        Array.from(dom.window.document.querySelectorAll('button')).some((button) =>
            button.textContent.includes('Try again'),
        ),
        'Try again is offered',
    );
});

test('a course without activities for this person shows no section and no failure', async () => {
    let calls = 0;
    globalThis.__syllabusActivities = async () => {
        calls += 1;
        throw Object.assign(new Error('Request failed with status code 404'), {
            isAxiosError: true,
            response: { status: 404, data: { code: 'course_work_unavailable' } },
        });
    };
    const client = new globalThis.__QueryClient();
    clients.push(client);
    await act(async () => {
        root.render(
            React.createElement(Harness, {
                client,
                mode: 'session',
                source: { courseId: 5, sessionId: 11, occurrence: false },
            }),
        );
    });
    await act(flush);
    assert.equal(calls, 1, 'an answer is not asked for again');
    assert.equal(dom.window.document.getElementById('root').textContent, '');
});
