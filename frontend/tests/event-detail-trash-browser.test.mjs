// Deleting from the group window: one event, or one occurrence of a series, moves to Trash after an optional
// reason is asked for. A whole series is still removed for good, and asks for no reason.
import assert from 'node:assert/strict';
import { after, afterEach, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
const nodeSetTimeout = globalThis.setTimeout;
const tick = (ms = 20) => new Promise((resolve) => nodeSetTimeout(resolve, ms));

let dom;
let EventDetailModal;
let root = null;
let container = null;
let calls = freshCalls();

function freshCalls() {
    return { deleted: [], prompts: [], toasts: [], closed: 0, promptAnswer: '' };
}

/** The API and the feedback helpers are replaced by recorders; everything else is the real code. */
const fixtures = {
    '@/api':
        'export const deleteEvent = (...args) => window.__eventDetailTest.deleteEvent(...args);',
    '@/shared/feedback': `
        export const toast = {
            success: (message) => window.__eventDetailTest.toast('success', message),
            error: (message) => window.__eventDetailTest.toast('error', message),
        };
        export const promptDialog = (message) => window.__eventDetailTest.prompt(message);
    `,
};

const baseEvent = (overrides = {}) => ({
    id: 42,
    title: 'Choir practice',
    description: '',
    category_name: 'Music',
    start_date: '2027-01-10 18:00:00',
    end_date: '2027-01-10 19:00:00',
    event_timezone: 'UTC',
    all_day: 0,
    event_type: 'single',
    sessions: [],
    recurrence_id: null,
    ...overrides,
});

const buttonWithText = (text) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === text);

const click = async (element) => {
    assert.ok(element, 'the control to click is on the page');
    await act(async () => {
        element.click();
        await tick();
    });
};

const unmountModal = async () => {
    if (!root) return;
    const finished = root;
    root = null;
    await act(async () => {
        finished.unmount();
    });
    container?.remove();
    container = null;
};

const render = async (event) => {
    await unmountModal();
    container = dom.window.document.createElement('div');
    dom.window.document.body.appendChild(container);
    root = createRoot(container);
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
    });
    await act(async () => {
        root.render(
            React.createElement(
                QueryClientProvider,
                { client: queryClient },
                React.createElement(EventDetailModal, {
                    event,
                    onClose: () => {
                        calls.closed += 1;
                    },
                    onEdit: () => {},
                    canEdit: true,
                    displayTimezone: 'UTC',
                    onCopyLink: () => {},
                }),
            ),
        );
    });
};

