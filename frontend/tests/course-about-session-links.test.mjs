import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// Every session on the About tab is a link to the session, so a keyboard, a switch or a screen reader
// user can open it, and a new tab can be opened from it. A session the reader may not open is not a link.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let render;

const stand = {
    courseContextState: `export function useCourseContext() {
        return { hasFullAccess: globalThis.__aboutHasFullAccess !== false };
    }`,
    SessionCoverImage: `export default function SessionCoverImage() { return null; }`,
    Icon: `export default function Icon() { return null; }`,
};

before(async () => {
    const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/courses/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import AboutSyllabus from './src/features/lms/pages/CourseView/tabs/AboutSyllabus.tsx';
import { processSyllabus } from './src/features/lms/pages/CourseView/courseSessionTimes.ts';
export const render = (course, displayTz = 'UTC') =>
    renderToStaticMarkup(
        React.createElement(
            MemoryRouter,
            { initialEntries: ['/network/courses/' + course.slug + '/about'] },
            React.createElement(AboutSyllabus, {
                course,
                processedSyllabus: processSyllabus(course),
                displayTz,
                aboutSyllabusTab: 'upcoming',
                setAboutSyllabusTab: () => {},
            }),
        ),
    );`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', 'react-dom/server', 'react-router'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        { filter: /(courseContextState|SessionCoverImage|components\/Icon)$/ },
                        (args) => ({ path: args.path.split('/').pop(), namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ render } = module.exports);
});

const session = (id, slug, extra = {}) => ({
    id,
    slug,
    title: slug.replace(/-/g, ' '),
    parent_id: 0,
    sort_order: id,
    duration_minutes: 60,
    ...extra,
});

const links = (html) =>
    Array.from(new JSDOM(html).window.document.querySelectorAll('a[href]')).map((anchor) => ({
        href: anchor.getAttribute('href'),
        text: anchor.textContent.trim(),
    }));

const farFuture = '2099-06-01 10:00:00';

test('each session on About is a link to that session, and each time slot too', () => {
    globalThis.__aboutHasFullAccess = true;
    const course = {
        id: 1,
        slug: 'spring',
        type: 'live',
        syllabus: [
            session(1, 'week-one', { start_date: farFuture }),
            session(2, 'week-two', {
                occurrences: [
                    session(21, 'slot-a', { start_date: farFuture }),
                    session(22, 'slot-b', { start_date: '2099-06-03 10:00:00' }),
                ],
            }),
        ],
    };
    const found = links(render(course));
    assert.ok(
        found.some(
            (link) =>
                link.href === '/network/courses/spring/content/week-one/' &&
                link.text.includes('week one'),
        ),
        JSON.stringify(found),
    );
    assert.ok(
        found.some((link) => link.href === '/network/courses/spring/content/slot-a/'),
        JSON.stringify(found),
    );
    assert.ok(
        found.some((link) => link.href === '/network/courses/spring/content/slot-b/'),
        JSON.stringify(found),
    );
});

test('a session the reader may not open is shown without a link', () => {
    globalThis.__aboutHasFullAccess = false;
    const course = {
        id: 1,
        slug: 'spring',
        type: 'live',
        syllabus: [session(1, 'week-one', { start_date: farFuture })],
    };
    const found = links(render(course));
    assert.deepEqual(found, []);
    globalThis.__aboutHasFullAccess = true;
});

test('the zone the times are shown in is named as the meeting screens name it', () => {
    globalThis.__aboutHasFullAccess = true;
    const course = {
        id: 1,
        slug: 'spring',
        type: 'live',
        timezone: 'Europe/Warsaw',
        syllabus: [session(1, 'week-one', { start_date: farFuture })],
    };
    const text = new JSDOM(render(course, 'Europe/Warsaw')).window.document.body.textContent;
    assert.match(text, /Times adjusted to Warsaw \(UTC\+[12]\)/);
    assert.doesNotMatch(text, /Europe/);
});
