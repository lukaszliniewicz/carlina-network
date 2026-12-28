import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// Media telemetry while the course page is out of view: playing time is sent as playing out of view,
// so the server can count it as coverage, and the time since the last report is sent when the page
// comes back. The page's own clock and visibility are driven here, not the browser's.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, Harness;
let clock = 0;
let visibility = 'visible';
let intervals = [];
let posted = [];

const events = () => [...posted];
const handlers = () => globalThis.__telemetry;

const setVisibility = (state) => {
    visibility = state;
    act(() => {
        dom.window.document.dispatchEvent(new dom.window.Event('visibilitychange'));
    });
};

const runInterval = () => {
    act(() => {
        intervals.at(-1)();
    });
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/spring/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { useLearningMediaTelemetry } from './src/features/lms/learning/useLearningMediaTelemetry.ts';
export function Harness({ context }) {
    globalThis.__telemetry = useLearningMediaTelemetry(context);
    return null;
}`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'learning-api-stand-in',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api\/lms\/learning$/ }, () => ({
                        path: 'learning-api',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        loader: 'js',
                        contents: `export const postLearningEvents = async (courseId, batch) => {
    globalThis.__posted.push(...batch);
};`,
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
        Event: dom.window.Event,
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

    // The page's own clock, visibility and timer, so that each case reads as the course page would.
    previousGlobals.set('performanceNow', Object.getOwnPropertyDescriptor(performance, 'now'));
    Object.defineProperty(performance, 'now', { configurable: true, value: () => clock });
    Object.defineProperty(dom.window.document, 'visibilityState', {
        configurable: true,
        get: () => visibility,
    });
    dom.window.setInterval = (callback) => {
        intervals.push(callback);
        return intervals.length;
    };
    dom.window.clearInterval = () => {};
    globalThis.__posted = posted;
    globalThis.fetch = async (_url, init) => {
        if (init?.body) posted.push(...JSON.parse(init.body).events);
        return { ok: true };
    };
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    clock = 0;
    visibility = 'visible';
    intervals = [];
    posted.length = 0;
    globalThis.__telemetry = null;
    await act(() => {
        root.render(
            React.createElement(Harness, {
                context: { enabled: true, courseId: 7, mediaKey: 'media-1' },
            }),
        );
    });
});

after(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    const nowDescriptor = previousGlobals.get('performanceNow');
    if (nowDescriptor) Object.defineProperty(performance, 'now', nowDescriptor);
    else delete performance.now;
    for (const [name, descriptor] of previousGlobals) {
        if (name === 'performanceNow') continue;
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** Plays from 0 to 15 seconds in view, then leaves the page with the recording still playing. */
const playInViewThenHide = () => {
    handlers().play(0, 600);
    for (const second of [5, 10, 15]) {
        clock = second * 1000;
        handlers().progress(second, 600);
    }
    setVisibility('hidden');
};

test('playing out of view is sent on each report, marked as out of view', () => {
    playInViewThenHide();
    const leaving = events().find((event) => event.event_type === 'page_hidden');
    assert.equal(leaving.document_visible, true, 'the time up to leaving the page is in view');
    assert.equal(leaving.wall_active_ms, 15000);

    for (const second of [20, 25, 30]) {
        clock = second * 1000;
        handlers().progress(second, 600);
    }
    runInterval();

    const outOfView = events().filter((event) => event.document_visible === false);
    assert.equal(outOfView.length, 1, 'the 15 second report while out of view is sent');
    assert.equal(outOfView[0].event_type, 'heartbeat');
    assert.equal(outOfView[0].active_playback, true);
    assert.equal(outOfView[0].range_start_ms, 15000);
    assert.equal(outOfView[0].range_end_ms, 30000);
    assert.equal(outOfView[0].media_delta_ms, 15000);
});

test('the playing time since the last report is sent when the page comes back', () => {
    playInViewThenHide();
    for (const second of [20]) {
        clock = second * 1000;
        handlers().progress(second, 600);
    }
    clock = 25000;
    setVisibility('visible');
    // The queue goes out on the next report, as it does in the course page.
    runInterval();

    const back = events().filter((event) => event.document_visible === false);
    assert.equal(back.length, 1, 'the tail played out of view is sent once');
    assert.equal(back[0].range_start_ms, 15000);
    assert.equal(back[0].range_end_ms, 20000);
    assert.equal(back[0].media_delta_ms, 5000);
    assert.equal(back[0].active_playback, true);
});

test('a paused recording out of view sends no playing report', () => {
    playInViewThenHide();
    handlers().pause(20, 600);
    const sentBeforePause = events().length;
    clock = 30000;
    runInterval();
    assert.equal(
        events()
            .slice(sentBeforePause)
            .filter((event) => event.event_type === 'heartbeat').length,
        0,
        'nothing plays while the recording is paused',
    );
});
