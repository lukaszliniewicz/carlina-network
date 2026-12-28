import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The participants tab of a meeting. Until the list has arrived it neither says that nobody is
// invited nor offers to replace the list, and a failed load says so and can be retried.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const PARTICIPANTS = 'iarf/v1/groups/7/meetings/5/participants';
const group = { id: 7, name: 'Board', slug: 'board', can_manage: true };
const meeting = {
    id: 5,
    group_id: 7,
    title: 'Board meeting',
    status: 'scheduled',
    start_at: '2026-10-10 12:00:00',
    timezone: 'UTC',
    duration_minutes: 60,
    type_id: null,
    artifacts: [],
    notification_audience: 'selected',
    scheduling_poll_id: null,
    calendar_category_id: null,
};
const ana = { user_id: 3, name: 'Ana Ruiz', mention_name: 'ana', avatar_urls: {} };

let dom, app, root, container, createRoot, queryClient, site, writes;
// Ends the response the server is holding back, so that no request outlives its test.
let release = null;
const freeHeldResponse = () => {
    release?.();
    release = null;
};

// What the server answers for the participants of the meeting, set by each test.
function reset() {
    site = { read: 'ok', list: [ana] };
    writes = [];
}

function respond(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    if (config.url !== PARTICIPANTS) return respond(config, 404, { code: 'rest_no_route' });
    if (method === 'PUT') {
        const body = JSON.parse(config.data);
        writes.push(body);
        site.list = body.user_ids.map((id) => ({ ...ana, user_id: id }));
        return respond(config, 200, site.list);
    }
    if (site.read === 'pending') {
        await new Promise((resolve) => {
            release = resolve;
        });
    }
    if (site.read === 'fail') return respond(config, 500, { message: 'Temporary failure' });
    return respond(config, 200, site.list);
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
const panel = () => document.querySelector('[role="tabpanel"]');
const text = () => panel()?.textContent ?? '';
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function press(name) {
    await act(async () => {
        buttonNamed(name).click();
    });
    await tick();
}

async function show() {
    await act(async () => {
        root.render(
            React.createElement(
                app.QueryClientProvider,
                { client: queryClient },
                React.createElement(app.MeetingDetailModal, {
                    group,
                    meeting,
                    displayTimezone: 'UTC',
                    isLoading: false,
                    canManage: true,
                    canViewParticipants: true,
                    types: [],
                    initialTab: 'participants',
                    onClose() {},
                    onDelete() {},
                }),
            ),
        );
    });
    await tick();
}

async function settle() {
    await act(async () => {
        freeHeldResponse();
    });
    await tick();
    await tick();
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
    // The modal brings its active tab into view; JSDOM has no layout to scroll.
    dom.window.Element.prototype.scrollIntoView = () => {};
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
            __: (value) => value,
            _x: (value) => value,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (value, ...values) => value.replace(/%[sd]/, String(values[0])),
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { MeetingDetailModal } from './features/groups/components/meetings/MeetingDetailModal.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-participants-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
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
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

beforeEach(async () => {
    freeHeldResponse();
    reset();
    queryClient?.clear();
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(null));
});

after(async () => {
    freeHeldResponse();
    await act(async () => root.unmount());
    queryClient?.clear();
    await tick();
    dom.window.close();
    globalThis.setTimeout = nodeSetTimeout;
});

test('while the participants are on their way, the tab says so and offers no replacement', async () => {
    site.read = 'pending';
    await show();
    assert.match(text(), /Loading…/);
    assert.doesNotMatch(text(), /No meeting-specific participants have been invited/);
    assert.equal(buttonNamed('Manage participants'), undefined);

    site.read = 'ok';
    await act(async () => freeHeldResponse());
    await settle();
    assert.match(text(), /Ana Ruiz/);
    assert.ok(buttonNamed('Manage participants'), 'the list can be managed once it has arrived');
});

test('a list that fails to load says so, offers Try again, and never shows an empty list', async () => {
    site.read = 'fail';
    await show();
    assert.match(text(), /The participants could not be loaded\./);
    assert.doesNotMatch(text(), /No meeting-specific participants have been invited/);
    assert.equal(buttonNamed('Manage participants'), undefined);

    site.read = 'ok';
    await press('Try again');
    assert.match(text(), /Ana Ruiz/);
    assert.ok(buttonNamed('Manage participants'));
});

test('saving the editor sends the list that was loaded', async () => {
    await show();
    await press('Manage participants');
    await press('Save participants');
    assert.deepEqual(writes, [{ user_ids: [3], notification_audience: 'selected' }]);
});

test('a refresh that fails keeps the list on screen', async () => {
    await show();
    assert.match(text(), /Ana Ruiz/);
    site.read = 'fail';
    await act(async () => {
        await queryClient.invalidateQueries({ queryKey: ['meeting-participants'] });
    });
    await tick();
    assert.match(text(), /Ana Ruiz/);
    assert.doesNotMatch(text(), /could not be loaded/);
});
