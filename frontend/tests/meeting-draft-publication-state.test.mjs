import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The publication panel of a meeting draft: a draft that was never published says so and keeps the
// editor, and a retry of an interrupted publication follows its progress to the end. The real
// workspace, hook and API client run against a stand-in for WordPress that answers as the server does.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const BASE = 'iarf/v1/groups/7/meeting-drafts';
const group = { id: 7, name: 'Board', slug: 'board' };

let dom, app, root, container, queryClient, createRoot, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

function resource(state, payload) {
    return {
        id: 5,
        draft_id: 5,
        group_id: 7,
        revision: site.revision,
        state,
        payload,
        publication_operation_id: state === 'draft' ? null : 9,
        published_meeting_id: null,
        updated_at: '2026-12-25 09:00:00',
        updated_by: 8,
    };
}

function receipt(state, extra = {}) {
    return {
        draft_id: 5,
        revision: 1,
        operation_id: 9,
        state,
        meeting_id: null,
        recommended_action: 'retry',
        errors: [],
        warnings: [],
        ...extra,
    };
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    const body = config.data ? JSON.parse(config.data) : undefined;
    site.calls.push(`${method} ${url}`);
    if (method === 'GET' && url === `${BASE}/5`)
        return reply(config, 200, resource(site.state, site.payload));
    if (method === 'PATCH' && url === `${BASE}/5`) {
        if (site.refuseSave) {
            return reply(config, 500, { code: 'rest_error', message: 'The server is busy.' });
        }
        const { expected_revision: _revision, ...payload } = body;
        site.revision += 1;
        site.payload = payload;
        return reply(config, 200, resource(site.state, payload));
    }
    if (method === 'GET' && url === `${BASE}/5/publication`) {
        const next = site.receipts.length > 1 ? site.receipts.shift() : site.receipts[0];
        return reply(config, 200, next);
    }
    if (method === 'POST' && url === `${BASE}/5/publication/retry`) {
        site.receipts = site.afterRetry;
        return reply(config, 200, site.retryAnswer);
    }
    if (method === 'POST' && url === `${BASE}/5/publication-preview`) {
        return reply(config, 200, site.previewAnswer);
    }
    if (method === 'POST' && url === `${BASE}/5/publication/resolve`) {
        site.resolved.push(body.action);
        if (body.action === 'abandon') {
            site.state = 'draft';
            site.receipts = site.afterAbandon;
        } else {
            site.receipts = site.afterResume;
        }
        return reply(config, 200, site.receipts[0]);
    }
    return reply(config, 404, {
        code: 'rest_no_route',
        message: `Not in this test: ${method} ${url}`,
    });
}

const socketStub = {
    name: 'socket-stub',
    setup(build) {
        build.onResolve({ filter: /^socket\.io-client$/ }, () => ({
            path: 'socket.io-client',
            namespace: 'socket-stub',
        }));
        build.onLoad({ filter: /.*/, namespace: 'socket-stub' }, () => ({
            contents:
                'export function io() { throw new Error("No realtime socket in this test."); }',
            loader: 'js',
        }));
    },
};

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));

// Waits for the page to show the thing, or gives up after the time, so a failure names what was missing.
async function waitFor(check, ms = 6000) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        if (check()) return true;
        await act(async () => tick());
    }
    return check();
}

const bodyText = () => document.body.textContent || '';
const titleField = () =>
    [...document.querySelectorAll('label')]
        .find((element) => element.textContent.includes('Meeting title'))
        ?.querySelector('input') ?? null;
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function press(name) {
    await waitFor(() => !!buttonNamed(name) && !buttonNamed(name).disabled);
    await act(async () => {
        buttonNamed(name).click();
    });
}

async function typeTitle(value) {
    const input = titleField();
    const setValue = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(async () => {
        setValue.call(input, value);
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
}

function Host({ draftId }) {
    return React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MeetingDraftWorkspace, {
            group,
            types: [],
            draftId,
            onClose: () => {},
        }),
        React.createElement(app.FeedbackHost),
    );
}

async function mount(draftId) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(React.createElement(Host, { draftId })));
    await waitFor(() => !!titleField());
}

