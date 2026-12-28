import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const src = (file) => path.join(frontend, 'src', file);
const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    url: 'https://network.invalid/network/courses/',
});
let useSidebarCounts;
let useRealtimeCatchUp;
let rq;

/** A socket with the two methods the app uses, and a way to send it events. */
class FakeSocket {
    constructor() {
        this.listeners = new Map();
    }
    on(event, fn) {
        if (!this.listeners.has(event)) this.listeners.set(event, new Set());
        this.listeners.get(event).add(fn);
        return this;
    }
    off(event, fn) {
        this.listeners.get(event)?.delete(fn);
        return this;
    }
    emit(event) {
        for (const fn of [...(this.listeners.get(event) ?? [])]) fn();
    }
}

async function bundle(entry, plugins = []) {
    const built = await build({
        absWorkingDir: frontend,
        entryPoints: [entry],
        bundle: true,
        write: false,
        format: 'cjs',
        platform: 'node',
        external: ['react', 'react-dom', '@tanstack/react-query'],
        logLevel: 'silent',
        alias: { '@': path.join(frontend, 'src') },
        plugins,
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', built.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    return module.exports;
}

before(async () => {
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        writable: true,
        value: dom.window,
    });
    Object.defineProperty(globalThis, 'document', {
        configurable: true,
        writable: true,
        value: dom.window.document,
    });
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    globalThis.__asks = [];
    globalThis.__socketValue = { socket: null, realtimeStatus: 'disabled' };
    rq = require('@tanstack/react-query');
    const stubContents = {
        busy: 'export const useNotificationsBusy = () => false;',
        rest: 'export const shellRestGet = (path) => { globalThis.__asks.push(path); return Promise.resolve(path.includes("messages") ? { count: 2 } : { count: 1 }); };',
        'socket-context': 'export const useSocket = () => globalThis.__socketValue;',
    };
    const stubFor = {
        '@/shared/hooks/useNotificationActions': 'busy',
        '@/shared/utils/shellRest': 'rest',
        '@/shared/context/socketContextState': 'socket-context',
    };
    const stubs = {
        name: 'polling-stubs',
        setup(builder) {
            builder.onResolve(
                {
                    filter: /^@\/shared\/(hooks\/useNotificationActions|utils\/shellRest|context\/socketContextState)$/,
                },
                (args) => ({
                    path: stubFor[args.path],
                    namespace: 'stub',
                }),
            );
            builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                loader: 'js',
                contents: stubContents[args.path],
            }));
        },
    };
    useSidebarCounts = (await bundle(src('shared/components/sidebar/useSidebarCounts.ts'), [stubs]))
        .useSidebarCounts;
    useRealtimeCatchUp = (await bundle(src('shared/realtime/useRealtimeCatchUp.ts')))
        .useRealtimeCatchUp;
});

after(() => {
    dom.window.close();
    delete globalThis.window;
    delete globalThis.document;
    delete globalThis.__asks;
    delete globalThis.__socketValue;
});

/** Mounts a component under a fresh client and returns the client, the root and a way to re-render it. */
async function mount(component) {
    const client = new rq.QueryClient({ defaultOptions: { queries: { retry: false } } });
    const host = dom.window.document.createElement('div');
    dom.window.document.body.append(host);
    const root = createRoot(host);
    const element = () =>
        React.createElement(rq.QueryClientProvider, { client }, React.createElement(component));
    await act(async () => root.render(element()));
    return {
        client,
        rerender: async () => act(async () => root.render(element())),
        close: async () => {
            await act(async () => root.unmount());
            host.remove();
            client.clear();
        },
    };
}

test('the counts are asked for every five minutes while the socket is connected, and at their usual pace otherwise', async () => {
    const socket = new FakeSocket();
    globalThis.__socketValue = { socket, realtimeStatus: 'connected' };
    function Counts() {
        useSidebarCounts({ messages: true, notifications: true });
        return null;
    }
    const view = await mount(Counts);
    try {
        const interval = (key) =>
            view.client.getQueryCache().find({ queryKey: key }).observers[0].options
                .refetchInterval;
        assert.equal(
            interval(['inbox-info']),
            300000,
            'the inbox count waits five minutes while connected',
        );
        assert.equal(
            interval(['notifications-count']),
            300000,
            'the notifications count waits five minutes while connected',
        );

        globalThis.__socketValue = { socket, realtimeStatus: 'reconnecting' };
        await view.rerender();
        assert.equal(
            interval(['inbox-info']),
            60000,
            'the inbox count returns to one minute when the socket drops',
        );
        assert.equal(
            interval(['notifications-count']),
            30000,
            'the notifications count returns to thirty seconds',
        );
    } finally {
        await view.close();
    }
});

