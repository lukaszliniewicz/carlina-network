import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A meeting saved while its calendar entry could not follow says so, and offers to sync the entry. The real
// command hook runs over jsdom; the server's answers come from a stand-in for WordPress.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const MEETING = 'iarf/v1/groups/7/meetings/9';
const WARNING = 'The calendar entry could not be changed.';

let dom, app, root, container, createRoot, queryClient, site;

function reply(config, status, data) {
    const response = { data, status, statusText: '', headers: {}, config, request: {} };
    if (status >= 400) throw new AxiosError('refused', 'ERR_BAD_REQUEST', config, {}, response);
    return response;
}

async function adapter(config) {
    const method = String(config.method || 'get').toUpperCase();
    const url = String(config.url || '');
    site.calls.push(`${method} ${url}`);
    if (method === 'PUT' && url === MEETING) return reply(config, 200, site.updateAnswer);
    if (url === `${MEETING}/artifacts/4`) return reply(config, 200, site.documentAnswer);
    if (method === 'PUT' && url === `${MEETING}/calendar`)
        return reply(config, 200, { id: 9, group_id: 7 });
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

function Probe() {
    const commands = app.useMeetingWorkspaceCommands(7, 9, () => {});
    return React.createElement(
        'button',
        {
            type: 'button',
            onClick: () => commands.updateMutation.mutate({ title: 'Budget review' }),
        },
        'Save meeting',
    );
}

const DOCUMENT = {
    id: 4,
    title: 'Agenda',
    kind: 'agenda',
    provider: 'url',
    url: 'https://example.invalid/agenda',
    shared_with_calendar: true,
};

function DocumentRow() {
    return React.createElement(app.ArtifactRow, {
        group: { id: 7 },
        meeting: { id: 9 },
        artifact: DOCUMENT,
        manageMode: true,
    });
}

async function mount(Content = Probe) {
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
                React.createElement(Content),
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
                export { useMeetingWorkspaceCommands } from './features/groups/components/meetings/useMeetingWorkspaceCommands.ts';
                export { ArtifactRow } from './features/groups/components/meetings/MeetingArtifacts.tsx';
                export { default as FeedbackHost } from './shared/feedback/FeedbackHost.tsx';
                export { default as client } from './api/client.ts';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-calendar-warning-entry.ts',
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

test('a meeting saved while its calendar entry could not follow says so, and offers to sync it', async () => {
    site = {
        calls: [],
        updateAnswer: { id: 9, group_id: 7, title: 'Budget review', calendar_warning: WARNING },
    };
    await mount();
    try {
        await act(async () => buttonNamed('Save meeting').click());
        assert.ok(
            await waitFor(() =>
                bodyText().includes('Meeting updated, but the calendar entry was not'),
            ),
            'the saved meeting says that the calendar entry was not updated',
        );
        assert.ok(bodyText().includes(WARNING), 'the reason is shown');
        await act(async () => buttonNamed('Sync the calendar').click());
        assert.ok(
            await waitFor(() => site.calls.includes(`PUT ${MEETING}/calendar`)),
            'syncing the calendar sends the sync',
        );
        assert.ok(await waitFor(() => bodyText().includes('Calendar entry synced.')));
    } finally {
        await unmount();
    }
});

test('a document changed or removed while the calendar entry could not follow says so', async () => {
    for (const action of ['change', 'removal']) {
        site = {
            calls: [],
            documentAnswer: { ...DOCUMENT, success: true, calendar_warning: WARNING },
        };
        await mount(DocumentRow);
        try {
            if (action === 'change') {
                await act(async () => container.querySelector('input[type="checkbox"]').click());
                await act(async () => buttonNamed('Save document').click());
            } else {
                await act(async () => buttonNamed('Delete').click());
                const confirm = () =>
                    [
                        ...document.querySelectorAll(
                            '[role="dialog"] button, [role="alertdialog"] button',
                        ),
                    ].find((button) => button.textContent.trim() === 'Delete');
                assert.ok(await waitFor(() => !!confirm()), 'the removal is asked about first');
                await act(async () => confirm().click());
            }
            assert.ok(await waitFor(() => bodyText().includes(WARNING)), action);
            assert.ok(buttonNamed('Sync the calendar'), `${action}: the entry can be synced again`);
        } finally {
            await unmount();
        }
    }
});

test('a meeting saved without a calendar warning is reported as updated, with nothing to sync', async () => {
    site = {
        calls: [],
        updateAnswer: { id: 9, group_id: 7, title: 'Budget review', calendar_warning: null },
    };
    await mount();
    try {
        await act(async () => buttonNamed('Save meeting').click());
        assert.ok(await waitFor(() => bodyText().includes('Meeting updated')));
        assert.equal(buttonNamed('Sync the calendar'), undefined);
    } finally {
        await unmount();
    }
});
