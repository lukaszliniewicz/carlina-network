import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Run with --test-force-exit (see package.json): the dialog's query timers keep the process alive after the tests.
// The sync link names everything the feed carries, private events and task deadlines included, before the link is
// made and beside its URL. The Calendar API is a stand-in that returns the feed the test sets.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const FEED_URL = 'https://example.test/feeds/fake-token-123/basic.ics';
const INTRO = 'saved events, private events and task deadlines.';
const URL_NOTE =
    'Anyone with this URL can read the feed, including your private events and task deadlines.';

let dom, ui, root, client, createRootFn, feed;
const previousGlobals = new Map();

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as CalendarExportDialog } from './src/features/calendar/components/CalendarExportDialog';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';`,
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
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/api\/calendar$/ }, () => ({
                        path: 'calendar-api',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        contents: 'module.exports = globalThis.calendarApi;',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'feedback-stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'feedback-stand-in' }, () => ({
                        contents: 'module.exports = globalThis.feedbackStandIn;',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid',
    });
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text, ...values) => text.replace(/%[sd]/g, () => String(values.shift())),
        isRTL: () => false,
    };
    dom.window.wp = { i18n };
    const calendarApi = {
        getPersonalCalendarFeed: async () => feed,
        activatePersonalCalendarFeed: async () => feed,
        revokePersonalCalendarFeed: async () => feed,
        exportPersonalCalendar: async () => '',
    };
    const feedbackStandIn = {
        toast: { success() {}, error() {}, info() {} },
        confirmDialog: async () => true,
    };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        navigator: dom.window.navigator,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        calendarApi,
        feedbackStandIn,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    dom.window.HTMLElement.prototype.scrollIntoView ??= () => {};
    createRootFn = require('react-dom/client').createRoot;
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ui = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    client?.clear();
    feed = { active: false, feed_url: '' };
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRootFn(dom.window.document.getElementById('root'));
    client = new ui.QueryClient({
        defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { retry: false } },
    });
});

after(async () => {
    await act(() => root?.unmount());
    client?.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));

async function openSync() {
    await act(() =>
        root.render(
            React.createElement(
                ui.QueryClientProvider,
                { client },
                React.createElement(ui.CalendarExportDialog, {
                    open: true,
                    items: [],
                    from: '2027-01-01T00:00:00Z',
                    to: '2027-01-31T00:00:00Z',
                    onClose: () => {},
                }),
            ),
        ),
    );
    await settle();
    return dom.window.document.body.textContent;
}

test('before the link is made, the sync text names private events and task deadlines', async () => {
    const text = await openSync();
    assert.ok(text.includes(INTRO), 'the sync intro names private events and task deadlines');
});

test('beside the link, the URL note names private events and task deadlines', async () => {
    feed = {
        active: true,
        feed_url: FEED_URL,
        webcal_url: FEED_URL.replace('https://', 'webcal://'),
    };
    const text = await openSync();
    assert.ok(
        text.includes(URL_NOTE),
        'the note beside the URL names private events and task deadlines',
    );
});
