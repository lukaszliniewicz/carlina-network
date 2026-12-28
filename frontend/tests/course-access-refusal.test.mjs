import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// A site may refuse an enrolment or close a course's content with a reason of its own. The course
// page shows the reason where the button or the notice stands, as text, and links it only to a web
// address.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let render;

const stand = {
    courseContextState: `export function useCourseContext() { return globalThis.__courseContext; }`,
    Icon: `export default function Icon() { return null; }`,
    ActivityItem: `export default function ActivityItem() { return null; }`,
    LoadFailed: `export default function LoadFailed() { return null; }`,
};

before(async () => {
    const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/courses/spring/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    window.IARF_Settings = { user_id: 7, approval_status: 'approved' };
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import AboutAccessNotices from './src/features/lms/pages/CourseView/tabs/AboutAccessNotices.tsx';
import AccessNotice from './src/features/lms/pages/CourseView/AccessNotice.tsx';
import CourseDiscussionTab from './src/features/lms/pages/CourseView/tabs/CourseDiscussionTab.tsx';
import { contentAccessNotice } from './src/features/lms/pages/CourseView/courseAccess.ts';
const wrap = (node) => renderToStaticMarkup(React.createElement(MemoryRouter, null, node));
export const about = (course) => wrap(React.createElement(AboutAccessNotices, { course }));
export const discussion = (course) =>
    wrap(React.createElement(CourseDiscussionTab, { course, discussion: {} }));
// As the page of a closed session builds it.
export const closed = (course) =>
    wrap(React.createElement(AccessNotice, {
        ...contentAccessNotice(course, globalThis.__courseContext),
        targetPath: '/courses/spring/content',
        aboutPath: '/courses/spring',
    }));`,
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
                        {
                            filter: /(courseContextState|components\/(Icon|ActivityItem)|ui\/LoadFailed)$/,
                        },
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
    render = module.exports;
});

const course = (viewRefusal = null) => ({
    id: 1,
    slug: 'spring',
    type: 'course',
    access_mode: 'enrollment',
    capabilities: { view_refusal: viewRefusal },
});

/** A signed-in member who has not enrolled. */
function reader(overrides = {}) {
    globalThis.__courseContext = {
        isLoggedIn: true,
        hasFullAccess: false,
        canEnroll: true,
        enrolRefusal: null,
        enrollMutation: { mutate() {}, isPending: false },
        ...overrides,
    };
}

const read = (html) => {
    const { body } = new JSDOM(html).window.document;
    const texts = (selector) =>
        Array.from(body.querySelectorAll(selector), (node) => node.textContent.trim());
    return {
        headings: texts('h2, h4'),
        buttons: texts('button'),
        links: Array.from(body.querySelectorAll('a'), (anchor) => ({
            href: anchor.getAttribute('href'),
            text: anchor.textContent.trim(),
        })),
        text: body.textContent,
        body,
    };
};

const linksTo = (shown, href) =>
    shown.links.filter((link) => link.href === href).map((link) => link.text);

const enrolRefusal = {
    message: 'Enrolment in this course needs a membership.',
    link: 'https://members.invalid/membership',
};
const viewRefusal = {
    message: 'Join the members programme to read this course.',
    link: 'https://members.invalid/join',
};

test('a refused enrolment gives its reason and link where the button stood', () => {
    reader({ canEnroll: false, enrolRefusal });
    for (const shown of [read(render.about(course())), read(render.closed(course()))]) {
        assert.deepEqual(linksTo(shown, enrolRefusal.link), [enrolRefusal.message]);
        assert.deepEqual(shown.buttons, []);
        // The site has said why, so enrolment is not also called closed.
        assert.deepEqual(shown.headings, ['Enrolment required']);
    }
    assert.deepEqual(linksTo(read(render.closed(course())), '/courses/spring'), [
        'About this course',
    ]);

    reader({ canEnroll: false, enrolRefusal, hasFullAccess: true });
    const open = read(render.about(course()));
    assert.deepEqual(linksTo(open, enrolRefusal.link), [enrolRefusal.message]);
    assert.deepEqual(open.buttons, []);
});

test('closed content gives its reason and link in place of the notice', () => {
    reader({ canEnroll: false });
    for (const shown of [
        read(render.about(course(viewRefusal))),
        read(render.closed(course(viewRefusal))),
    ]) {
        assert.deepEqual(linksTo(shown, viewRefusal.link), [viewRefusal.message]);
        assert.deepEqual(shown.headings, []);
        assert.doesNotMatch(shown.text, /Enrol to access|New enrolments are not being taken/);
    }
});

test('an enrolled member the site refuses sees its reason on the discussion tab', () => {
    // Enrolled, so there is nothing to enrol in and no enrolment to refuse.
    reader({ canEnroll: false, canReadDiscussion: false });
    const shown = read(render.discussion(course(viewRefusal)));
    assert.deepEqual(linksTo(shown, viewRefusal.link), [viewRefusal.message]);
    assert.deepEqual(shown.headings, []);
    assert.doesNotMatch(shown.text, /Enrol to read and participate/);
    assert.deepEqual(read(render.discussion(course())).headings, [
        'Enrolment required for this discussion',
    ]);
});

test('one message given for both refusals is said once, with its link', () => {
    const message = 'This course is for members of the programme.';
    const link = 'https://members.invalid/join';
    // The second round names the page on the enrolment refusal only.
    for (const viewLink of [link, '']) {
        reader({ canEnroll: false, canReadDiscussion: false, enrolRefusal: { message, link } });
        const closedFor = course({ message, link: viewLink });
        for (const shown of [
            read(render.about(closedFor)),
            read(render.closed(closedFor)),
            read(render.discussion(closedFor)),
        ]) {
            assert.equal(shown.text.split(message).length - 1, 1);
            assert.deepEqual(linksTo(shown, link), [message]);
            assert.deepEqual(shown.buttons, []);
        }
    }
});

test('with no refusal the notice and the button stay as they were', () => {
    reader();
    const about = read(render.about(course()));
    assert.deepEqual(about.headings, ['Enrolment required']);
    assert.match(about.text, /Please enrol in this course to access/);
    assert.deepEqual(about.buttons, ['Enrol now']);
    const closed = read(render.closed(course()));
    assert.deepEqual(closed.headings, ['Enrolment required']);
    assert.match(closed.text, /Enrol to access this course's lessons/);
    assert.deepEqual(closed.buttons, ['Enrol now']);

    reader({ hasFullAccess: true });
    assert.deepEqual(read(render.about(course())).buttons, ['Enrol']);

    reader({ canEnroll: false });
    const full = read(render.closed(course()));
    assert.deepEqual(full.headings, ['Enrolment is closed']);
    assert.deepEqual(full.buttons, []);
});

test('a reason is shown as text, and only a web address makes it a link', () => {
    const closedBy = '<b>Members</b> only.';
    const refusedBy = '<b>Members</b> enrol.';
    for (const link of ['javascript:alert(1)', '/membership', '', null]) {
        reader({ canEnroll: false, enrolRefusal: { message: refusedBy, link } });
        for (const shown of [
            read(render.about(course({ message: closedBy, link }))),
            read(render.closed(course({ message: closedBy, link }))),
        ]) {
            for (const message of [closedBy, refusedBy]) {
                assert.ok(shown.text.includes(message), `${link}`);
                assert.ok(
                    shown.links.every((anchor) => !anchor.text.includes(message)),
                    `${link}`,
                );
            }
            assert.equal(shown.body.querySelector('b'), null, `${link}`);
            assert.ok(
                shown.links.every((anchor) => !anchor.href?.startsWith('javascript')),
                `${link}`,
            );
        }
    }
});
