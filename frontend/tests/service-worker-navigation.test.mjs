// Runs the real service worker (src/sw.ts) over stand-ins for a worker's globals, and dispatches the
// events a browser sends: activation, then a page navigation. The stand-in browser starts the
// preloaded response only while navigation preload is enabled, as a browser does.
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { after, afterEach, test } from 'node:test';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';

const FRONTEND = join(dirname(fileURLToPath(import.meta.url)), '..');
const GLOBALS = ['self', 'location', 'caches', 'FetchEvent', 'fetch'];
const original = Object.fromEntries(GLOBALS.map((name) => [name, globalThis[name]]));
const workDir = mkdtempSync(join(tmpdir(), 'iarf-sw-navigation-'));

after(() => {
    rmSync(workDir, { recursive: true, force: true });
});

afterEach(() => {
    for (const name of GLOBALS) {
        if (original[name] === undefined) delete globalThis[name];
        else globalThis[name] = original[name];
    }
});

async function bundleWorker() {
    const result = await build({
        entryPoints: [join(FRONTEND, 'src/sw.ts')],
        bundle: true,
        format: 'esm',
        platform: 'browser',
        target: 'es2020',
        write: false,
        logLevel: 'silent',
        define: { 'process.env.NODE_ENV': '"production"' },
    });
    return result.outputFiles[0].text;
}

const WORKER_SOURCE = await bundleWorker();

// `preload` is the browser's navigation preload manager, or undefined where the browser has none.
async function startWorker({ preload, refuseEnable = false }) {
    const listeners = { activate: [], fetch: [] };
    const state = { enabled: false, enableCalls: 0, claims: 0, networkRequests: [] };
    const navigationPreload =
        preload === undefined
            ? undefined
            : {
                  enable: async () => {
                      state.enableCalls += 1;
                      if (refuseEnable) throw new Error('navigation preload refused');
                      state.enabled = true;
                  },
              };
    globalThis.self = {
        __WB_MANIFEST: [],
        location: new URL('https://iarf.test/service-worker.js'),
        registration: { navigationPreload },
        clients: {
            claim: async () => {
                state.claims += 1;
            },
            matchAll: async () => [],
            openWindow: async () => null,
        },
        skipWaiting() {},
        addEventListener(type, handler) {
            if (listeners[type]) listeners[type].push(handler);
        },
    };
    globalThis.location = globalThis.self.location;
    const cache = {
        keys: async () => [],
        put: async () => {},
        match: async () => undefined,
        addAll: async () => {},
        delete: async () => false,
    };
    globalThis.caches = {
        keys: async () => [],
        delete: async () => true,
        match: async () => undefined,
        open: async () => cache,
    };
    globalThis.self.caches = globalThis.caches;
    globalThis.FetchEvent = class FetchEvent {};
    globalThis.fetch = async (request) => {
        state.networkRequests.push(String(request.url ?? request));
        return new Response('from the network');
    };

    // Each start evaluates the bundle afresh: the query string makes a new module instance.
    const file = join(workDir, 'sw.mjs');
    writeFileSync(file, WORKER_SOURCE);
    await import(`${pathToFileURL(file).href}?start=${Math.random()}`);

    const activation = [];
    for (const handler of listeners.activate) {
        handler({ waitUntil: (promise) => activation.push(promise) });
    }
    await Promise.all(activation);
    return { state, listeners };
}

// A page navigation as the browser makes it: the preload is there only while navigation preload is on.
async function navigate({ state, listeners }, path) {
    const event = new globalThis.FetchEvent();
    // The Request constructor refuses mode 'navigate', so the browser's value is set on the instance.
    const request = new Request(`https://iarf.test${path}`);
    Object.defineProperty(request, 'mode', { value: 'navigate' });
    event.request = request;
    event.preloadResponse = Promise.resolve(
        state.enabled ? new Response('preloaded page') : undefined,
    );
    let answer;
    event.respondWith = (promise) => {
        answer = promise;
    };
    event.waitUntil = () => {};
    for (const handler of listeners.fetch) handler(event);
    assert.ok(answer, 'the worker answers the navigation');
    return (await answer).text();
}

test('the worker turns navigation preload on when it activates, so the page request need not wait for it', async () => {
    const worker = await startWorker({ preload: {} });
    assert.equal(worker.state.enableCalls, 1);
    assert.equal(worker.state.enabled, true);
    assert.equal(worker.state.claims, 1);

    const body = await navigate(worker, '/network/');
    assert.equal(body, 'preloaded page');
    assert.deepEqual(worker.state.networkRequests, []);
});

test('a browser without navigation preload still activates and fetches the page itself', async () => {
    const worker = await startWorker({ preload: undefined });
    assert.equal(worker.state.claims, 1);
    assert.equal(await navigate(worker, '/network/'), 'from the network');
    assert.equal(worker.state.networkRequests.length, 1);
});

test('a refused navigation preload does not stop the worker from activating', async () => {
    const worker = await startWorker({ preload: {}, refuseEnable: true });
    assert.equal(worker.state.enableCalls, 1);
    assert.equal(worker.state.claims, 1);
    assert.equal(await navigate(worker, '/network/'), 'from the network');
});
