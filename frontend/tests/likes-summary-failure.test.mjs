import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The list of people who liked a post, from the real LikesSummary and opened as a member opens it. A list that
// could not be loaded says so; it is not shown as a list with nobody in it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, LikesSummary, QueryClient, QueryClientProvider, createRoot, root;
const clients = [];

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as LikesSummary } from './src/features/activity/components/LikesSummary.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    const stand = (filter, name) =>
                        builder.onResolve({ filter }, () => ({
                            path: name,
                            namespace: 'stand-in',
                        }));
                    stand(/^@\/shared\/components\/ui$/, 'ui');
                    stand(/^@\/shared\/components\/ScopedPortal$/, 'portal');
                    stand(/^@\/shared\/components\/ui\/useModalDialog$/, 'modal');
                    stand(/shared\/components\/Icon$/, 'icon');
                    stand(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    stand(/^@\/api\/activity$/, 'api');
                    stand(/^react-router$/, 'router');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            ui: `import { createElement as h } from 'react';
                                export function HeaderRow({ leading, actions, children }) { return h('div', null, leading, children, actions); }
                                export function IconButton({ icon, 'aria-label': label, onClick }) { return h('button', { type: 'button', 'aria-label': label, onClick }); }
                                export function LoadFailed() { return h('div', { role: 'alert' }, 'The list could not be loaded.'); }`,
                            portal: `export default function ScopedPortal({ children }) { return children; }`,
                            modal: `export default function useModalDialog() {
                                return { backdrop: {}, frame: {} };
                            }`,
                            icon: `import { createElement as h } from 'react';
                                export default function Icon({ name }) { return h('i', { 'data-icon': name }); }`,
                            wordpress: `export const __ = (text) => text;
                                export const _n = (single, plural, count) => (count === 1 ? single : plural);
                                export const sprintf = (text, ...values) => text.replace(/%d|%s/g, () => String(values.shift()));`,
                            api: `export const getActivityLikes = (id) => globalThis.likesRequest(id);`,
                            router: `import { createElement as h } from 'react';
                                export function Link({ to, children, ...rest }) { return h('a', { href: to, ...rest }, children); }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ LikesSummary } = module.exports);
});

/** Unmounts the last render and clears its queries, whose cache timers would keep the process alive for minutes. */
const tearDown = async () => {
    await act(() => root?.unmount());
    for (const client of clients.splice(0)) client.clear();
};

beforeEach(async () => {
    await tearDown();
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    dom.window.IARF_Settings = { user_id: 7, approval_status: 'approved', app_root: '/network' };
});

after(async () => {
    await tearDown();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const text = () => dom.window.document.body.textContent;
const alertBox = () => dom.window.document.querySelector('[role="alert"]');

/** Lets the request settle, a turn at a time, and reports whether the condition came true. */
const settles = async (condition) => {
    for (let turn = 0; turn < 50; turn += 1) {
        if (condition()) return true;
        await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    }
    return condition();
};

/** Renders the likes count of a post and opens its list, as a member does. */
const openLikes = async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(LikesSummary, { count: 3, preview: [], activityId: 5 }),
            ),
        ),
    );
    const button = dom.window.document.querySelector('button[title="View all likes"]');
    assert.ok(button, 'the likes count opens the list');
    await act(() => button.click());
};

test('a list of likes that could not be loaded says so, and is not shown as nobody liked the post', async () => {
    globalThis.likesRequest = () => Promise.reject(new Error('The server refused the request.'));
    await openLikes();
    assert.ok(await settles(() => alertBox()), 'a failed request is shown as a failure');
    assert.equal(alertBox().textContent, 'The list could not be loaded.');
    assert.equal(text().includes('No likes found.'), false);
});

test('an empty list is said to be empty only after the server answered', async () => {
    globalThis.likesRequest = () => Promise.resolve([]);
    await openLikes();
    assert.ok(await settles(() => text().includes('No likes found.')));
    assert.equal(alertBox(), null);
});
