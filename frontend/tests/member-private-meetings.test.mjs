import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The owner of a private meeting sees who was invited, edits it in the same form that creates one, and cancels
// it after a question. An edit sends only the fields that changed. The real modal runs over jsdom; the server's
// answers come from a stand-in for WordPress that records what it receives.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const MEETING = 'iarf/v1/members/me/personal-meetings/9';
const START = new Date(Date.now() + 30 * 24 * 60 * 60 * 1000).toISOString();
const PAST = new Date(Date.now() - 3 * 24 * 60 * 60 * 1000).toISOString();

let dom, app, root, container, createRoot, queryClient, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

function detail(overrides = {}) {
    return {
        id: 9,
        scope: 'personal',
        title: 'Budget review',
        description: '',
        agenda: 'Figures',
        status: 'scheduled',
        start_at: START,
        timezone: 'UTC',
        duration_minutes: 60,
        zoom_created: false,
        zoom_join_url: '',
        can_manage: true,
        participants: [
            { user_id: 12, name: 'Anna Example', status: 'invited' },
            { user_id: 13, name: 'Ben Example', status: 'accepted' },
        ],
        ...overrides,
    };
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    const body = config.data ? JSON.parse(config.data) : undefined;
    site.calls.push({ method, url, body });
    if (method === 'GET' && url === MEETING) return reply(config, 200, site.detail);
    if (method === 'PATCH' && url === MEETING)
        return reply(config, 200, { ...site.detail, ...body });
    if (method === 'PUT' && url === `${MEETING}/participants`)
        return reply(config, 200, site.detail);
    if (method === 'DELETE' && url === MEETING) return reply(config, 200, { deleted: true });
    return reply(config, 404, { code: 'rest_no_route', message: `Not in this test: ${url}` });
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
async function waitFor(check, ms = 6000) {
    const until = Date.now() + ms;
    while (Date.now() < until) {
        if (check()) return true;
        await act(async () => tick());
    }
    return check();
}
const bodyText = () => document.body.textContent || '';
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const methodCalls = (method) => site.calls.filter((call) => call.method === method);
// The question about cancelling is an alert dialog; the detail window itself is a dialog too.
const dialog = () => document.querySelector('[role="alertdialog"]');
const confirmButton = () => document.querySelector('[role="alertdialog"] button[type="submit"]');
const cancelButton = () =>
    [...(dialog()?.querySelectorAll('button') || [])].find(
        (button) => button.textContent.trim() === 'Cancel',
    );

// Sets a controlled field the way a person types into it, so the form sees the change.
function typeInto(element, value) {
    const proto = dom.window.HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value').set.call(element, value);
    element.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
}

async function openEdit() {
    assert.ok(await waitFor(() => !!buttonNamed('Edit')), 'the owner sees Edit');
    await act(async () => buttonNamed('Edit').click());
    assert.ok(
        await waitFor(() => bodyText().includes('Edit private meeting')),
        'the form is for editing',
    );
}

async function mount(onClose = () => {}) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () =>
        root.render(
            React.createElement(
                app.QueryClientProvider,
                { client: queryClient },
                React.createElement(app.FeedbackHost),
                React.createElement(app.PrivateMeetingDetailModal, { meetingId: 9, onClose }),
            ),
        ),
    );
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
    globalThis.cancelAnimationFrame = (id) => dom.window.cancelAnimationFrame(id);
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'HTMLTextAreaElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
    dom.window.Element.prototype.scrollTo ??= () => {};
    dom.window.Element.prototype.scrollIntoView ??= () => {};
    ({ createRoot } = require('react-dom/client'));
    window.IARF_Settings = {
        root: 'https://network.invalid/wp-json/',
        nonce: 'aaaaaaaaaa',
        user_id: 8,
        app_root: '/network',
    };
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
                export { PrivateMeetingDetailModal } from './features/directory/components/member-tabs/MemberMeetings.tsx';
                export { default as client } from './api/client.ts';
                export { default as FeedbackHost } from './shared/feedback/FeedbackHost.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'member-private-meetings-entry.ts',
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
});

after(async () => {
    await unmount();
    dom?.window.close();
});

test('the owner of a private meeting sees who was invited, with edit and cancel', async () => {
    site = { calls: [], detail: detail() };
    await mount();
    try {
        assert.ok(
            await waitFor(() => bodyText().includes('Anna Example')),
            'the invited people are listed',
        );
        assert.ok(bodyText().includes('Ben Example'));
        assert.ok(buttonNamed('Edit'), 'the owner can edit');
        assert.ok(buttonNamed('Cancel meeting'), 'the owner can cancel');
    } finally {
        await unmount();
    }
});

test('someone the meeting is shared with sees neither the invited people nor the owner buttons', async () => {
    site = { calls: [], detail: detail({ can_manage: false, participants: undefined }) };
    await mount();
    try {
        assert.ok(await waitFor(() => bodyText().includes('Budget review')));
        assert.ok(!bodyText().includes('Invited'), 'no invited list');
        assert.equal(buttonNamed('Cancel meeting'), undefined);
        assert.equal(buttonNamed('Edit'), undefined);
    } finally {
        await unmount();
    }
});

