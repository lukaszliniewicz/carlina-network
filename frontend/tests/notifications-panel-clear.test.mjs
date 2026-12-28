import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// "Clear all notifications" removes every notification for good, so it asks first.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const ROOT = 'https://network.invalid/wp-json/';
const notification = {
    id: 5,
    is_new: true,
    date_notified: '2026-12-20T10:00:00',
    component_name: 'groups',
    content: { rendered: 'Ana Smith invited you to a group' },
};

let dom, app, root, container, createRoot, queryClient, requests;
const realFetch = globalThis.fetch;

function jsonResponse(body) {
    return new Response(JSON.stringify(body), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

globalThis.fetch = async (input, init = {}) => {
    const url = String(input instanceof Request ? input.url : input);
    const method = String(init.method || 'GET').toUpperCase();
    requests.push({ url, method });
    if (method === 'POST' && url.includes('/notifications/clear'))
        return jsonResponse({ success: true });
    if (url.includes('/notifications')) return jsonResponse([notification]);
    return jsonResponse({});
};

const clearRequests = () =>
    requests.filter(
        (request) => request.method === 'POST' && request.url.includes('/notifications/clear'),
    ).length;

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const settle = () =>
    act(async () => {
        await tick(150);
    });

function buttonWithText(text) {
    return (
        [...document.querySelectorAll('button')].find(
            (button) => button.textContent.trim() === text,
        ) ?? null
    );
}

async function click(element) {
    await act(async () => {
        element.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
    });
    await settle();
}

async function showPanel() {
    const element = React.createElement(
        app.QueryClientProvider,
        { client: queryClient },
        React.createElement(
            app.MemoryRouter,
            null,
            React.createElement(app.NotificationsPanel, {
                Link: ({ to, children, ...props }) =>
                    React.createElement('a', { href: to ?? '#', ...props }, children),
                go: () => {},
                onNavigate: () => {},
            }),
        ),
    );
    await act(async () => root.render(element));
    await settle();
}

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
    dom.window.Element.prototype.scrollIntoView = () => {};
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
    window.IARF_Settings = { root: ROOT, nonce: 'aaaaaaaaaa', user_id: 8 };
    window.wp = {
        i18n: {
            __: (value) => value,
            _x: (value) => value,
            _n: (one, many, count) => (count === 1 ? one : many),
            _nx: (one, many, count) => (count === 1 ? one : many),
            sprintf: (value, ...values) => {
                let index = 0;
                return value.replace(/%[sd]/g, () => String(values[index++]));
            },
        },
    };
    const compiled = await build({
        stdin: {
            contents: `
                export { default as NotificationsPanel } from './shared/components/sidebar/NotificationsPanel.tsx';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export { MemoryRouter } from 'react-router';
                export { mountFeedbackSystem } from './shared/feedback/index.ts';
            `,
            resolveDir: path.join(frontend, 'src'),
            sourcefile: 'notifications-panel-clear-entry.ts',
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        external: ['react', 'react-dom'],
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
    app.mountFeedbackSystem();
    await settle();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

beforeEach(async () => {
    requests = [];
    queryClient?.clear();
    queryClient = new app.QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => root.render(null));
});

after(async () => {
    await act(async () => root.unmount());
    queryClient?.clear();
    await tick();
    dom.window.close();
    globalThis.fetch = realFetch;
    globalThis.setTimeout = nodeSetTimeout;
});

test('clearing all notifications waits until the person confirms it', async () => {
    await showPanel();
    const clear = buttonWithText('Clear all notifications');
    assert.ok(clear, 'the panel offers to clear the notifications');
    await click(clear);
    assert.equal(clearRequests(), 0, 'nothing is cleared before the person confirms');
    assert.ok(
        document.body.textContent.includes('removed for good'),
        'the question says that the notifications are removed for good',
    );
    const confirm = buttonWithText('Clear all');
    assert.ok(confirm, 'the question offers to clear all');
    await click(confirm);
    assert.equal(clearRequests(), 1, 'the notifications are cleared once the person confirms');
});
