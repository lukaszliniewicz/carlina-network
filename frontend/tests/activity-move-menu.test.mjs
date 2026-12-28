import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The More menu of a post, from the real ActivityActions and opened as a person opens it. Move is listed
// only where the server says the viewer may move the post; a reply is never offered Move in the menu.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ActivityActions, root, createRoot;

const pending = { mutate() {}, isPending: false };
const postProps = (overrides) => ({
    item: { id: 1, user_id: 7, type: 'activity_update', component: 'groups', item_id: 5 },
    isLiked: false,
    isSubscribed: false,
    isPinned: false,
    canEditMeta: false,
    canPin: false,
    canDelete: false,
    canMove: false,
    canShare: false,
    commentCount: 0,
    level: 0,
    likeMutation: pending,
    subscribeMutation: pending,
    pinMutation: pending,
    notifyAllMutation: pending,
    deleteMutation: pending,
    handleReplyClick() {},
    handleCopyLink() {},
    handleEditClick() {},
    onShareClick() {},
    setIsMoving() {},
    isMoving: false,
    ...overrides,
});

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as ActivityActions } from './src/features/activity/components/ActivityActions.tsx';`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'node',
        format: 'cjs',
        jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', 'react-dom'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/shared\/components\/ui$/ }, () => ({
                        path: 'ui',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /\/lazyReportDialog$/ }, () => ({
                        path: 'reportDialog',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /(^@\/shared\/i18n|\.\.\/i18n)\/wordpress(\.ts)?$/ },
                        () => ({ path: 'wordpress', namespace: 'stand-in' }),
                    );
                    builder.onResolve({ filter: /^\.\/ActivityActionButton$/ }, () => ({
                        path: 'action-button',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            ui: `import { createElement as h } from 'react';
                                export function Button({ role, icon, label, size, variant, iconClassName, onClick, children, ...rest }) {
                                    return h('button', { type: 'button', role, onClick, ...rest }, label ?? children);
                                }
                                export function joinClasses(...values) { return values.filter(Boolean).join(' '); }`,
                            feedback: `export async function confirmDialog() { return true; }`,
                            reportDialog: `export function ReportDialog() { return null; }`,
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
                            'action-button': `import { createElement as h } from 'react';
                                export default function ActivityActionButton({ icon, title, ...rest }) {
                                    return h('button', { type: 'button', title, ...rest });
                                }`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    dom.window.IARF_Settings = { user_id: 7 };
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
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ ActivityActions } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** Renders the post's actions and opens its More menu; returns the names of the items in it. */
const openMoreMenu = async (props) => {
    await act(() => root.render(React.createElement(ActivityActions, props)));
    const more = dom.window.document.querySelector('[aria-label="More post actions"]');
    assert.ok(more, 'the post has a More menu');
    await act(() => more.click());
    return [...dom.window.document.querySelectorAll('[role="menuitem"]')].map((item) =>
        item.textContent.trim(),
    );
};

test('the author of a post is not offered Move when the server does not allow it', async () => {
    const items = await openMoreMenu(postProps({ canDelete: true, canMove: false }));
    assert.ok(items.includes('Delete'), 'the author may still delete the post');
    assert.equal(items.includes('Move'), false);
});

test('an administrator the server lets move a post is offered Move', async () => {
    const items = await openMoreMenu(postProps({ canDelete: false, canMove: true }));
    assert.equal(items.includes('Move'), true);
});

test('a reply is not offered Move, even where the server lets the viewer move it', async () => {
    const items = await openMoreMenu(postProps({ canDelete: true, canMove: true, level: 1 }));
    assert.equal(items.includes('Move'), false);
});

test("somebody else's post can be reported, one's own cannot", async () => {
    const own = await openMoreMenu(postProps({ canDelete: true }));
    assert.equal(own.includes('Report'), false);
    await act(() => root.unmount());
    root = createRoot(dom.window.document.getElementById('root'));
    const theirs = await openMoreMenu(postProps({ item: { ...postProps().item, user_id: 9 } }));
    assert.deepEqual(theirs, ['Report']);
});
