import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The membership requests of a group rendered from the real component. The API is a stand-in
// that answers as the server does: a request without a note still carries a message object,
// with empty text in it.

const require = createRequire(import.meta.url);
// CommonJS on both sides: the component's query client must be the one the provider here sets.
const { QueryClient, QueryClientProvider } = require('@tanstack/react-query');
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, requests;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { default as GroupManageRequests } from './src/features/groups/components/GroupManageRequests.tsx';`,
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
                    builder.onResolve({ filter: /^@\/api$/ }, () => ({
                        path: 'api',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve(
                        { filter: /^@\/shared\/i18n\/(wordpress|locale)$/ },
                        (args) => ({
                            path: args.path,
                            namespace: 'stand-in',
                        }),
                    );
                    builder.onResolve({ filter: /^@\/shared\/utils\/errors$/ }, () => ({
                        path: 'errors',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            api: `export const getGroupRequests = (groupId) => globalThis.groupRequestsStandIn(groupId);
                                export const approveGroupRequest = () => Promise.resolve({});
                                export const rejectGroupRequest = () => Promise.resolve({});`,
                            feedback: `export const toast = { success() {}, error() {}, info() {} };
                                export const confirmDialog = () => Promise.resolve(false);`,
                            wordpress: `export const __ = (text) => text;
                                export const sprintf = (text, ...values) => text.replace(/%[ds]/g, () => String(values.shift()));`,
                            locale: `export const displayLocale = () => 'en-GB';`,
                            errors: `export const getApiErrorMessage = (error, fallback) => fallback;`,
                        }[name.split('/').pop()],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/groups/9/manage',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        groupRequestsStandIn: async () => requests,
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
    ui = module.exports;
});

beforeEach(async () => {
    await act(() => root?.unmount());
    root = null;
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

const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 20)));
const text = () => dom.window.document.body.textContent;

test('a request without a note shows no quotation marks, and a note is shown in them', async () => {
    let client;
    try {
        requests = [
            { id: 1, user_id: 4, user_name: 'Ada', message: { raw: '', rendered: '' } },
            { id: 2, user_id: 5, user_name: 'Ben', message: { raw: '   ', rendered: '' } },
            {
                id: 3,
                user_id: 6,
                user_name: 'Cara',
                message: { raw: 'May I join the working group?', rendered: '' },
            },
        ];
        client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        await act(() =>
            root.render(
                React.createElement(
                    QueryClientProvider,
                    { client },
                    React.createElement(ui.GroupManageRequests, { groupId: 9 }),
                ),
            ),
        );
        await settle();
        assert.match(text(), /Ada/);
        assert.match(text(), /Cara/);
        assert.equal(text().includes('""'), false, 'no empty quotation marks');
        assert.equal(text().includes('"  "'), false, 'no quotation marks around spaces');
        assert.match(text(), /"May I join the working group\?"/);
    } finally {
        await act(() => root.unmount());
        client?.clear();
        root = null;
    }
});
