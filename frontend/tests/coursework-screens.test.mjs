import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// What is to do and to grade under My Learning, the placements of an activity with their dates, and the
// preview of a draft, from the real components. The server is a stand-in that notes what it was asked.
const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
// A place whose time differs from the server's, so that a date read as local time shows up.
const previousTimezone = process.env.TZ;
process.env.TZ = 'America/New_York';
const previousGlobals = new Map();
const clients = [];
let dom, Harness, root, createRoot, server;

const calls = [
    'getMyCourseWork',
    'previewAssessment',
    'getCourse',
    'createAssessmentPlacement',
    'updateAssessmentPlacement',
    'deleteAssessmentPlacement',
];
const api = calls
    .map((name) => `export const ${name} = (...args) => globalThis.__server.${name}(...args);`)
    .join('\n');

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/courses',
        pretendToBeVisual: true,
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        navigator: dom.window.navigator,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React, { useState } from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router';
import MyCourseWork from './src/features/lms/pages/CourseCatalog/MyCourseWork.tsx';
import PlacementPanel from './src/features/lms/pages/CourseManagementWorkspace/modules/PlacementPanel.tsx';
import CourseAssessmentPreview from './src/features/lms/pages/CourseAssessmentPreview/index.tsx';
function Placements(props) {
    const [form, onForm] = useState(null);
    return <PlacementPanel {...props} loaded form={form} onForm={onForm} onRevision={() => undefined} />;
}
export function Harness({ client, screen, props = {}, at = '/network/courses' }) {
    return (
        <MemoryRouter initialEntries={[at]}>
            <QueryClientProvider client={client}>
                {screen === 'work' && <MyCourseWork />}
                {screen === 'placements' && <Placements {...props} />}
                {screen === 'preview' && (
                    <Routes>
                        <Route path="/network/courses/:id/manage/assessments/:assessmentId/preview" element={<CourseAssessmentPreview />} />
                    </Routes>
                )}
            </QueryClientProvider>
        </MemoryRouter>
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
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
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
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        loader: 'js',
                        contents: api,
                    }));
                },
            },
        ],
    });
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Harness } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    server = { asked: [] };
    globalThis.__server = new Proxy(
        {},
        {
            get:
                (_, name) =>
                async (...args) => {
                    server.asked.push([name, ...args]);
                    const answer = server[name];
                    if (answer instanceof Error) throw answer;
                    return typeof answer === 'function' ? answer(...args) : answer;
                },
        },
    );
});

after(async () => {
    await act(() => root?.unmount());
    for (const client of clients) client.clear();
    dom?.window.close();
    if (previousTimezone === undefined) delete process.env.TZ;
    else process.env.TZ = previousTimezone;
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const show = async (props) => {
    const { QueryClient } = require('@tanstack/react-query');
    const client = new QueryClient({
        defaultOptions: {
            queries: { retry: false }, // A finished mutation would otherwise hold the process open for its five minutes.
            mutations: { retry: false, gcTime: Infinity },
        },
    });
    clients.push(client);
    await act(() => root.render(React.createElement(Harness, { client, ...props })));
    await settle();
};
const body = () => dom.window.document.body;
const text = () => body().textContent.replace(/\s+/g, ' ');
const all = (selector) => [...body().querySelectorAll(selector)];
const button = (name) =>
    all('button').find(
        (node) => (node.getAttribute('aria-label') || node.textContent).trim() === name,
    );
const press = async (name) => {
    assert.ok(button(name), `a button "${name}"`);
    await act(() => button(name).click());
    await settle();
};
const field = (label) => {
    const node = all('label').find((row) => row.textContent.trim().startsWith(label));
    assert.ok(node, `a field "${label}"`);
    return node.htmlFor
        ? dom.window.document.getElementById(node.htmlFor)
        : node.querySelector('input, select');
};
const fill = async (label, value) => {
    const node = field(label);
    const { prototype } =
        node.tagName === 'SELECT' ? dom.window.HTMLSelectElement : dom.window.HTMLInputElement;
    await act(() => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(node, value);
        node.dispatchEvent(
            new dom.window.Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }),
        );
    });
};
const asked = (name) =>
    server.asked.filter(([called]) => called === name).map(([, ...args]) => args);

const NOW = '2035-03-01T12:00:00Z';
const course = (id) => ({ id, slug: `course-${id}`, title: `Course ${id}` });
const work = (id, extra = {}) => ({
    course: course(5),
    placement_id: id,
    title: `Activity ${id}`,
    assessment_type: 'quiz',
    required: true,
    kind: 'start',
    effective_due_at: null,
    timed: false,
    attempt_id: null,
    returned_at: null,
    ...extra,
});

test('nothing to do and nothing to grade shows nothing', async () => {
    server.getMyCourseWork = { items: [], grading: [], server_now: NOW };
    await show({ screen: 'work' });
    assert.equal(asked('getMyCourseWork').length, 1);
    assert.equal(text().trim(), '');
});

