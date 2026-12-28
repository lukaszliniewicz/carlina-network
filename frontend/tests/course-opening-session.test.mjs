import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The address of a course's content tab without a session: the session the page opens. The hook
// runs in a router, and the test reads where it sent the reader.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, Harness, setWhere, readWhere, root, createRoot;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import { useCourseAddress } from './src/features/lms/pages/CourseView/useCourseAddress.ts';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router';
import React from 'react';
function Where() {
    where = useLocation().pathname;
    return null;
}
function Opening({ course }) {
    useCourseAddress({
        course,
        id: course.slug,
        session: undefined,
        textId: undefined,
        activeTab: 'content',
        isLoading: false,
    });
    return null;
}
export function Harness({ course }) {
    return (
        <MemoryRouter initialEntries={[\`/courses/\${course.slug}/content\`]}>
            <Routes>
                <Route path="*" element={<Opening course={course} />} />
            </Routes>
            <Where />
        </MemoryRouter>
    );
}
export const setWhere = (value) => { where = value; };
export const readWhere = () => where;`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', 'react-router'],
        logLevel: 'silent',
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/',
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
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
    ({ Harness, setWhere, readWhere } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    setWhere(null);
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** A date the way the server writes it: UTC, without a zone, `YYYY-MM-DD HH:MM:SS`. */
const at = (minutesFromNow) =>
    new Date(Date.now() + minutesFromNow * 60_000).toISOString().slice(0, 19).replace('T', ' ');

const session = (id, slug, extra = {}) => ({
    id,
    slug,
    title: slug,
    parent_id: 0,
    sort_order: id,
    duration_minutes: 60,
    ...extra,
});

async function openContent(course) {
    await act(() => root.render(React.createElement(Harness, { course })));
    return readWhere();
}

test('a session that began five minutes ago is the one the content tab opens', async () => {
    const course = {
        id: 1,
        slug: 'spring',
        type: 'live',
        syllabus: [
            session(1, 'week-one', { start_date: at(-5) }),
            session(2, 'week-two', { start_date: at(7 * 24 * 60) }),
        ],
    };
    const opened = await openContent(course);
    assert.match(opened, /\/week-one\/?$/);
});

test('a session that has ended is passed over for the first one still to end', async () => {
    const course = {
        id: 1,
        slug: 'spring',
        type: 'live',
        syllabus: [
            session(1, 'week-one', { start_date: at(-3 * 24 * 60) }),
            session(2, 'week-two', { start_date: at(-5) }),
            session(3, 'week-three', { start_date: at(7 * 24 * 60) }),
        ],
    };
    assert.match(await openContent(course), /\/week-two\/?$/);
});

test('a self-paced learner in mid-course opens the lesson where they are', async () => {
    const course = {
        id: 9,
        slug: 'reading-circle',
        type: 'self-paced',
        progression: {
            units_open: 'all',
            next_unit_id: 7,
            completed_units: 6,
            total_units: 12,
        },
        syllabus: Array.from({ length: 12 }, (_, index) =>
            session(index + 1, `lesson-${index + 1}`),
        ),
    };
    assert.match(await openContent(course), /\/lesson-7\/?$/);
});