async function inDraft(check, draftId = 5) {
    await mount(draftId);
    try {
        await check();
    } finally {
        await unmount();
    }
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;
before(async () => {
    globalThis.setTimeout = (callback, delay, ...args) => {
        const timer = nodeSetTimeout(callback, delay, ...args);
        if (delay > 60000) timer.unref?.();
        return timer;
    };
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://network.invalid/network/',
        pretendToBeVisual: true,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.requestAnimationFrame = (callback) => dom.window.requestAnimationFrame(callback);
    globalThis.DOMParser = dom.window.DOMParser;
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'HTMLSelectElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    window.IARF_Settings = { root: ROOT, nonce: 'aaaaaaaaaa', user_id: 8 };
    window.wp = {
        i18n: {
            __: (text) => text,
            _x: (text) => text,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (text, ...values) => text.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingDraftWorkspace } from './features/groups/components/meetings/drafts/MeetingDraftWorkspace.tsx';
                export { emptyMeetingEditor } from './features/groups/components/meetings/drafts/meetingDraftValues.ts';
                export { default as client } from './api/client.ts';
                export { default as FeedbackHost } from './shared/feedback/FeedbackHost.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-publication-state-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        plugins: [socketStub],
        external: ['react', 'react-dom', 'axios'],
        alias: { '@': path.join(frontend, 'src') },
        loader: { '.css': 'empty' },
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    app = module.exports;
    app.client.defaults.adapter = adapter;
});

after(async () => {
    await unmount();
    dom?.window.close();
});

function savedDraft(state, title) {
    const payload = { ...app.emptyMeetingEditor(), title };
    return {
        state,
        payload,
        revision: 1,
        calls: [],
        refuseSave: false,
        receipts: [receipt('draft')],
        afterRetry: [],
        retryAnswer: null,
        resolved: [],
        afterResume: [],
        afterAbandon: [],
    };
}

const confirmButton = () =>
    document.querySelector(
        '[role="dialog"] button[type="submit"], [role="alertdialog"] button[type="submit"]',
    );
const clickConfirm = () => act(async () => confirmButton().click());

test('checking the publication of a draft never published keeps the editor', async () => {
    site = savedDraft('draft', 'Board planning');
    site.refuseSave = true;
    await inDraft(async () => {
        await typeTitle('Board planning, June');
        await press('Save draft');
        await waitFor(() => bodyText().includes('Check publication status'));
        await press('Check publication status');
        await waitFor(() => site.calls.some((call) => call.endsWith('/5/publication')));
        await tick();
        assert.ok(site.calls.some((call) => call.endsWith('/5/publication')));
        assert.ok(titleField(), 'the title field stays on the page');
        assert.ok(bodyText().includes('Not published yet'), 'the draft says it is not published');
        assert.ok(!bodyText().includes('Publishing meeting'), 'no publishing panel for a draft');
    });
});

test('a retry that answers with the old state still follows the publication to its end', async () => {
    site = savedDraft('publishing', 'Board planning');
    site.receipts = [
        receipt('needs_attention', {
            errors: [{ code: 'drive_failed', message: 'The Drive folder could not be created.' }],
        }),
    ];
    site.retryAnswer = receipt('needs_attention', {
        errors: [{ code: 'drive_failed', message: 'The Drive folder could not be created.' }],
    });
    site.afterRetry = [receipt('completed', { meeting_id: 77 })];
    await inDraft(async () => {
        assert.ok(
            await waitFor(() => bodyText().includes('Publication needs attention')),
            'the interrupted publication is shown',
        );
        await press('Retry publication');
        assert.ok(
            await waitFor(() => bodyText().includes('Meeting published'), 8000),
            'the publication is followed after the retry and its result is shown',
        );
        assert.ok(site.calls.filter((call) => call.endsWith('/5/publication')).length >= 2);
    });
});

test('an interrupted publication says what was done, and trying again asks first', async () => {
    site = savedDraft('publishing', 'Board planning');
    site.receipts = [
        receipt('needs_attention', {
            recommended_action: 'reconcile',
            can_resolve: true,
            steps: [
                { key: 'drive_folder', state: 'done' },
                { key: 'zoom', state: 'started' },
                { key: 'activity', state: 'waiting' },
            ],
        }),
    ];
    site.afterResume = [receipt('completed', { meeting_id: 77 })];
    await inDraft(async () => {
        assert.ok(await waitFor(() => bodyText().includes('Publication needs attention')));
        assert.ok(bodyText().includes('Folder for the documents: done.'));
        assert.ok(
            bodyText().includes('Zoom meeting: started, but it is not known whether it finished.'),
        );
        assert.ok(bodyText().includes('Post in the group: not started.'));
        await press('Try again from here');
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes before the step runs');
        assert.deepEqual(site.resolved, [], 'nothing is sent before the answer');
        await clickConfirm();
        assert.ok(
            await waitFor(() => bodyText().includes('Meeting published'), 8000),
            'the publication goes on and its result is shown',
        );
        assert.deepEqual(site.resolved, ['resume']);
    });
});

test('stopping an interrupted publication asks first, then returns the draft with what stayed', async () => {
    site = savedDraft('publishing', 'Board planning');
    site.receipts = [
        receipt('needs_attention', {
            recommended_action: 'reconcile',
            can_resolve: true,
            steps: [
                { key: 'drive_folder', state: 'done' },
                { key: 'activity', state: 'started' },
            ],
        }),
    ];
    site.afterAbandon = [
        receipt('abandoned', {
            warnings: [
                { code: 'drive_folder_kept', message: 'The Google Drive folder stays in Drive.' },
            ],
        }),
    ];
    await inDraft(async () => {
        assert.ok(await waitFor(() => bodyText().includes('Publication needs attention')));
        await press('Stop and go back to the draft');
        assert.ok(
            await waitFor(() => !!confirmButton()),
            'a question comes before anything is stopped',
        );
        assert.ok(
            confirmButton()
                .closest('[role="dialog"], [role="alertdialog"]')
                .textContent.includes('These stay where they are: Folder for the documents.'),
            'the question names what stays behind',
        );
        assert.deepEqual(site.resolved, [], 'nothing is sent before the answer');
        await clickConfirm();
        assert.ok(await waitFor(() => !!titleField(), 8000), 'the editor comes back');
        assert.deepEqual(site.resolved, ['abandon']);
        assert.ok(bodyText().includes('Not published yet.'));
        assert.ok(bodyText().includes('The Google Drive folder stays in Drive.'));
        assert.equal(
            titleField().closest('fieldset')?.disabled ?? false,
            false,
            'the draft can be edited again',
        );
    });
});

test('the steps name what the server did, leave out the parts that are not listed, and an abandoned draft can be edited', async () => {
    site = savedDraft('publishing', 'Board planning');
    site.receipts = [
        receipt('needs_attention', {
            recommended_action: 'reconcile',
            can_resolve: true,
            steps: [
                { key: 'zoom', state: 'done' },
                { key: 'drive_hierarchy_1', state: 'done' },
                { key: 'changed', state: 'waiting' },
                { key: 'artifact_0', state: 'waiting' },
                { key: 'artifact_1', state: 'started' },
                { key: 'something_new', state: 'waiting' },
            ],
        }),
    ];
    site.afterAbandon = [
        receipt('abandoned', {
            warnings: [
                {
                    code: 'notifications_kept',
                    message: 'Any e-mail already sent about this meeting stays sent.',
                },
            ],
        }),
    ];
    await inDraft(async () => {
        assert.ok(await waitFor(() => bodyText().includes('Publication needs attention')));
        assert.ok(bodyText().includes('Zoom meeting: done.'));
        assert.ok(bodyText().includes('Document 1: not started.'));
        assert.ok(
            bodyText().includes('Document 2: started, but it is not known whether it finished.'),
        );
        assert.ok(bodyText().includes('Another step: not started.'));
        assert.ok(!bodyText().includes('Reminders'), 'the reminders step is not listed');
        assert.ok(!bodyText().includes('drive_hierarchy'), 'the folder path step is not listed');
        await press('Stop and go back to the draft');
        assert.ok(await waitFor(() => !!confirmButton()));
        await clickConfirm();
        assert.ok(await waitFor(() => !!titleField(), 8000), 'the editor comes back');
        assert.ok(
            await waitFor(() =>
                bodyText().includes('Any e-mail already sent about this meeting stays sent.'),
            ),
            'the warning stays on the page',
        );
        assert.ok(bodyText().includes('Not published yet.'));
        assert.equal(
            titleField().closest('fieldset')?.disabled ?? false,
            false,
            'the draft can be edited again',
        );
    });
});

test('a blocker in the review leads back to its field, which takes the focus', async () => {
    site = savedDraft('draft', '');
    site.previewAnswer = {
        draft_id: 5,
        revision: 1,
        preview_hash: 'hash-1',
        ready: false,
        errors: [],
        blockers: [
            { code: 'title_required', field: 'title', message: 'Give the meeting a title.' },
        ],
        warnings: [],
        effects: { activity: false, notifications: false, storage: 'gdrive', calendar: false },
        effective_payload: { ...app.emptyMeetingEditor(), title: '' },
    };
    await inDraft(async () => {
        await press('Review and publish');
        assert.ok(
            await waitFor(() => bodyText().includes('Give the meeting a title.')),
            'the blocker is shown in the review',
        );
        const blocker = [...document.querySelectorAll('button')].find(
            (button) => button.textContent.trim() === 'Give the meeting a title.',
        );
        assert.ok(blocker, 'the blocker is a button');
        await act(async () => blocker.click());
        assert.ok(await waitFor(() => !!titleField(), 8000), 'the editor comes back');
        assert.ok(
            await waitFor(() => document.activeElement === titleField(), 3000),
            'the field the blocker names has the focus',
        );
    });
});

test('a published meeting lists the warnings its publication left', async () => {
    site = savedDraft('publishing', 'Board planning');
    site.receipts = [
        receipt('completed', {
            meeting_id: 77,
            warnings: [
                { code: 'calendar_warning', message: 'The calendar entry could not be created.' },
                'A plain warning.',
            ],
        }),
    ];
    await inDraft(async () => {
        assert.ok(
            await waitFor(() => bodyText().includes('Meeting published'), 8000),
            'the publication is shown as published',
        );
        assert.ok(bodyText().includes('The calendar entry could not be created.'));
        assert.ok(bodyText().includes('A plain warning.'));
    });
});
