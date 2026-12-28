import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The settings of a meeting ask before they mail people again or make the meeting public, and a document
// says when its uploaded file is erased. The real panel and document row run over jsdom with stand-ins for
// the mutations, which record what would be sent.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const group = { id: 7, name: 'Board', slug: 'board', user_status: { is_admin: true } };

let dom, app, root, container, createRoot, queryClient;

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
async function waitFor(check, ms = 4000) {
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
const dialog = () => document.querySelector('[role="dialog"], [role="alertdialog"]');
const confirmButton = () =>
    document.querySelector(
        '[role="dialog"] button[type="submit"], [role="alertdialog"] button[type="submit"]',
    );
const cancelButton = () =>
    [...(dialog()?.querySelectorAll('button') || [])].find(
        (button) => button.textContent.trim() === 'Cancel',
    );

function commands(calls) {
    const recorder = (kind) => ({
        isPending: false,
        mutate: (payload) => calls.push({ kind, payload }),
    });
    return {
        publishMutation: recorder('publish'),
        syncMutation: recorder('sync'),
        unpublishMutation: recorder('unpublish'),
        republishMutation: recorder('republish'),
    };
}

function meeting(overrides = {}) {
    return {
        id: 9,
        group_id: 7,
        title: 'Budget review',
        status: 'scheduled',
        start_at: '2027-03-10T14:00:00.000Z',
        timezone: 'UTC',
        duration_minutes: 60,
        share_zoom_with_calendar: true,
        notification_audience: 'group',
        storage_provider: 'local',
        zoom_created: false,
        artifacts: [],
        ...overrides,
    };
}

async function render(element) {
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
                element,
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

function settingsPanel(calls, overrides) {
    return React.createElement(app.MeetingSettingsPanel, {
        meeting: meeting(overrides),
        calendarCategories: [{ id: 3, name: 'Events' }],
        commands: commands(calls),
        publishCategoryId: '3',
        setPublishCategoryOverride: () => {},
        republishSubject: '',
        setRepublishSubject: () => {},
        onDelete: () => {},
    });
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
                export { MeetingSettingsPanel } from './features/groups/components/meetings/MeetingSettingsPanel.tsx';
                export { ArtifactRow } from './features/groups/components/meetings/MeetingArtifacts.tsx';
                export { default as FeedbackHost } from './shared/feedback/FeedbackHost.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-settings-confirm-entry.ts',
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
});

after(async () => {
    await unmount();
    dom?.window.close();
});

test('republishing and emailing asks first, and the key is made for the send that is confirmed', async () => {
    const calls = [];
    await render(settingsPanel(calls, { notification_audience: 'group' }));
    try {
        await act(async () => buttonNamed('Republish and email').click());
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes first');
        assert.ok(dialog().textContent.includes('Everyone in the group is emailed again.'));
        assert.equal(calls.length, 0, 'nothing is sent before the answer');
        await act(async () => cancelButton().click());
        assert.ok(await waitFor(() => !dialog()), 'the question closes');
        assert.equal(calls.length, 0, 'cancelling sends nothing');

        await act(async () => buttonNamed('Republish and email').click());
        assert.ok(await waitFor(() => !!confirmButton()));
        await act(async () => confirmButton().click());
        assert.equal(calls.length, 1, 'the confirmed send is made once');
        assert.equal(calls[0].payload.send_email_notifications, true);
        assert.match(
            calls[0].payload.notification_occurrence_key,
            /^[A-Za-z0-9_-]{16,128}$/,
            'the send carries a key the server accepts',
        );
    } finally {
        await unmount();
    }
});

test('publishing publicly asks first and says that the Zoom call link goes with it', async () => {
    const calls = [];
    await render(settingsPanel(calls, { share_zoom_with_calendar: true }));
    try {
        await act(async () => buttonNamed('Publish publicly').click());
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes first');
        assert.ok(dialog().textContent.includes('with its Zoom call link'));
        assert.equal(calls.length, 0, 'nothing becomes public before the answer');
        await act(async () => confirmButton().click());
        assert.equal(calls.length, 1);
        assert.equal(calls[0].payload.calendar_audience, 'public');
    } finally {
        await unmount();
    }
});

test('deleting a document says when its uploaded file is erased, and that a Drive file stays where it is', async () => {
    const artifact = (provider) => ({
        id: 4,
        kind: 'agenda',
        title: 'Agenda for March',
        provider,
        shared_with_calendar: false,
        url: 'https://network.invalid/agenda',
        download_url: 'https://network.invalid/agenda.pdf',
    });
    const row = (provider) =>
        React.createElement(app.ArtifactRow, {
            group,
            meeting: meeting({ artifacts: [artifact(provider)] }),
            artifact: artifact(provider),
            manageMode: true,
        });

    await render(row('local'));
    try {
        await act(async () => buttonNamed('Delete').click());
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes first');
        assert.ok(dialog().textContent.includes('erased at once and cannot be recovered'));
        await act(async () => cancelButton().click());
        assert.ok(await waitFor(() => !dialog()));
    } finally {
        await unmount();
    }

    await render(row('gdrive'));
    try {
        await act(async () => buttonNamed('Delete').click());
        assert.ok(await waitFor(() => !!confirmButton()), 'a question comes first');
        assert.ok(dialog().textContent.includes('stays where it is'));
        assert.ok(!dialog().textContent.includes('erased'));
        await act(async () => cancelButton().click());
    } finally {
        await unmount();
    }
});
