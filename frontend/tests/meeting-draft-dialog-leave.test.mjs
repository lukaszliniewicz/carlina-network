import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// Loaded in `before`, once the window exists: React decides its input handling when it is first read.
let createRoot;

// The meeting draft dialog asks one question for its close button, a Back and a link. On a phone the
// Back closes the dialog rather than the page behind it. The real dialog runs over jsdom, with a
// stand-in for WordPress that answers the draft requests.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const group = { id: 7, name: 'Board', slug: 'board' };
let dom, app, root, container, queryClient, saves, closes;
// The create request waits here while a test holds the save; the test can also close the dialog itself.
let holdCreate = null;
let setHostOpen = () => {};

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    if (method === 'POST' && url === 'iarf/v1/groups/7/meeting-drafts') {
        const body = JSON.parse(config.data);
        if (holdCreate) await holdCreate;
        saves.push(body);
        return respond(config, 200, {
            id: 5,
            draft_id: 5,
            group_id: 7,
            revision: 1,
            state: 'draft',
            payload: body,
            publication_operation_id: null,
            published_meeting_id: null,
            updated_at: '2026-12-25 09:00:00',
            updated_by: 8,
        });
    }
    return respond(config, 404, { code: 'rest_no_route', message: 'Not in this test' });
}

// The dialog's app shell imports the realtime socket; the dialog never mounts it, and an open socket
// would keep this process alive.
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
// Resolves with the sentinel if the promise is still pending after the time given.
const within = (promise, ms) =>
    Promise.race([
        promise,
        new Promise((resolve) => setTimeout(() => resolve('still waiting'), ms)),
    ]);
const titleField = () =>
    [...document.querySelectorAll('label')]
        .find((element) => element.textContent.includes('Meeting title'))
        ?.querySelector('input') ?? null;
const prompt = () => document.querySelector('[role="alertdialog"]');
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

// Clicks run inside `act`; the questions they open and the Back events settle on timers, because a
// question waits on a promise that only resolves once the page has answered it.
async function press(name) {
    await act(async () => {
        buttonNamed(name).click();
    });
    await tick();
}

async function back() {
    window.history.back();
    await tick();
}

async function typeTitle(value) {
    const label = [...document.querySelectorAll('label')].find((element) =>
        element.textContent.includes('Meeting title'),
    );
    const input = label.querySelector('input');
    const setValue = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(async () => {
        setValue.call(input, value);
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
}

// Like the manager that opens it: the dialog is taken out of the page when it reports a close.
function DialogHost() {
    const [open, setOpen] = React.useState(true);
    setHostOpen = setOpen;
    if (!open) return null;
    const onClose = () => {
        closes.push('close');
        setOpen(false);
    };
    return React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MeetingDraftWorkspace, { group, types: [], onClose }),
    );
}

async function mountDialog() {
    closes = [];
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(React.createElement(DialogHost)));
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
                export { confirmLeaving } from './shared/unsaved/unsavedWork.ts';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            export { installUnsavedWorkGuard } from './shared/unsaved/unsavedWork.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-draft-dialog-entry.ts',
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
    // As in the app's entry point: one guard for the page, installed before anything renders.
    app.installUnsavedWorkGuard();
});

beforeEach(async () => {
    if (root) await act(async () => root.unmount());
    root = undefined;
    container?.remove();
    queryClient?.clear();
    saves = [];
    // The dialog's own history entry is taken away by each test that opens it.
    window.history.replaceState(null, '');
});

after(async () => {
    globalThis.setTimeout = nodeSetTimeout;
    if (root) await act(async () => root.unmount());
    queryClient?.clear();
    // Work scheduled by the last test may still read the window; it ends before the window closes.
    await tick();
    dom.window.close();
});

test('a Back with unsaved text asks the same question, and staying keeps the dialog open', async () => {
    await mountDialog();
    await typeTitle('Board agenda');
    await back();
    assert.ok(prompt(), 'the dialog asks before it closes');
    assert.deepEqual(closes, []);

    await press('Keep editing');
    assert.equal(prompt(), null);
    assert.deepEqual(closes, []);

    await back();
    assert.ok(prompt(), 'a further Back asks again: the dialog holds its place in history');
    await press('Discard changes');
    assert.deepEqual(closes, ['close']);
});

test('closing the page asks the browser to confirm only while the draft holds unsaved text', async () => {
    await mountDialog();
    const closingPage = () => {
        const event = new window.Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);
        return event.defaultPrevented;
    };
    assert.equal(closingPage(), false, 'a clean draft does not hold the page');
    await typeTitle('Board agenda');
    assert.equal(closingPage(), true, 'typed text holds the page');
});

