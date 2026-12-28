import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The course discussion: the server says whether a next page exists, and Announcements are asked of
// the server, with their own pages, instead of being searched in the posts already loaded.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, Harness, QueryClient;
const clients = [];

const post = (id, tags = []) => ({
    id,
    action: `Post ${id}`,
    title: '',
    content: `Post ${id}`,
    iarf_activity_tags: tags,
});

// The server's pages for a course: the first page has seventeen posts the reader may see (three more
// were dropped) and has_more says a second page exists.
const answer = (params) => {
    if (params.type === 'announcement')
        return { activities: [post(101, ['type:announcement'])], has_more: false };
    if (params.page === 2)
        return { activities: [21, 22, 23].map((id) => post(id)), has_more: false };
    return {
        activities: Array.from({ length: 17 }, (_, index) => post(index + 1)),
        has_more: true,
    };
};

const stand = {
    api: `export default { post: async () => ({}) };
export const getCourseActivity = async (courseId, params) => {
    globalThis.__activityCalls.push(params);
    return globalThis.__activityAnswer(params);
};`,
    feedback: `export const toast = { success() {}, error() {} };`,
    errors: `export const getApiErrorMessage = (error, fallback) => fallback;`,
    activityCreateRequest: `export const idempotencyHeaders = () => ({});`,
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/spring/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import { useCourseDiscussion } from './src/features/lms/pages/CourseView/useCourseDiscussion.ts';
function Probe() {
    globalThis.__discussion = useCourseDiscussion({ courseId: 5, enabled: true });
    return null;
}
export function Harness({ client }) {
    return React.createElement(QueryClientProvider, { client }, React.createElement(Probe));
}`,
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
                    builder.onResolve(
                        { filter: /(^|\/)(api|feedback|errors|activityCreateRequest)$/ },
                        (args) => ({ path: args.path.split('/').pop(), namespace: 'stand-in' }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                        resolveDir: frontend,
                    }));
                },
            },
        ],
    });
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        Element: dom.window.Element,
        Node: dom.window.Node,
        MutationObserver: dom.window.MutationObserver,
        IS_REACT_ACT_ENVIRONMENT: true,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    ({ createRoot } = require('react-dom/client'));
    ({ QueryClient } = require('@tanstack/react-query'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ Harness } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    globalThis.__activityCalls = [];
    globalThis.__activityAnswer = answer;
    globalThis.__discussion = null;
});

after(async () => {
    await act(() => root?.unmount());
    for (const client of clients) client.clear();
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const render = async () => {
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
    clients.push(client);
    await act(async () => {
        root.render(React.createElement(Harness, { client }));
    });
    await act(flush);
    await act(flush);
};

test('the first page of posts says whether another page exists, even with posts dropped', async () => {
    await render();
    assert.equal(globalThis.__discussion.activity.length, 17);
    assert.equal(globalThis.__discussion.hasNextPage, true);
    assert.deepEqual(globalThis.__activityCalls, [{ per_page: 20, page: 1 }]);
});

test('the next page is asked for and taken when the server has one', async () => {
    await render();
    await act(async () => {
        await globalThis.__discussion.fetchNextPage();
    });
    await act(flush);
    assert.equal(globalThis.__discussion.activity.length, 20);
    assert.equal(globalThis.__discussion.hasNextPage, false);
});

test('Announcements are asked of the server, and show only the announcements', async () => {
    await render();
    await act(async () => {
        globalThis.__discussion.setDiscussionFilter('type:announcement');
    });
    await act(flush);
    await act(flush);
    assert.deepEqual(globalThis.__activityCalls.at(-1), {
        per_page: 20,
        page: 1,
        type: 'announcement',
    });
    assert.deepEqual(
        globalThis.__discussion.activity.map((item) => item.id),
        [101],
    );
});
