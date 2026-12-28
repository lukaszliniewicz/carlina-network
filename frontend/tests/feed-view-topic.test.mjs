import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The [feed] embed opened on one topic: the server is asked for that topic, and a failed request is said to
// have failed rather than shown as a topic with no posts.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
const requests = [];
let dom, FeedView, QueryClient, QueryClientProvider, createRoot, root;
const clients = [];

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as FeedView } from './src/features/activity/pages/FeedView.tsx';`,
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
                    stand(/^@\/shared\/i18n\/wordpress$/, 'wordpress');
                    stand(/^@\/shared\/components\/ui$/, 'ui');
                    stand(/^@\/api$/, 'api');
                    stand(/^react-router$/, 'router');
                    stand(
                        /^@\/features\/activity\/hooks\/useActivityTranslationLanguage$/,
                        'language',
                    );
                    stand(/^@\/shared\/utils\/chunkRecovery$/, 'chunks');
                    stand(/^@\/shared\/context\/undoContextState$/, 'undo');
                    stand(/^\.\.\/utils\/activityCreateRequest$/, 'create');
                    stand(/^\.\.\/components\/ActivityItem$/, 'item');
                    stand(/^\.\.\/components\/FeedToolbar$/, 'toolbar');
                    stand(/^\.\.\/components\//, 'empty');
                    stand(/^@\/shared\/components\/PostUpdateModal$/, 'empty');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                            ui: `import { createElement as h } from 'react';
                                export function LoadFailed() { return h('div', { role: 'alert' }, 'The list could not be loaded.'); }`,
                            api: `export default {
                                    get: (url, options) => globalThis.apiGet(url, options),
                                    post: () => Promise.reject(new Error('not used')),
                                };`,
                            router: `export function useSearchParams() {
                                    return [new URLSearchParams(globalThis.feedQuery), () => {}];
                                }`,
                            language: `export default function useActivityTranslationLanguage() { return 'en'; }`,
                            chunks: `export function loadChunkWithRecovery(load) { return load(); }`,
                            undo: `export function useUndo() { return { restoredDraft: null, setDraft() {}, clearDraft() {} }; }`,
                            create: `export async function postActivityFromFeed() { return null; }`,
                            item: `import { createElement as h } from 'react';
                                export default function ActivityItem({ item }) {
                                    return h('div', { id: 'activity-' + item.id }, item.content);
                                }`,
                            toolbar: `export function FeedPhoneBar() { return null; }`,
                            empty: `export default function Stub() { return null; }`,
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
    ({ FeedView } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    for (const client of clients.splice(0)) client.clear();
    requests.length = 0;
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    dom.window.IARF_Settings = { user_id: 7, approval_status: 'approved', app_root: '/network' };
    root = createRoot(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    for (const client of clients.splice(0)) client.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** Opens the feed on a topic; `answer` decides what the server returns for the posts request. */
const openTopic = async (answer) => {
    globalThis.feedQuery = 'tag=newsletter&topic=Spring%20letter';
    globalThis.apiGet = (url, options) => {
        if (url === 'iarf/v1/settings') return Promise.resolve({ data: {} });
        if (url === 'buddypress/v1/activity') {
            requests.push(options.params);
            return answer();
        }
        return Promise.reject(new Error(`unexpected request ${url}`));
    };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(FeedView, { tag: 'newsletter' }),
            ),
        ),
    );
};

const settles = async (condition) => {
    for (let turn = 0; turn < 50; turn += 1) {
        if (condition()) return true;
        await act(() => new Promise((resolve) => setTimeout(resolve, 10)));
    }
    return condition();
};

const text = () => dom.window.document.body.textContent;

test('the server is asked for the topic a member opened, not only for the posts of the tag', async () => {
    await openTopic(() => Promise.resolve({ data: [] }));
    assert.ok(await settles(() => requests.length > 0), 'the posts are requested');
    assert.equal(requests[0].iarf_topic_title, 'Spring letter');
});

test('a topic whose posts could not be loaded says so, and is not shown as having no posts', async () => {
    await openTopic(() => Promise.reject(new Error('The server refused the request.')));
    assert.ok(
        await settles(() => dom.window.document.querySelector('[role="alert"]')),
        'a failed request is shown as a failure',
    );
    assert.equal(text().includes('No posts in this topic yet.'), false);
});

test('a topic with no posts is said to have none once the server has answered', async () => {
    await openTopic(() => Promise.resolve({ data: [] }));
    assert.ok(await settles(() => text().includes('No posts in this topic yet.')));
    assert.equal(dom.window.document.querySelector('[role="alert"]'), null);
});
