import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The scheduling poll form, from the real PollCreateModal. Its title and description fields are named by
// their labels, so a screen reader announces what each one is for.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, Harness, root, createRoot;

// Only the modules that reach the network, a portal or a large child are replaced. Everything else is the
// real code, so the labels are the ones the modal renders.
const stand = {
    '@/api': `export async function createSchedulerPoll() { return {}; }
        export async function updateSchedulerPoll() { return {}; }
        export async function rescheduleSchedulerPoll() { return {}; }`,
    '@/shared/feedback': `export const toast = { success() {}, error() {}, info() {} };`,
    '@/shared/i18n/wordpress': `export const __ = (text) => text;
        export const _n = (one, many, count) => (count === 1 ? one : many);
        export const _x = (text) => text;
        export const sprintf = (text, ...values) => text.replace(/%s/g, () => values.shift());`,
    '@/shared/utils/timezone': `export const getUserTimezone = () => 'UTC';`,
    '@/shared/components/ScopedPortal': `export default function ScopedPortal({ children }) { return children ?? null; }`,
    '@/shared/components/ui': `import { createElement as h } from 'react';
        export function HeaderRow({ children }) { return h('div', null, children); }
        export function IconButton({ label, onClick }) { return h('button', { type: 'button', 'aria-label': label, onClick }); }`,
    '@/shared/utils/errors': `export function getApiErrorMessage() { return ''; }`,
    '@/shared/unsaved/useGuardedClose': `export function useGuardedClose(unsaved, onClose) { return async () => onClose(); }`,
    './SchedulingPollOptionsEditor': `export default function SchedulingPollOptionsEditor() { return null; }`,
    '../../../shared/components/Icon': `export default function Icon() { return null; }`,
};

const standIns =
    /^(@\/(api|shared\/feedback|shared\/i18n\/wordpress|shared\/utils\/timezone|shared\/components\/ScopedPortal|shared\/components\/ui|shared\/utils\/errors|shared\/unsaved\/useGuardedClose)|\.\/SchedulingPollOptionsEditor|\.\.\/\.\.\/\.\.\/shared\/components\/Icon)$/;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import { useState } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import PollCreateModal from './src/features/polls/components/PollCreateModal.tsx';
export function Harness({ poll = null }) {
    const [client] = useState(() => new QueryClient({ defaultOptions: { queries: { retry: false } } }));
    return (
        <QueryClientProvider client={client}>
            <PollCreateModal groupId={0} poll={poll} onClose={() => {}} />
        </QueryClientProvider>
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
                    builder.onResolve({ filter: standIns }, (args) => ({
                        path: args.path,
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: stand[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body><div id="root"></div></body></html>', {
        url: 'https://members.invalid/network/polls',
    });
    dom.window.matchMedia = () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        HTMLInputElement: dom.window.HTMLInputElement,
        HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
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
    ({ Harness } = module.exports);
});

beforeEach(async () => {
    await act(() => root?.unmount());
    dom.window.document.body.innerHTML = '<div id="root"></div>';
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() => root.render(React.createElement(Harness)));
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

/** The labels a field is named by, as the browser gives them to a screen reader. */
const namedBy = (name) => {
    const control = dom.window.document.querySelector(`[name="${name}"]`);
    assert.ok(control, `the poll form has a ${name} field`);
    return [...control.labels].map((label) => label.textContent.trim());
};

test('the title and description of a scheduling poll are named by their labels', () => {
    assert.deepEqual(namedBy('title'), ['Title']);
    assert.deepEqual(namedBy('description'), ['Description']);
});
