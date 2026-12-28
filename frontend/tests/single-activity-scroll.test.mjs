import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// A single post opened from a notification scrolls to the reply it links to, once. A refetch of the post
// (a like, a reply) must not move the reader back to that reply.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
const clients = [];
const scrolls = [];
let dom, SingleActivity, QueryClient, QueryClientProvider, createRoot, root, opened;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as SingleActivity } from './src/features/activity/pages/SingleActivity.tsx';`,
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
                    stand(/^@\/api$/, 'api');
                    stand(/^react-router$/, 'router');
                    stand(/^@\/shared\/navigation\/usePageTitle$/, 'title');
                    stand(
                        /^@\/features\/activity\/hooks\/useActivityTranslationLanguage$/,
                        'language',
                    );
                    stand(/\/components\/ActivityItem$/, 'item');
                    stand(/shared\/components\/Icon$/, 'icon');
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            wordpress: `export const __ = (text) => text;`,
                            api: `export default { get: (url, options) => globalThis.apiGet(url, options) };
                                export const getActivityContext = (id) => globalThis.apiContext(id);`,
                            router: `export const useParams = () => ({ activityId: '11' });
                                export const useNavigate = () => () => {};`,
                            title: `export function usePageTitle() {}`,
                            language: `export default function useActivityTranslationLanguage() { return 'en'; }`,
                            item: `import { createElement as h } from 'react';
                                export default function ActivityItem({ item }) {
                                    return h('div', { id: 'activity-' + item.id },
                                        item.content,
                                        (item.comments || []).map((child) => h(ActivityItem, { key: child.id, item: child })));
                                }`,
                            icon: `export default function Icon() { return null; }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity/11',
    });
    dom.window.Element.prototype.scrollIntoView = function scrollIntoView() {
        scrolls.push(this.id);
    };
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
    ({ SingleActivity } = module.exports);
});

/** The post as the server returns it; `likes` changes on a refetch, as it does when someone likes the post. */
const thread = (likes) => ({
    id: 1,
    type: 'activity_update',
    content: 'Opening post',
    likes,
    comments: [
        {
            id: 11,
            type: 'activity_comment',
            content: 'The reply the notification names',
            comments: [],
        },
        { id: 14, type: 'activity_comment', content: 'Another reply', comments: [] },
    ],
});

beforeEach(async () => {
    await act(() => root?.unmount());
    for (const client of clients.splice(0)) client.clear();
    scrolls.length = 0;
    opened = { likes: 1 };
    globalThis.apiContext = () => Promise.resolve({ component: 'activity', can_view: true });
    globalThis.apiGet = (url) => {
        if (url === 'buddypress/v1/activity/11') {
            return Promise.resolve({
                data: { id: 11, type: 'activity_comment', primary_item_id: 1 },
            });
        }
        if (url === 'buddypress/v1/activity') {
            return Promise.resolve({ data: [thread(opened.likes)] });
        }
        return Promise.reject(new Error(`unexpected request ${url}`));
    };
    dom.window.document.body.innerHTML = '<div id="root"></div>';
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

/** Lets pending work run, a turn at a time, and reports whether the condition came true. */
const settles = async (condition, turns = 50) => {
    for (let turn = 0; turn < turns; turn += 1) {
        if (condition()) return true;
        await act(() => new Promise((resolve) => setTimeout(resolve, 10)));
    }
    return condition();
};

/** The page waits for the scroll the effect schedules (500 ms) before it moves the reader. */
const passTime = (ms) => act(() => new Promise((resolve) => setTimeout(resolve, ms)));

test('the reply a notification names is scrolled to once when the post opens', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(SingleActivity),
            ),
        ),
    );
    assert.ok(
        await settles(() => dom.window.document.getElementById('activity-11')),
        'the reply is on the page',
    );
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-11']);
});

test('a refetch of the post does not move the reader back to the reply', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(SingleActivity),
            ),
        ),
    );
    assert.ok(await settles(() => dom.window.document.getElementById('activity-11')));
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-11']);

    opened.likes = 2;
    await act(() => client.invalidateQueries({ queryKey: ['single-activity'] }));
    await passTime(700);
    assert.deepEqual(scrolls, ['activity-11'], 'the reader is not scrolled again');
});