test('a reconnect and a window becoming visible each ask the server once; a drop asks nothing', async () => {
    const socket = new FakeSocket();
    const asks = { network: 0 };
    function CatchUp() {
        rq.useQuery({
            queryKey: ['inbox-info'],
            queryFn: () => {
                asks.network += 1;
                return Promise.resolve({ count: 1 });
            },
            staleTime: 0,
            refetchOnWindowFocus: true,
        });
        useRealtimeCatchUp(socket);
        return null;
    }
    const view = await mount(CatchUp);
    const settle = () => act(async () => new Promise((resolve) => setTimeout(resolve, 10)));
    const setVisibility = async (state) => {
        Object.defineProperty(dom.window.document, 'visibilityState', {
            configurable: true,
            value: state,
        });
        await act(async () =>
            dom.window.document.dispatchEvent(
                new dom.window.Event('visibilitychange', { bubbles: true }),
            ),
        );
        await settle();
    };
    try {
        await settle();
        const start = asks.network;
        assert.equal(start, 1, 'the query makes its first read on mount');

        await act(async () => socket.emit('connect'));
        await settle();
        assert.equal(asks.network, start, 'the first connection asks for nothing extra');

        await act(async () => socket.emit('disconnect'));
        await settle();
        assert.equal(
            asks.network,
            start,
            'a drop asks for nothing; the counts return to their usual pace',
        );

        await act(async () => socket.emit('connect'));
        await settle();
        assert.equal(asks.network, start + 1, 'a reconnect asks the server once');

        await setVisibility('hidden');
        assert.equal(asks.network, start + 1, 'a hidden window asks for nothing');

        await setVisibility('visible');
        assert.equal(asks.network, start + 2, 'a window that becomes visible asks the server once');
    } finally {
        await view.close();
    }
});

test('a window that becomes visible asks once even when the data is still fresh', async () => {
    const socket = new FakeSocket();
    const asks = { network: 0 };
    function CatchUp() {
        rq.useQuery({
            queryKey: ['inbox-info'],
            queryFn: () => {
                asks.network += 1;
                return Promise.resolve({ count: 1 });
            },
            staleTime: Infinity,
            refetchOnWindowFocus: true,
        });
        useRealtimeCatchUp(socket);
        return null;
    }
    const view = await mount(CatchUp);
    try {
        await act(async () => new Promise((resolve) => setTimeout(resolve, 10)));
        const start = asks.network;
        Object.defineProperty(dom.window.document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
        await act(async () => {
            dom.window.document.dispatchEvent(
                new dom.window.Event('visibilitychange', { bubbles: true }),
            );
            await new Promise((resolve) => setTimeout(resolve, 10));
        });
        assert.equal(
            asks.network,
            start + 1,
            'the hook asks once, since nothing else would for fresh data',
        );
    } finally {
        await view.close();
    }
});

test('the four pollers and the realtime bridge use the shared policy', async () => {
    const read = (file) => readFile(src(file), 'utf8');
    const pollers = [
        'shared/components/sidebar/useSidebarCounts.ts',
        'features/messaging/pages/Messages.tsx',
        'features/messaging/components/QuickMessagesWidget.tsx',
        'features/messaging/components/QuickMessagesShellLauncher.tsx',
    ];
    for (const file of pollers) {
        const text = await read(file);
        assert.match(
            text,
            /refetchInterval: pollingInterval\(connected, \d+\)/,
            `${file} uses the shared interval`,
        );
        assert.doesNotMatch(text, /refetchInterval: \d+,/, `${file} keeps no fixed interval`);
    }
    assert.match(await read('shared/realtime/RealtimeBridge.tsx'), /useRealtimeCatchUp\(socket\);/);
});