test('each row leads to its work, says when it is due and what to do, and marks what is due within two days', async () => {
    server.getMyCourseWork = {
        items: [
            work(1, { kind: 'in_progress', effective_due_at: '2035-03-01T13:00:00Z', timed: true }),
            work(2, { effective_due_at: '2035-03-02T12:00:00Z' }),
            work(3, { kind: 'retry', effective_due_at: '2035-04-02T12:00:00Z' }),
            work(4, { kind: 'returned', returned_at: '2035-02-27T12:00:00Z' }),
            work(5),
        ],
        grading: [],
        server_now: NOW,
    };
    await show({ screen: 'work' });
    const rows = all('li a');
    assert.deepEqual(
        rows.map((row) => row.getAttribute('href')),
        [1, 2, 3, 4, 5].map((id) => `/network/courses/5/work/${id}`),
    );
    assert.deepEqual(
        rows.map((row) => row.querySelector('.my-course-work-action').textContent),
        ['Continue', 'Begin', 'Try again', 'Read the feedback', 'Begin'],
    );
    assert.deepEqual(
        rows.map((row) =>
            row.querySelector('.my-course-work-due').textContent.replace(/ [A-Z][a-z]+ \d.*/, ''),
        ),
        ['Your time ends', 'Due', 'Due', 'Feedback returned', 'No due date'],
    );
    assert.equal(all('.is-soon').length, 2);
    assert.equal(button('Show all 5'), undefined);
});

test('a longer list opens on request', async () => {
    server.getMyCourseWork = {
        items: [1, 2, 3, 4, 5, 6, 7].map((id) => work(id)),
        grading: [],
        server_now: NOW,
    };
    await show({ screen: 'work' });
    assert.equal(all('li').length, 5);
    await press('Show all 7');
    assert.equal(all('li').length, 7);
    await press('Show fewer');
    assert.equal(all('li').length, 5);
});

test('work to grade is one row per course and leads to its grading list', async () => {
    server.getMyCourseWork = {
        items: [],
        grading: [{ course: course(9), waiting: 1, oldest_submitted_at: '2035-02-20T09:00:00Z' }],
        server_now: NOW,
    };
    await show({ screen: 'work' });
    assert.match(text(), /To grade/);
    assert.match(text(), /1 submission waiting/);
    assert.doesNotMatch(text(), /To do/);
    assert.equal(all('li a')[0].getAttribute('href'), '/network/courses/9/manage/grading');
});

test('a course that could not be read is said, beside what is known', async () => {
    server.getMyCourseWork = { items: [work(1)], incomplete: true, grading: [], server_now: NOW };
    await show({ screen: 'work' });
    assert.match(text(), /One of your courses could not be read just now/);
    assert.equal(all('li').length, 1);
});

test('a list that could not be loaded says so', async () => {
    server.getMyCourseWork = new Error('down');
    await show({ screen: 'work' });
    assert.match(text(), /We could not load what is due\./);
});

// The server's own test compares its answer with this file.
const answered = JSON.parse(
    readFileSync(
        path.resolve(frontend, '../tests/fixtures/lms-assessment-placement-answer.json'),
        'utf8',
    ),
);
const placement = (extra = {}) => ({
    ...answered,
    id: 31,
    assessment_id: 3,
    available_at: null,
    ...extra,
});
const placements = (rows, extra = {}) => ({
    screen: 'placements',
    props: {
        course: { id: 5, syllabus: [{ id: 71, title: 'Week one' }] },
        courseRevision: 12,
        assessmentId: 3,
        placements: rows,
        ...extra,
    },
});

test('the list says when a placement is due, and says so when it is not', async () => {
    await show(
        placements([
            placement(),
            placement({ id: 32, due_at: null, scope: { title: 'Week one' } }),
        ]),
    );
    assert.match(text(), /Due .*10.*2035/);
    assert.match(text(), /No due date/);
});

test('the form shows a stored date in the time zone of the person editing', async () => {
    await show(placements([{ ...answered, id: 31, assessment_id: 3 }]));
    await press('Change the placement in Course level');
    // New York, five hours behind the server on 1 and 10 March 2035.
    assert.equal(field('Opens').value, '2035-03-01T04:00');
    assert.equal(field('Due').value, '2035-03-10T10:00');
});

test('changing the due date sends the due date alone, with the revisions it was read at', async () => {
    server.updateAssessmentPlacement = placement();
    await show(placements([placement()]));
    await press('Change the placement in Course level');
    await fill('Due', '2035-03-20T18:30');
    await press('Save placement');
    assert.deepEqual(asked('updateAssessmentPlacement'), [
        [
            5,
            31,
            {
                due_at: new Date('2035-03-20T18:30').toISOString(),
                expected_revision: 12,
                expected_config_revision: 4,
            },
        ],
    ]);
    assert.equal(button('Save placement'), undefined);
});

test('an emptied due date is sent as none, and an untouched form sends nothing', async () => {
    server.updateAssessmentPlacement = placement({ due_at: null });
    await show(placements([placement()]));
    await press('Change the placement in Course level');
    // The stored time has seconds, which the field does not show: they are no change.
    await press('Save placement');
    assert.equal(asked('updateAssessmentPlacement').length, 0);
    await press('Change the placement in Course level');
    await fill('Due', '');
    await press('Save placement');
    assert.deepEqual(asked('updateAssessmentPlacement')[0][2], {
        due_at: null,
        expected_revision: 12,
        expected_config_revision: 4,
    });
});