test('cancelling a private meeting asks first, says it cannot be undone and that invitees are not told', async () => {
    let closed = 0;
    site = { calls: [], detail: detail() };
    await mount(() => {
        closed += 1;
    });
    try {
        assert.ok(await waitFor(() => !!buttonNamed('Cancel meeting')));
        await act(async () => buttonNamed('Cancel meeting').click());
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes first');
        assert.ok(dialog().textContent.includes('cannot be undone'), 'the question says so');
        assert.ok(
            dialog().textContent.includes('The people invited are told in their notifications.'),
            'the question says the invitees are told in their notifications',
        );
        assert.equal(methodCalls('DELETE').length, 0, 'nothing is removed yet');
        await act(async () => cancelButton().click());
        assert.ok(await waitFor(() => !dialog()));
        assert.equal(methodCalls('DELETE').length, 0, 'cancelling the question removes nothing');

        await act(async () => buttonNamed('Cancel meeting').click());
        assert.ok(await waitFor(() => !!confirmButton()));
        await act(async () => confirmButton().click());
        assert.ok(
            await waitFor(() => methodCalls('DELETE').length === 1),
            'the meeting is removed',
        );
        assert.ok(await waitFor(() => closed === 1), 'the window closes');
    } finally {
        await unmount();
    }
});

test('editing a private meeting opens the form filled in, and sends only the field that changed', async () => {
    site = { calls: [], detail: detail() };
    await mount();
    try {
        await openEdit();
        assert.ok(
            await waitFor(() => !!buttonNamed('Save changes')),
            'the form offers to save the changes',
        );
        const titleInput = document.querySelector('form input');
        assert.equal(titleInput.value, 'Budget review', 'the title is filled in');
        assert.equal(
            titleInput.disabled,
            false,
            'a meeting without a generated call can change its title',
        );
        await act(async () => typeInto(titleInput, 'Budget review, April'));
        await act(async () => buttonNamed('Save changes').click());
        assert.ok(await waitFor(() => methodCalls('PATCH').length === 1), 'the change is saved');
        assert.deepEqual(
            methodCalls('PATCH')[0].body,
            { title: 'Budget review, April' },
            'only the changed field is sent',
        );
        assert.equal(methodCalls('PUT').length, 0, 'the invited people are not sent again');
    } finally {
        await unmount();
    }
});

test('a meeting with a generated video call keeps its title, agenda, schedule and length in the form', async () => {
    site = { calls: [], detail: detail({ zoom_created: true }) };
    await mount();
    try {
        await openEdit();
        assert.ok(
            await waitFor(() => bodyText().includes('cannot change here')),
            'the reason is given',
        );
        assert.equal(document.querySelector('form input').disabled, true, 'the title is locked');
        assert.equal(
            document.getElementById('private-meeting-timezone')?.disabled,
            true,
            'the time zone is locked with the schedule',
        );
        assert.equal(
            document.getElementById('private-meeting-join-url'),
            null,
            'the generated link is not offered for editing',
        );
    } finally {
        await unmount();
    }
});

test('a join link added by hand can be changed in the edit, and only the link is sent', async () => {
    site = { calls: [], detail: detail({ zoom_join_url: 'https://zoom.us/j/111' }) };
    await mount();
    try {
        await openEdit();
        const link = document.getElementById('private-meeting-join-url');
        assert.ok(link, 'the link can be edited');
        assert.equal(link.value, 'https://zoom.us/j/111', 'the stored link is filled in');
        assert.equal(
            document.querySelector('input[type="checkbox"]'),
            null,
            'the generate option is for new meetings only',
        );
        await act(async () => typeInto(link, 'https://zoom.us/j/222'));
        await act(async () => buttonNamed('Save changes').click());
        assert.ok(await waitFor(() => methodCalls('PATCH').length === 1), 'the link is saved');
        assert.deepEqual(
            methodCalls('PATCH')[0].body,
            { zoom_join_url: 'https://zoom.us/j/222' },
            'only the link is sent',
        );
    } finally {
        await unmount();
    }
});

test('a meeting whose time has passed can still have its title changed', async () => {
    site = { calls: [], detail: detail({ start_at: PAST, status: 'past' }) };
    await mount();
    try {
        await openEdit();
        const titleInput = document.querySelector('form input');
        await act(async () => typeInto(titleInput, 'Budget review, April'));
        await act(async () => buttonNamed('Save changes').click());
        assert.ok(await waitFor(() => methodCalls('PATCH').length === 1), 'the title is saved');
        assert.deepEqual(methodCalls('PATCH')[0].body, { title: 'Budget review, April' });
        assert.ok(
            !bodyText().includes('Choose a future date and time.'),
            'a time that stays put is not checked',
        );
    } finally {
        await unmount();
    }
});

test('closing an edit that changed nothing asks nothing and returns to the meeting', async () => {
    site = { calls: [], detail: detail() };
    await mount();
    try {
        await openEdit();
        await act(async () =>
            document.querySelector('button[aria-label="Close private meeting dialog"]').click(),
        );
        assert.ok(await waitFor(() => !!buttonNamed('Edit')), 'back at the meeting');
        assert.equal(dialog(), null, 'no question about discarding');
        assert.equal(methodCalls('PATCH').length, 0, 'nothing is saved');
    } finally {
        await unmount();
    }
});
