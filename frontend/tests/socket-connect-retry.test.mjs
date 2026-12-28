import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { after, afterEach, before, beforeEach, mock, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM } from 'jsdom';
import React, { act } from 'react';

// The realtime provider rendered from its real component. The token call and socket.io are
// stand-ins: the relay refuses a connection that carries no token, as the server does, and
// socket.io keeps retrying on its own only when it did not refuse. Timers are recorded, so
// each pause can be read and then run.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const previousGlobals = new Map();
let dom, ui, root, createRoot, sockets, timers, nextTimerId, tokenCall, probe;

class FakeSocket {
    constructor(options) {
        this.options = options;
        this.handlers = new Map();
        this.connected = false;
        this.active = true;
        this.connects = 0;
        this.io = { on() {} };
    }
    on(event, handler) {
        this.handlers.set(event, handler);
        return this;
    }
    emit() {}
    connect() {
        this.connects += 1;
        this.active = true;
        this.options.auth((payload) => {
            if (payload.token) {
                this.connected = true;
                this.handlers.get('connect')?.();
            } else {
                this.active = false;
                this.handlers.get('connect_error')?.(new Error('Token refused'));
            }
        });
    }
    disconnect() {
        this.connected = false;
    }
    close() {
        this.connected = false;
    }
}

const failingToken = async () => {
    throw Object.assign(new Error('Network Error'), { kind: 'offline' });
};

const Probe = () => {
    probe = React.useContext(ui.SocketContext);
    return null;
};

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `export { SocketProvider } from './src/shared/context/SocketContext.tsx';
                export { SocketContext } from './src/shared/context/socketContextState.ts';`,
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
                    builder.onResolve({ filter: /^socket\.io-client$/ }, () => ({
                        path: 'socket.io-client',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/api\/client$/ }, () => ({
                        path: 'api-client',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/feedback$/ }, () => ({
                        path: 'feedback',
                        namespace: 'stand-in',
                    }));
                    builder.onResolve({ filter: /^@\/shared\/i18n\/wordpress$/ }, () => ({
                        path: 'wordpress',
                        namespace: 'stand-in',
                    }));
                    builder.onLoad({ filter: /.*/, namespace: 'stand-in' }, ({ path: name }) => ({
                        loader: 'js',
                        contents: {
                            'socket.io-client': `export const io = (...args) => globalThis.socketIoStandIn(...args);`,
                            'api-client': `export default { post: (...args) => globalThis.tokenCallStandIn(...args) };
                                export const getApiFailure = (error) => ({ kind: error.kind ?? 'offline', status: error.status ?? 0 });`,
                            feedback: `export const toast = { message() {}, error() {}, success() {} };`,
                            wordpress: `export const __ = (text) => text;`,
                        }[name],
                    }));
                },
            },
        ],
    });
    dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', {
        url: 'https://members.invalid/network/activity',
    });
    const globals = {
        window: dom.window,
        document: dom.window.document,
        HTMLElement: dom.window.HTMLElement,
        IS_REACT_ACT_ENVIRONMENT: true,
        socketIoStandIn: (url, options) => {
            const socket = new FakeSocket(options);
            sockets.push(socket);
            return socket;
        },
        tokenCallStandIn: (...args) => tokenCall(...args),
    };
    for (const [name, value] of Object.entries(globals)) {
        previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name));
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    }
    dom.window.IARF_Settings = {
        approval_status: 'approved',
        user_id: 7,
        socket_url: 'https://relay.members.invalid',
    };
    dom.window.setTimeout = (fn, ms) => {
        nextTimerId += 1;
        timers.push({ id: nextTimerId, fn, ms });
        return nextTimerId;
    };
    dom.window.clearTimeout = (id) => {
        const index = timers.findIndex((timer) => timer.id === id);
        if (index >= 0) timers.splice(index, 1);
    };
    ({ createRoot } = require('react-dom/client'));
    const module = { exports: {} };
    new Function('require', 'module', 'exports', compiled.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ui = module.exports;
});

beforeEach(() => {
    sockets = [];
    timers = [];
    nextTimerId = 0;
    tokenCall = failingToken;
    mock.method(Math, 'random', () => 0.999999);
    dom.window.document.body.innerHTML = '<div id="root"></div>';
});

afterEach(async () => {
    await act(() => root?.unmount());
    root = null;
    mock.restoreAll();
});

after(() => {
    dom?.window.close();
    for (const [name, descriptor] of previousGlobals) {
        if (descriptor) Object.defineProperty(globalThis, name, descriptor);
        else delete globalThis[name];
    }
});

const flush = () => act(() => new Promise((resolve) => setTimeout(resolve, 0)));

async function render() {
    root = createRoot(dom.window.document.getElementById('root'));
    await act(() =>
        root.render(React.createElement(ui.SocketProvider, null, React.createElement(Probe))),
    );
    await flush();
}

async function runNextTimer() {
    assert.equal(timers.length, 1, 'one retry is pending');
    const [timer] = timers.splice(0, 1);
    await act(() => timer.fn());
    await flush();
}

test('a refused connection is tried again, with pauses that grow to two minutes', async () => {
    await render();
    assert.equal(probe.realtimeStatus, 'reconnecting');
    const pauses = [];
    for (let attempt = 0; attempt < 8; attempt += 1) {
        assert.equal(timers.length, 1);
        pauses.push(timers[0].ms);
        await runNextTimer();
    }
    assert.deepEqual(pauses, [2000, 4000, 8000, 16000, 32000, 64000, 120000, 120000]);
    assert.equal(sockets[0].connects, 9);
});

test('the first try the relay accepts connects, and no further try is pending', async () => {
    await render();
    await runNextTimer();
    tokenCall = async () => ({ data: { token: 'member-token' } });
    await runNextTimer();
    assert.equal(probe.realtimeStatus, 'connected');
    assert.equal(timers.length, 0);
});

test('leaving the page stops the retries', async () => {
    await render();
    assert.equal(timers.length, 1);
    await act(() => root.unmount());
    root = null;
    assert.equal(timers.length, 0);
});

test('a connection error that socket.io retries by itself is left to it', async () => {
    tokenCall = async () => ({ data: { token: 'member-token' } });
    await render();
    assert.equal(probe.realtimeStatus, 'connected');
    sockets[0].active = true;
    await act(() => sockets[0].handlers.get('connect_error')(new Error('transport close')));
    assert.equal(timers.length, 0);
});

test('an ended session is not retried, since the notice offers to sign in again', async () => {
    tokenCall = async () => {
        throw Object.assign(new Error('Unauthorized'), { kind: 'session', status: 401 });
    };
    await render();
    assert.equal(sockets[0].connected, false);
    assert.equal(timers.length, 0);
});
