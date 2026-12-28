import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

/*
 * Renders the real ActivityItem and ActivityThread for a topic with nested replies.
 * Editors, modals, the header, the action bar and the body renderer are replaced by small
 * stand-ins; the body stand-in prints the reply text, so the test sees which replies render.
 */

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const fixtureModules = {
    '@/api': `
        export default { get: async () => ({ data: [] }), post: async () => ({ data: {} }), delete: async () => ({ data: {} }) };
        export const getNotificationPrefs = async () => {
            const prefs = { comment_view_mode: globalThis.__activityTestViewMode ?? 'flat' };
            globalThis.__activityTestPrefsResolved = true;
            return prefs;
        };
        export const updateNotificationPrefs = async () => ({});
        export const getActivityPoll = async () => ({});
        export const getActivityTopics = async () => [];
        export const moveFlattenActivity = async () => ({});
        export const setPinnedActivity = async () => ({});
        export const toggleActivitySubscription = async () => ({});
    `,
    'react-router': `
        import React from 'react';
        export const Link = React.forwardRef(function Link({ to, children, ...props }, ref) {
            return React.createElement('a', { ...props, href: typeof to === 'string' ? to : '#', ref }, children);
        });
        export const useNavigate = () => () => {};
        export const useLocation = () => ({ pathname: '/network', search: '', hash: '' });
        export const useSearchParams = () => [new URLSearchParams(), () => {}];
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => false;
        export const toast = { success() {}, error() {}, warning() {}, info() {} };
    `,
    '@/shared/utils/errors': `export const getApiErrorMessage = (error, fallback) => fallback;`,
    '@/shared/components/Lightbox': `export default function Lightbox() { return null; }`,
    '@/shared/hooks/useImpressions': `export default function useImpressions() {}`,
    '@/shared/components/Icon': `export default function Icon() { return null; }`,
    '../../../shared/components/Icon': `export default function Icon() { return null; }`,
    '@/shared/components/FocusReplyModal': `export default function FocusReplyModal() { return null; }`,
    '@/shared/components/PostUpdateModal': `export default function PostUpdateModal() { return null; }`,
    '../hooks/useActivityTranslationLanguage': `export default function useActivityTranslationLanguage() { return null; }`,
    '../hooks/useActivityCardAssets': `export default function useActivityCardAssets() {}`,
    './ActivityTranslationNotice': `export default function ActivityTranslationNotice() { return null; }`,
    './ActivityHeader': `export default function ActivityHeader() { return null; }`,
    './ActivityActions': `export default function ActivityActions() { return null; }`,
    './ActivityActionButton': `import { createElement as h } from 'react';
        export default function ActivityActionButton({ icon, label, onClick }) {
            return h('button', { type: 'button', 'data-icon': icon, onClick }, label);
        }`,
    './ActivityMoveModal': `export default function ActivityMoveModal() { return null; }`,
    './ActivityEditModal': `export default function ActivityEditModal() { return null; }`,
    './ActivityReplyForm': `export default function ActivityReplyForm() { return null; }`,
    './ShareModal': `export default function ShareModal() { return null; }`,
    './ActivityContent': `
        import React from 'react';
        export default function ActivityContent({ item }) {
            return React.createElement('div', { className: 'activity-test-body' }, item.content);
        }
    `,
};

let dom;
let ActivityItem;
let QueryClient;
let QueryClientProvider;
const mounted = [];
const clients = [];

const reply = (id, content, comments = []) => ({
    id,
    type: 'activity_comment',
    component: 'activity',
    user_id: 100 + id,
    user_name: `Member ${id}`,
    user_nicename: `member-${id}`,
    item_id: 1,
    secondary_item_id: 1,
    date: '2026-12-20T10:00:00Z',
    date_recorded: '2026-12-20 10:00:00',
    content,
    comments,
    attachments: [],
});

const topic = () => ({
    id: 1,
    type: 'activity_update',
    component: 'groups',
    user_id: 3,
    user_name: 'Ada',
    user_nicename: 'ada',
    item_id: 10,
    date: '2026-12-19T09:00:00Z',
    date_recorded: '2026-12-19 09:00:00',
    content: 'Opening post',
    action: 'Ada posted in a group',
    comment_count: 4,
    attachments: [],
    comments: [
        reply(11, 'First reply', [reply(12, 'Reply to first', [reply(13, 'Reply to reply')])]),
        reply(14, 'Second reply'),
    ],
});

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** Browser globals the rendered markup code reads, taken from the JSDOM window. */
const DOM_GLOBALS = [
    'DOMParser',
    'Node',
    'Element',
    'HTMLElement',
    'Event',
    'MouseEvent',
    'KeyboardEvent',
    'CustomEvent',
];