before(async () => {
    dom = new JSDOM('<html lang="en-GB"><body><div id="root"></div></body></html>', {
        url: 'https://network.invalid/network/groups/trustees/events',
        locale: 'en-GB',
    });
    new Function('window', wpI18nStubScript)(dom.window);
    dom.window.IARF_Settings = { root: '/wp-json/', localeContext: { htmlLang: 'en-GB' } };
    dom.window.HTMLElement.prototype.scrollIntoView = () => {};
    dom.window.HTMLElement.prototype.attachEvent = () => {};
    Object.defineProperties(globalThis, {
        window: { configurable: true, writable: true, value: dom.window },
        document: { configurable: true, writable: true, value: dom.window.document },
        HTMLElement: { configurable: true, writable: true, value: dom.window.HTMLElement },
        Element: { configurable: true, writable: true, value: dom.window.Element },
        navigator: {
            configurable: true,
            writable: true,
            value: { language: 'en-GB', languages: ['en-GB'] },
        },
        IS_REACT_ACT_ENVIRONMENT: { configurable: true, writable: true, value: true },
    });
    dom.window.__eventDetailTest = {
        deleteEvent: async (id, params) => {
            calls.deleted.push({ id, params });
            return {};
        },
        toast: (kind, message) => calls.toasts.push({ kind, message }),
        prompt: async (message) => {
            calls.prompts.push(message);
            return calls.promptAnswer;
        },
        deleteUrls: [],
    };

    const compiled = await build({
        stdin: {
            contents:
                "export { default } from './src/features/groups/components/EventDetailModal.tsx';",
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: [
            'react',
            'react/jsx-runtime',
            'react-dom',
            'react-dom/client',
            '@tanstack/react-query',
        ],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'event-detail-fixtures',
                setup(builder) {
                    for (const [filter, contents] of Object.entries(fixtures)) {
                        const namespace = `fixture:${filter}`;
                        builder.onResolve(
                            {
                                filter: new RegExp(
                                    '^' + filter.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$',
                                ),
                            },
                            () => ({ path: filter, namespace }),
                        );
                        builder.onLoad({ filter: /.*/, namespace }, () => ({
                            loader: 'js',
                            contents,
                        }));
                    }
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
    EventDetailModal = module.exports.default;
});

afterEach(async () => {
    await unmountModal();
});

after(async () => {
    await unmountModal();
    await tick();
    dom?.window.close();
    delete globalThis.window;
    delete globalThis.document;
});

test('a single event moves to Trash with the reason the staff member gives, trimmed', async () => {
    calls = freshCalls();
    calls.promptAnswer = '  Duplicate listing  ';
    await render(baseEvent());

    await click(document.querySelector('[aria-label="Delete event"]'));
    assert.match(document.body.textContent, /Move this event to Trash\?/);
    await click(buttonWithText('Move to Trash'));

    assert.equal(calls.prompts.length, 1, 'the reason is asked for once');
    assert.match(calls.prompts[0], /will move to Trash/);
    assert.match(calls.prompts[0], /emailed to the person who created the event/);
    assert.deepEqual(calls.deleted, [
        { id: 42, params: { force: false, reason: 'Duplicate listing' } },
    ]);
    assert.deepEqual(calls.toasts, [{ kind: 'success', message: 'Event moved to Trash.' }]);
    assert.equal(calls.closed, 1);
});

test('cancelling the reason keeps the event and sends nothing', async () => {
    calls = freshCalls();
    calls.promptAnswer = null;
    await render(baseEvent());

    await click(document.querySelector('[aria-label="Delete event"]'));
    await click(buttonWithText('Move to Trash'));

    assert.equal(calls.prompts.length, 1);
    assert.deepEqual(calls.deleted, []);
    assert.equal(calls.closed, 0);
});

test('nobody is asked for a reason about an event of their own', async () => {
    calls = freshCalls();
    const settings = dom.window.IARF_Settings;
    dom.window.IARF_Settings = { ...settings, user_id: 7 };
    try {
        await render(baseEvent({ created_by: 7 }));
        await click(document.querySelector('[aria-label="Delete event"]'));
        await click(buttonWithText('Move to Trash'));
    } finally {
        dom.window.IARF_Settings = settings;
    }

    assert.equal(calls.prompts.length, 0);
    assert.equal(calls.deleted.length, 1);
    assert.equal(calls.deleted[0].params.force, false);
    assert.equal(calls.closed, 1);
});

test('one occurrence of a series moves to Trash after the same question', async () => {
    calls = freshCalls();
    calls.promptAnswer = '';
    await render(baseEvent({ recurrence_id: 'series-7', event_type: 'recurring' }));

    await click(document.querySelector('[aria-label="Delete event"]'));
    assert.match(document.body.textContent, /move just this occurrence to Trash/);
    await click(buttonWithText('This event only'));

    assert.equal(calls.prompts.length, 1);
    assert.deepEqual(calls.deleted, [{ id: 42, params: { force: false, reason: '' } }]);
    assert.equal(calls.closed, 1);
});

test('the whole series is still removed for good and asks for no reason', async () => {
    calls = freshCalls();
    await render(baseEvent({ recurrence_id: 'series-7', event_type: 'recurring' }));

    await click(document.querySelector('[aria-label="Delete event"]'));
    await click(buttonWithText('Entire series'));

    assert.equal(calls.prompts.length, 0);
    assert.deepEqual(calls.deleted, [{ id: 42, params: { delete_series: true } }]);
    assert.deepEqual(calls.toasts, []);
    assert.equal(calls.closed, 1);
});

test('the delete request sends force=0 for a trash, because the server reads the string false as true', async () => {
    const compiled = await build({
        stdin: {
            contents: "export { deleteEvent } from './src/api/events.ts';",
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        outdir: 'fixture-out',
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'delete-request-client',
                setup(builder) {
                    builder.onResolve({ filter: /^\.\/client$/ }, (args) =>
                        args.importer.endsWith('/src/api/events.ts')
                            ? { path: 'client', namespace: 'fixture:client' }
                            : undefined,
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'fixture:client' }, () => ({
                        loader: 'js',
                        contents:
                            'export const UPLOAD_REQUEST_TIMEOUT_MS = 0; ' +
                            'export default { delete: async (url) => { window.__eventDetailTest.deleteUrls.push(url); return { data: null }; } };',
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
    const { deleteEvent } = module.exports;

    dom.window.__eventDetailTest.deleteUrls = [];
    await deleteEvent(42, { force: false, reason: 'Duplicate listing' });
    await deleteEvent(43, { force: false, reason: '' });
    await deleteEvent(44, { delete_series: true });
    await deleteEvent(45);

    assert.deepEqual(dom.window.__eventDetailTest.deleteUrls, [
        'iarf-cal/v1/events/42?force=0&reason=Duplicate+listing',
        'iarf-cal/v1/events/43?force=0',
        'iarf-cal/v1/events/44?force=true&delete_series=true',
        'iarf-cal/v1/events/45?force=true',
    ]);
});
