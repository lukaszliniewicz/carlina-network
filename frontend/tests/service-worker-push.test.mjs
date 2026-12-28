// Runs the real service worker (src/sw.ts) over stand-ins for a worker's globals and sends it push messages.
// The picture of a notification is the app's own: the one the message names for the app, else the server's
// configuration, else the built one. The sender's photo, which chat and feed messages carry in `icon`, is never shown.
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { after, test } from 'node:test';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';

const FRONTEND = join(dirname(fileURLToPath(import.meta.url)), '..');
const GLOBALS = ['self', 'location', 'caches', 'fetch'];
const original = Object.fromEntries(GLOBALS.map((name) => [name, globalThis[name]]));
const workDir = mkdtempSync(join(tmpdir(), 'iarf-sw-push-'));
const BUILT_DIST = '/wp-content/plugins/iarf-network/frontend/dist/';
const APP_DIR = '/apps/example/';

after(() => {
    rmSync(workDir, { recursive: true, force: true });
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

// Starts the worker, with the server's configuration when given, and returns the notifications it shows for each push.
async function startWorker(config) {
    const listeners = {};
    const shown = [];
    globalThis.self = {
        IARF_WORKER_CONFIG: config,
        __WB_MANIFEST: [],
        location: new URL('https://example.test/service-worker.js'),
        registration: {
            navigationPreload: undefined,
            showNotification: async (title, options) => {
                shown.push({ title, options });
            },
        },
        clients: {
            claim: async () => {},
            matchAll: async () => [],
            openWindow: async () => null,
        },
        skipWaiting() {},
        addEventListener(type, handler) {
            (listeners[type] ??= []).push(handler);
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
    const file = join(workDir, 'sw.mjs');
    writeFileSync(file, WORKER_SOURCE);
    // Each start evaluates the bundle afresh: the query string makes a new module instance.
    await import(`${pathToFileURL(file).href}?start=${Math.random()}`);
    return {
        shown,
        async push(payload) {
            const waits = [];
            for (const handler of listeners.push ?? []) {
                handler({
                    data: { text: () => JSON.stringify(payload) },
                    waitUntil: (promise) => waits.push(promise),
                });
            }
            await Promise.all(waits);
            return shown.at(-1);
        },
    };
}

test('the sender photo in a chat message is not shown', async () => {
    const worker = await startWorker();
    const notice = await worker.push({
        title: 'New message',
        body: 'You have a new message.',
        icon: 'https://example.test/uploads/avatars/7/photo.jpg',
        url: '/network/messages/?thread_id=3',
    });
    assert.equal(notice.options.icon, `${BUILT_DIST}pwa-192.png`);
    assert.equal(notice.options.badge, `${BUILT_DIST}badge.png`);
    assert.equal(notice.options.body, 'You have a new message.');
});

test('the app picture and badge that a message names are shown', async () => {
    const worker = await startWorker();
    const notice = await worker.push({
        title: 'New message',
        icon: 'https://example.test/uploads/avatars/7/photo.jpg',
        app_icon: `${APP_DIR}pwa-192.png`,
        app_badge: 'https://example.test/apps/badge.png',
    });
    assert.equal(notice.options.icon, `${APP_DIR}pwa-192.png`);
    assert.equal(notice.options.badge, 'https://example.test/apps/badge.png');
});

test('an app picture that is no address gives the built one', async () => {
    const worker = await startWorker();
    for (const app_icon of [42, ['x'], '', '//elsewhere.test/a.png', 'javascript:alert(1)']) {
        const notice = await worker.push({ title: 'Malformed', app_icon });
        assert.equal(notice.options.icon, `${BUILT_DIST}pwa-192.png`);
    }
});

test('without a picture the message names, the server configuration gives the app picture and badge', async () => {
    const worker = await startWorker({
        siteBase: '/',
        distBase: BUILT_DIST,
        appIcon: `${APP_DIR}pwa-192.png`,
        appBadge: `${APP_DIR}badge.png`,
    });
    const notice = await worker.push({
        title: 'New message',
        icon: 'https://example.test/uploads/avatars/7/photo.jpg',
    });
    assert.equal(notice.options.icon, `${APP_DIR}pwa-192.png`);
    assert.equal(notice.options.badge, `${APP_DIR}badge.png`);
});

test('a picture the message names comes before the server configuration', async () => {
    const worker = await startWorker({
        siteBase: '/',
        distBase: BUILT_DIST,
        appIcon: `${APP_DIR}pwa-192.png`,
        appBadge: `${APP_DIR}badge.png`,
    });
    const notice = await worker.push({
        title: 'New message',
        app_icon: 'https://example.test/apps/named-192.png',
    });
    assert.equal(notice.options.icon, 'https://example.test/apps/named-192.png');
    assert.equal(notice.options.badge, `${APP_DIR}badge.png`);
});

test('a picture that is no address gives the server configuration', async () => {
    const worker = await startWorker({
        siteBase: '/',
        distBase: BUILT_DIST,
        appIcon: `${APP_DIR}pwa-192.png`,
    });
    const notice = await worker.push({ title: 'Malformed', app_icon: 42 });
    assert.equal(notice.options.icon, `${APP_DIR}pwa-192.png`);
});

after(() => {
    for (const name of GLOBALS) {
        if (original[name] === undefined) delete globalThis[name];
        else globalThis[name] = original[name];
    }
});