const bundleActivityItem = async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default } from './src/features/activity/components/ActivityItem.tsx';`,
            resolveDir: frontend,
            loader: 'ts',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        alias: { '@': path.join(frontend, 'src') },
        logLevel: 'silent',
        plugins: [
            {
                name: 'activity-thread-fixtures',
                setup(builder) {
                    builder.onResolve({ filter: /.*/ }, (args) =>
                        Object.hasOwn(fixtureModules, args.path)
                            ? { path: args.path, namespace: 'activity-thread-fixture' }
                            : undefined,
                    );
                    builder.onLoad(
                        { filter: /.*/, namespace: 'activity-thread-fixture' },
                        (args) => ({
                            loader: 'js',
                            contents: fixtureModules[args.path],
                        }),
                    );
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    return module.exports.default;
};

before(async () => {
    dom = new JSDOM('<!doctype html><html><body></body></html>', {
        url: 'https://example.test/network/groups/readers/',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    Object.defineProperty(globalThis, 'navigator', {
        value: dom.window.navigator,
        configurable: true,
    });
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    for (const name of DOM_GLOBALS) {
        globalThis[name] = dom.window[name];
    }
    dom.window.IARF_Settings = { user_id: 0, user_avatar: '', app_root: '/network' };
    installWpI18nStub();

    ({ QueryClient, QueryClientProvider } = require('@tanstack/react-query'));
    ActivityItem = await bundleActivityItem();
});

after(async () => {
    for (const { root } of mounted) {
        await act(() => root.unmount());
    }
    for (const client of clients) {
        client.clear();
    }
    dom?.window.close();
    for (const name of DOM_GLOBALS) {
        delete globalThis[name];
    }
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.navigator;
    delete globalThis.IS_REACT_ACT_ENVIRONMENT;
    delete globalThis.__activityTestViewMode;
    delete globalThis.__activityTestPrefsResolved;
});

/** Mounts the topic in a view mode, with the member's saved comment preference. */
const renderTopic = async ({ viewMode, savedMode, readOnly = false }) => {
    globalThis.__activityTestViewMode = savedMode;
    globalThis.__activityTestPrefsResolved = false;

    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    clients.push(client);
    const container = dom.window.document.createElement('div');
    dom.window.document.body.append(container);
    const root = createRoot(container);
    mounted.push({ root, container });

    await act(() =>
        root.render(
            React.createElement(
                QueryClientProvider,
                { client },
                React.createElement(ActivityItem, {
                    item: topic(),
                    invalidationKey: [],
                    viewMode,
                    readOnly,
                }),
            ),
        ),
    );
    for (let attempt = 0; attempt < 50 && !globalThis.__activityTestPrefsResolved; attempt++) {
        await act(() => sleep(10));
    }
    assert.equal(globalThis.__activityTestPrefsResolved, true, 'the member preference loads');
    await act(() => sleep(20));
    return container;
};

const replyRow = (container, id) => container.querySelector(`#activity-${id}`);

const assertEveryReplyRendered = (container) => {
    for (const text of ['First reply', 'Reply to first', 'Reply to reply', 'Second reply']) {
        assert.ok(container.textContent.includes(text), `"${text}" is rendered`);
    }
};

test('a forum thread shows every reply when the saved preference is threaded', async () => {
    const container = await renderTopic({ viewMode: 'forum', savedMode: 'threaded' });

    assertEveryReplyRendered(container);
    for (const id of [11, 12, 13, 14]) {
        assert.ok(replyRow(container, id), `reply ${id} has a row`);
        assert.ok(
            replyRow(container, id).classList.contains('activity-thread-flat'),
            `reply ${id} is shown flat`,
        );
    }
});

test('a forum thread shows every reply when the saved preference is flat', async () => {
    const container = await renderTopic({ viewMode: 'forum', savedMode: 'flat' });

    assertEveryReplyRendered(container);
});

test('a feed thread keeps replies nested under their parent when the saved preference is threaded', async () => {
    const container = await renderTopic({ viewMode: 'feed', savedMode: 'threaded' });

    assertEveryReplyRendered(container);
    assert.ok(
        replyRow(container, 11).contains(replyRow(container, 12)),
        'reply 12 sits under reply 11',
    );
    assert.ok(
        replyRow(container, 12).contains(replyRow(container, 13)),
        'reply 13 sits under reply 12',
    );
});

const replyButtons = (container) => container.querySelectorAll('[data-icon="reply"]');

test('a member may reply at every depth of a nested feed thread', async () => {
    const container = await renderTopic({ viewMode: 'feed', savedMode: 'threaded' });

    assert.ok(replyButtons(container).length > 0, 'the replies offer Reply');
});

test('a reader who may not take part is offered no reply at any depth of a nested feed thread', async () => {
    const container = await renderTopic({
        viewMode: 'feed',
        savedMode: 'threaded',
        readOnly: true,
    });

    assertEveryReplyRendered(container);
    assert.equal(replyButtons(container).length, 0, 'no reply, however deep, offers Reply');
});
