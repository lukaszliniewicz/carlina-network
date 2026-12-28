import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// A recording a reader may not open is said to be available, with no link to it. The summary and the
// session page never say that a recording is planned, pending or not yet there when one exists.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let render;

const stand = {
    Icon: `export default function Icon() { return null; }`,
    LocalizedMediaPlayer: `export default function LocalizedMediaPlayer() { return null; }`,
    countAudience: `export function countAudience() { return Promise.resolve(); }`,
    countsAudience: `export function countsAudience() { return false; }`,
    watchSteps: `export function createWatchSteps() { return () => {}; }`,
    learnerPlace: `export function useMediaPlace() { return { offer: null, onProgress() {}, dismiss() {} }; }
export function formatPlaceTime() { return ''; }`,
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
import CourseSessionRecording, { CourseRecordingSummary } from './src/features/lms/pages/CourseView/CourseRecordingInfo.tsx';
const wrap = (node) => renderToStaticMarkup(React.createElement(MemoryRouter, null, node));
export const summary = (course) =>
    wrap(React.createElement(CourseRecordingSummary, {
        course,
        href: (session) => '/network/courses/' + course.slug + '/sessions/' + session.id,
    }));
export const session = (props) =>
    wrap(React.createElement(CourseSessionRecording, {
        isEnrolled: false,
        language: 'en',
        languageRegistry: [],
        href: (row) => '/network/courses/' + props.course.slug + '/sessions/' + row.id,
        ...props,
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
                            filter: /(components\/Icon|components\/LocalizedMediaPlayer|audience\/(countAudience|countsAudience|watchSteps)|learnerPlace)$/,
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

const past = '2000-01-01 10:00:00';
const session = (id, extra = {}) => ({
    id,
    slug: `session-${id}`,
    title: `Session ${id}`,
    start_date: past,
    ...extra,
});
const webinar = (syllabus, extra = {}) => ({
    id: 42,
    slug: 'webinar',
    title: 'Webinar',
    type: 'webinar',
    status: 'published',
    recording_plan: 'planned',
    syllabus,
    media_tracks: [],
    ...extra,
});
// A main recording on a session, ready and playable, as a reader who may watch it is given.
const playable = (entityId) => ({
    entity_type: 'syllabus',
    entity_id: entityId,
    role: 'main',
    readiness_status: 'ready',
    sources: [{ provider: 'youtube', provider_ref: 'QmAbCdEfGhI', readiness_status: 'ready' }],
});
const text = (html) => new JSDOM(html).window.document.body.textContent.replace(/\s+/g, ' ').trim();
const links = (html) => new JSDOM(html).window.document.querySelectorAll('a[href]').length;

test('a visitor is told a released recording exists, with no link to it', () => {
    const html = render.summary(webinar([session(10, { recording_released: true })]));
    assert.match(text(html), /Recordings available\./);
    assert.equal(links(html), 0);
    assert.doesNotMatch(text(html), /planned/);
});

test('a reader who may watch the recording keeps the link to it', () => {
    const html = render.summary(webinar([session(10)], { media_tracks: [playable(10)] }));
    assert.match(text(html), /Recordings available\./);
    assert.match(text(html), /View recordings/);
    assert.equal(links(html), 1);
});

test('a course with nothing released still says what is planned', () => {
    const html = render.summary(webinar([session(10)]));
    assert.match(text(html), /Recordings are planned for this webinar\./);
});

test('the session page of a withheld recording says it is available, not that none was added', () => {
    const row = session(10, { recording_released: true });
    const html = render.session({
        course: webinar([row]),
        session: row,
        isPast: true,
        isUpcoming: false,
    });
    assert.match(text(html), /Recordings available\./);
    assert.doesNotMatch(text(html), /No recording has been added\./);
    assert.doesNotMatch(text(html), /Video not yet available\./);
    assert.equal(links(html), 0);
});

test('a time slot page with a withheld recording of its own says it is available', () => {
    const row = session(61, { recording_released: true });
    const html = render.session({
        course: webinar([row]),
        session: row,
        isPast: true,
        isUpcoming: false,
    });
    assert.match(text(html), /Recordings available\./);
    assert.doesNotMatch(text(html), /Video not yet available\./);
});

test('a session with a recording still processing keeps the placeholder', () => {
    // Held yesterday: within the expected time for a recording, so the page says it is not out yet.
    const yesterday = new Date(Date.now() - 86400000).toISOString().slice(0, 19).replace('T', ' ');
    const row = session(20, { start_date: yesterday });
    const html = render.session({
        course: webinar([row]),
        session: row,
        isPast: true,
        isUpcoming: false,
    });
    assert.match(text(html), /Video not yet available\./);
    assert.doesNotMatch(text(html), /Recordings available\./);
});