test('a Back closes the dialog at once when nothing is unsaved', async () => {
    await mountDialog();
    await back();
    assert.equal(prompt(), null);
    assert.deepEqual(closes, ['close']);
});

test('the close button asks with changes, and a close leaves no extra Back behind', async () => {
    await mountDialog();
    await typeTitle('Board agenda');
    await act(async () =>
        document.querySelector('button[aria-label="Close meeting draft"]').click(),
    );
    await tick();
    assert.ok(prompt());
    await press('Discard changes');
    assert.deepEqual(closes, ['close']);
    assert.equal(
        window.history.state?.iarfMeetingDraftDialog,
        undefined,
        'the dialog took its history entry away',
    );
    assert.equal(prompt(), null, 'the Back that takes the entry away asks nothing');
});

test('save and close saves the draft and then leaves', async () => {
    await mountDialog();
    await typeTitle('Board agenda');
    await act(async () =>
        document.querySelector('button[aria-label="Close meeting draft"]').click(),
    );
    await tick();
    await press('Save and close');
    assert.equal(saves.length, 1);
    assert.equal(saves[0].title, 'Board agenda');
    assert.deepEqual(closes, ['close']);
});

test('a question still open when its dialog closes is answered, and a later question still comes up', async () => {
    await mountDialog();
    await typeTitle('Spring meeting');
    let pending;
    await act(async () => {
        pending = app.confirmLeaving();
    });
    await tick();
    assert.equal(Boolean(prompt()), true, 'the dialog asks its question');

    // The dialog is taken out of the page while its question is open.
    await act(async () => {
        setHostOpen(false);
    });
    await tick();
    assert.equal(await within(pending, 1000), false, 'the open question is answered no');

    // A question from another dialog still comes up, so the shared question is free again.
    await mountDialog();
    await typeTitle('Autumn meeting');
    let later;
    await act(async () => {
        later = app.confirmLeaving();
    });
    await tick();
    assert.equal(Boolean(prompt()), true, 'a later question comes up');
    await press('Keep editing');
    assert.equal(await within(later, 1000), false, 'staying answers no');
});

test('a draft cannot be edited while its save is held, and the saved draft is what was typed', async () => {
    await mountDialog();
    await typeTitle('Spring meeting');
    let release;
    holdCreate = new Promise((resolve) => {
        release = resolve;
    });
    try {
        await press('Save draft');
        // The fields sit in a fieldset that is disabled while the draft is busy; the post text is inert.
        assert.equal(
            titleField().matches(':disabled'),
            true,
            'the title cannot be typed into while saving',
        );
        assert.equal(
            document.querySelectorAll('[inert]').length > 0,
            true,
            'the post text is inert while saving',
        );
    } finally {
        holdCreate = null;
        await act(async () => {
            release();
            await tick();
        });
    }
    await tick();
    assert.equal(saves.at(-1).title, 'Spring meeting', 'the save sent the title as typed');
    assert.equal(titleField().value, 'Spring meeting', 'the draft shows what was saved');
    assert.equal(
        titleField().matches(':disabled'),
        false,
        'the title is editable again once the save returns',
    );
});

test('Escape in the participant picker closes only the picker, and the draft stays open', async () => {
    await mountDialog();
    await press('Add participants');
    const picker = () => document.querySelector('[aria-label="Choose meeting participants"]');
    assert.ok(picker(), 'the picker opens');
    await act(async () => {
        (document.activeElement ?? picker()).dispatchEvent(
            new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        );
    });
    await tick();
    assert.equal(picker(), null, 'Escape closes the picker');
    assert.deepEqual(closes, [], 'the draft is still open');
    assert.equal(prompt(), null, 'no question about leaving comes up');
});

test('Escape in the participant picker raises no leave question for a draft with unsaved text', async () => {
    await mountDialog();
    await typeTitle('Board agenda');
    await press('Add participants');
    const picker = () => document.querySelector('[aria-label="Choose meeting participants"]');
    assert.ok(picker(), 'the picker opens');
    await act(async () => {
        (document.activeElement ?? picker()).dispatchEvent(
            new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        );
    });
    await tick();
    assert.equal(picker(), null, 'Escape closes the picker');
    assert.equal(prompt(), null, 'no question about leaving comes up underneath');
    assert.deepEqual(closes, [], 'the draft is still open');
});
