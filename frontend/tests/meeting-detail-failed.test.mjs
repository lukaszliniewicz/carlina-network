import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { AxiosError } from 'axios';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A meeting window whose meeting cannot be loaded says so, offers a way back, and never shows a spinner
// for ever. The real window runs over jsdom with the query the page would pass it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const group = { id: 7, name: 'Board', slug: 'board', user_status: { is_admin: false } };

let dom, app, root, container, createRoot, queryClient;

// The query cache keeps some entries for up to 30 minutes; those timers must not hold the test open.
const nodeSetTimeout = globalThis.setTimeout;

function failure(status) {
    const config = { url: 'iarf/v1/groups/7/meetings/9' };
    const response = { data: {}, status, statusText: '', headers: {}, config, request: {} };
    return new AxiosError('failed', 'ERR_BAD_REQUEST', config, {}, response);
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 30));
const bodyText = () => document.body.textContent || '';
const buttonNamed = (name) =>
    [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);

async function render(props) {
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(app.MeetingDetailModal, {
            group,
            displayTimezone: 'UTC',
            isLoading: false,
            canManage: false,
            types: [],
            onClose: () => {},
            onDelete: () => {},
            ...props,
        }),
    );
    await act(async () => root.render(element));
    await act(async () => tick());
}

async function unmount() {
    await act(async () => root?.unmount());
    queryClient?.clear();
    container?.remove();
    root = null;
    container = null;
}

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
    dom.window.Element.prototype.scrollTo ??= () => {};
    dom.window.Element.prototype.scrollIntoView ??= () => {};
    ({ createRoot } = require('react-dom/client'));
    for (const name of [
        'HTMLElement',
        'HTMLInputElement',
        'HTMLButtonElement',
        'Element',
        'Node',
    ]) {
        globalThis[name] = dom.window[name];
    }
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
                export { MeetingDetailModal } from './features/groups/components/meetings/MeetingDetailModal.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'meeting-detail-failed-entry.ts',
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

test('a meeting that was removed or is not open to the reader says so, with a way back', async () => {
    let closed = 0;
    await render({
        meeting: undefined,
        failed: { error: failure(404), isFetching: false, refetch: () => {} },
        onClose: () => {
            closed += 1;
        },
    });
    try {
        assert.ok(bodyText().includes('This meeting has been removed or is not open to you.'));
        assert.equal(document.querySelector('.animate-spin'), null, 'no spinner stands in for it');
        assert.equal(buttonNamed('Try again'), undefined, 'a refusal is not asked again');
        buttonNamed('Back to meetings').click();
        assert.equal(closed, 1, 'the way back closes the window');
    } finally {
        await unmount();
    }
});

test('a meeting that fails to load for another reason offers to try again', async () => {
    let retried = 0;
    await render({
        meeting: undefined,
        failed: {
            error: failure(500),
            isFetching: false,
            refetch: () => {
                retried += 1;
            },
        },
    });
    try {
        assert.ok(bodyText().includes('Meeting details could not be loaded'));
        assert.equal(document.querySelector('.animate-spin'), null, 'no spinner stands in for it');
        buttonNamed('Try again').click();
        assert.equal(retried, 1);
    } finally {
        await unmount();
    }
});
