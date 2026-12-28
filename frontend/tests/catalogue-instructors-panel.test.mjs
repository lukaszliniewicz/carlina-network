import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// Course authors: the reason typed for a grant is not the reason for a removal, and a removal asks
// for its own reason, which the reader may leave empty or cancel.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, root, createRoot, App, QueryClient;
const clients = [];

const stand = {
    lms: `export const getLmsInstructors = async () => [
        { id: 5, name: 'Ada Lovelace', email: 'ada@example.org', avatar: '' },
    ];
    export const getLmsInstructorCandidates = async () => [
        { id: 7, name: 'Grace Hopper', email: 'grace@example.org', avatar: '' },
    ];
    export const addLmsInstructor = async (userId, reason) => {
        globalThis.__instructorCalls.push(['add', userId, reason]);
        return {};
    };
    export const removeLmsInstructor = async (id, reason) => {
        globalThis.__instructorCalls.push(['remove', id, reason]);
        return {};
    };`,
    UserSearchModal: `export default function UserSearchModal() { return null; }`,
    Icon: `export default function Icon() { return null; }`,
    ui: `import * as React from 'react';
    export function Heading({ as, className, children }) {
        return React.createElement(as || 'div', { className }, children);
    }`,
    feedback: `export const toast = { success() {}, error() {} };
    export const confirmDialog = async () => true;
    export const promptDialog = (options) => {
        globalThis.__promptOptions = options;
        return Promise.resolve(globalThis.__promptAnswer);
    };`,
    errors: `export const getApiErrorMessage = (error, fallback) => fallback;`,
};

before(async () => {
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/courses/catalogue',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    installWpI18nStub();
    const compiled = await build({
        stdin: {
            contents: `import React, { useState } from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import CatalogueInstructorsPanel from './src/features/lms/pages/CourseCatalog/CatalogueInstructorsPanel.tsx';
export function App({ client }) {
    const [showUserSearch, setShowUserSearch] = useState(false);
    const [instructorSearch, setInstructorSearch] = useState('');
    const [instructorGrantReason, setInstructorGrantReason] = useState('');
    return React.createElement(
        QueryClientProvider,
        { client },
        React.createElement(CatalogueInstructorsPanel, {
            showUserSearch,
            setShowUserSearch,
            instructorSearch,
            setInstructorSearch,
            instructorGrantReason,
            setInstructorGrantReason,
        }),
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
        external: ['react', 'react/jsx-runtime', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        plugins: [
            {
                name: 'stand-ins',
                setup(builder) {
                    builder.onResolve(
                        { filter: /(^|\/)(lms|UserSearchModal|Icon|ui|feedback|errors)$/ },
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
        HTMLInputElement: dom.window.HTMLInputElement,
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
    ({ App } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    globalThis.__instructorCalls = [];
    globalThis.__promptAnswer = undefined;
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
    // A finished mutation keeps a timer for its garbage collection; the test process would wait for it.
    const client = new QueryClient({
        defaultOptions: { queries: { retry: false }, mutations: { gcTime: 0 } },
    });
    clients.push(client);
    await act(async () => {
        root.render(React.createElement(App, { client }));
    });
    await act(flush);
    await act(flush);
};

const grantField = () => dom.window.document.querySelector('input[type="text"]');

const setInput = async (input, value) => {
    const setter = Object.getOwnPropertyDescriptor(
        dom.window.HTMLInputElement.prototype,
        'value',
    ).set;
    await act(async () => {
        setter.call(input, value);
        input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    });
};

const clickButton = async (label) => {
    const button = Array.from(dom.window.document.querySelectorAll('button')).find(
        (candidate) => candidate.textContent.trim() === label,
    );
    assert.ok(button, `the "${label}" button is shown`);
    await act(async () => {
        button.click();
    });
    await act(flush);
    await act(flush);
};

test('removing an instructor sends the reason given in the removal dialog, not the one typed for a grant', async () => {
    await render();
    await setInput(grantField(), 'Course author for the spring term');
    globalThis.__promptAnswer = 'Left the team';
    await clickButton('Revoke Access');
    assert.equal(globalThis.__promptOptions.inputLabel, 'Reason for removing access (optional)');
    assert.deepEqual(globalThis.__instructorCalls, [['remove', 5, 'Left the team']]);
});

test('a removal the reader cancels is not sent', async () => {
    await render();
    globalThis.__promptAnswer = null;
    await clickButton('Revoke Access');
    assert.deepEqual(globalThis.__instructorCalls, []);
});

test('an empty removal reason is sent as no reason', async () => {
    await render();
    await setInput(grantField(), 'Course author for the spring term');
    globalThis.__promptAnswer = '';
    await clickButton('Revoke Access');
    assert.deepEqual(globalThis.__instructorCalls, [['remove', 5, undefined]]);
});

test('the reason typed for a grant is cleared once a removal has been made', async () => {
    await render();
    await setInput(grantField(), 'Course author for the spring term');
    globalThis.__promptAnswer = 'Left the team';
    await clickButton('Revoke Access');
    assert.equal(grantField().value, '');
});

test('a grant sends the reason typed for it, and clears the field', async () => {
    await render();
    await setInput(grantField(), 'Spring team');
    await clickButton('Grant access');
    assert.deepEqual(globalThis.__instructorCalls, [['add', 7, 'Spring team']]);
    assert.equal(grantField().value, '');
});