test('a due date before the opening date is refused here, and a refusal by the server stays readable in the form', async () => {
    server.updateAssessmentPlacement = Object.assign(new Error('x'), {
        isAxiosError: true,
        response: { status: 409, data: { message: 'Somebody else changed this placement.' } },
    });
    await show(placements([placement()]));
    await press('Change the placement in Course level');
    await fill('Opens', '2035-04-01T10:00');
    await press('Save placement');
    assert.match(text(), /The due date must be later than the opening date\./);
    assert.equal(asked('updateAssessmentPlacement').length, 0);
    await fill('Opens', '2035-03-01T10:00');
    await press('Save placement');
    assert.equal(asked('updateAssessmentPlacement').length, 1);
    assert.match(
        body().querySelector('[role=alert]').textContent,
        /changed this placement|could not be saved/,
    );
});

test('a new placement starts without the dates of the one before', async () => {
    server.createAssessmentPlacement = placement({ id: 40 });
    await show(placements([]));
    await press('Add placement');
    await fill('Due', '2035-03-20T18:30');
    await press('Save placement');
    assert.equal(asked('createAssessmentPlacement')[0][1].assessment_id, 3);
    await press('Add placement');
    assert.equal(field('Due').value, '');
    await fill('Place', 'syllabus_item');
    await press('Save placement');
    assert.match(text(), /Choose the session it belongs to\./);
    await fill('Session / occurrence', '71');
    await press('Save placement');
    const sent = asked('createAssessmentPlacement')[1][1];
    assert.deepEqual(
        [sent.scope_type, sent.scope_id, sent.due_at, sent.availability_mode],
        ['syllabus_item', 71, null, 'inherited'],
    );
});

const draft = (extra = {}) => ({
    assessment: {
        id: 3,
        assessment_type: 'quiz',
        evaluation_mode: 'graded',
        title: 'Reading quiz',
        instructions: '',
        rubric: [],
        points_possible: 3,
        items: [
            {
                item_uuid: 'a',
                item_type: 'single_choice',
                prompt: 'Which one?',
                points: 1,
                guidance: '',
                settings: {},
                options: [
                    { option_uuid: 'a1', option_text: 'This' },
                    { option_uuid: 'a2', option_text: 'That' },
                ],
            },
            {
                item_uuid: 'b',
                item_type: 'file_submission',
                prompt: 'Attach it.',
                points: 2,
                guidance: '',
                settings: {},
                options: [],
            },
        ],
    },
    policy: {
        max_attempts: 2,
        time_limit_minutes: 30,
        passing_percent: 60,
        shuffle_items: true,
        shuffle_options: false,
        feedback_mode: 'after_grading',
    },
    placement: null,
    placements: [],
    result: null,
    ...extra,
});
const AT = '/network/courses/5/manage/assessments/3/preview';

test('the preview shows the questions and the limits, and takes no files', async () => {
    server.previewAssessment = draft();
    await show({ screen: 'preview', at: AT });
    assert.deepEqual(asked('previewAssessment'), [[5, 3, {}]]);
    assert.match(text(), /Preview of the saved draft\./);
    assert.match(text(), /30 minutes/);
    assert.match(text(), /60%/);
    assert.match(text(), /Each learner gets the questions in a different order\./);
    assert.match(text(), /It has no place in the course yet\./);
    assert.equal(body().querySelector('input[type=file]').disabled, true);
    assert.equal(
        all('a')
            .find((link) => /Back to the editor/.test(link.textContent))
            .getAttribute('href'),
        '/network/courses/5/manage/assessments?assessment=3',
    );
});

test('answers are checked by the server, and a changed answer takes the old result away', async () => {
    server.previewAssessment = (_course, _assessment, { responses }) =>
        draft(
            responses
                ? {
                      result: {
                          points_earned: 1,
                          points_possible: 3,
                          graded_by_person: true,
                          passed: null,
                          items: [
                              { item_uuid: 'a', outcome: 'right', points: 1, points_possible: 1 },
                              { item_uuid: 'b', outcome: 'person', points: 0, points_possible: 2 },
                          ],
                      },
                  }
                : {},
        );
    await show({ screen: 'preview', at: AT });
    const choices = () => all('input[type=radio]');
    await act(() => choices()[0].click());
    await press('Check answers');
    assert.deepEqual(Object.keys(asked('previewAssessment').at(-1)[2].responses), ['a']);
    assert.match(text(), /Right/);
    assert.match(text(), /A person grades this answer\./);
    assert.match(text(), /there is no overall result yet\./);
    await act(() => choices()[1].click());
    assert.doesNotMatch(text(), /there is no overall result yet\./);
    assert.equal(choices()[1].checked, true);
});

test('a preview that is refused says so and leads back', async () => {
    server.previewAssessment = new Error('no');
    await show({ screen: 'preview', at: AT });
    assert.match(text(), /The preview could not be loaded\./);
    assert.match(text(), /Back to the editor/);
});
