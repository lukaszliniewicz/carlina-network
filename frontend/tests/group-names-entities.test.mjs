import assert from 'node:assert/strict';
import { after, before, beforeEach, test } from 'node:test';
import { createRequire } from 'node:module';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import { act } from 'react';

// Run with --test-force-exit (see package.json): the page's query timers keep the process alive after the tests.
// A group name comes from the server with its entities in it, as "Women&#8217;s Network". The notification settings
// page is rendered with such a name, and its heading must read the name as text. The other places named by the
// finding are checked against their source in the last test, because they need far more of the app to render.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let dom, harness, root, createRootFn;
const previousGlobals = new Map();

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
                import { MemoryRouter, Outlet, Route, Routes } from 'react-router';
                import GroupEmailSettings from './src/features/groups/pages/GroupEmailSettings';
                export { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                export function Harness({ group }) {
                    return (
                        <MemoryRouter initialEntries={['/']}>
                            <Routes>
                                <Route element={<Outlet context={{ group }} />}>
                                    <Route index element={<GroupEmailSettings />} />
                                </Route>
                            </Routes>
                        </MemoryRouter>
                    );
                }`,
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
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, () => ({
                        contents: 'module.exports = globalThis.groupsApi;',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'feedback-stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'feedback-stand-in' }, () => ({
                        contents: 'module.exports = globalThis.feedbackStandIn;',
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid',
    });
    const i18n = {
        __: (text) => text,
        _x: (text) => text,
        _n: (one, many, count) => (count === 1 ? one : many),
        sprintf: (text, ...values) => text.replace(/%[sd]/, () => String(values.shift())),
        isRTL: () => false,
    };
    dom.window.wp = { i18n };
    const groupsApi = {
        getNotificationPrefs: async () => ({}),
        updateNotificationPrefs: async () => ({}),
    };
    const feedbackStandIn = { toast: { success() {}, error() {}, info() {} } };
    for (const [name, value] of Object.entries({
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        DOMParser: dom.window.DOMParser,
        IS_REACT_ACT_ENVIRONMENT: true,
        wp: { i18n },
        groupsApi,
        feedbackStandIn,
    })) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    dom.window.HTMLElement.prototype.scrollIntoView ??= () => {};
    createRootFn = require('react-dom/client').createRoot;
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    harness = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRootFn(dom.window.document.getElementById('root'));
});

after(async () => {
    await act(() => root?.unmount());
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));

async function renderSettings(name) {
    const group = {
        id: 5,
        name,
        slug: 'womens-network',
        user_status: { is_admin: true },
        status: 'public',
    };
    const React = require('react');
    await act(() =>
        root.render(
            React.createElement(
                harness.QueryClientProvider,
                { client: new harness.QueryClient() },
                React.createElement(harness.Harness, { group }),
            ),
        ),
    );
    await settle();
    return dom.window.document.body.textContent;
}

test('the notification settings read a group name with an apostrophe entity as text', async () => {
    const text = await renderSettings('Women&#8217;s Network');
    assert.ok(
        text.includes('Manage notifications for Women\u2019s Network'),
        `the heading names the group as text, got: ${text.slice(0, 200)}`,
    );
    assert.ok(!text.includes('&#8217;'), 'no entity code is shown');
});

test('the notification settings read an ampersand entity as text', async () => {
    const text = await renderSettings('Tom &amp; Jerry');
    assert.ok(
        text.includes('Manage notifications for Tom & Jerry'),
        'the heading names the group with a plain ampersand',
    );
});

test('the other places named by the finding decode the name before they print it', async () => {
    const decodes = [
        ['activity/components/ShareModal.tsx', /\{decodeHtmlText\(group\.name\)\}/],
        ['directory/pages/AdminGroupTypes.tsx', /\{decodeHtmlText\(g\.name\)\}/],
        ['directory/pages/AdminGroupTypes.tsx', /\{decodeHtmlText\(type\.name\)\}/],
        ['groups/components/GroupManageSettings.tsx', /name: decodeHtmlText\(group\.name\),/],
        ['groups/components/GroupManageSettings.tsx', /\{decodeHtmlText\(subgroup\.name\)\}/],
        ['groups/pages/GroupCreate.tsx', /\{decodeHtmlText\(option\.name\)\}/],
        ['groups/pages/GroupEmailSettings.tsx', /decodeHtmlText\(group\.name\),/],
        ['groups/pages/GroupLibrary.tsx', /title: `\$\{decodeHtmlText\(group\.name\)\} Library`/],
        [
            'groups/pages/GroupView.tsx',
            /parentGroupSource\.map\(\(parent\) => \(\{\s*\.\.\.parent,\s*name: decodeHtmlText\(parent\.name\),\s*\}\)\)/,
        ],
        ['groups/pages/GroupView.tsx', /\{decodeHtmlText\(subgroup\.name\)\}/],
    ];
    for (const [file, pattern] of decodes) {
        const source = await readFile(path.join(frontend, 'src/features', file), 'utf8');
        assert.match(source, pattern, `${file} decodes the name it prints`);
    }
});
