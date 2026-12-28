import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { JSDOM, VirtualConsole } from 'jsdom';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The app's side of a worker update: the real usePWAUpdate over a stand-in container. A new
// worker claims every open tab, so a tab may only reload when its own member asked for it.

const require = createRequire(import.meta.url);
const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

let usePWAUpdate;
let dom;
const reloads = [];

before(async () => {
    const virtualConsole = new VirtualConsole();
    virtualConsole.on('jsdomError', (error) => {
        if (/navigation/i.test(error.message)) reloads.push(error.message);
    });
    dom = new JSDOM('<!doctype html><div id="root"></div>', {
        url: 'https://members.invalid/network/',
        pretendToBeVisual: true,
        virtualConsole,
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    globalThis.CustomEvent = dom.window.CustomEvent;
    Object.defineProperty(globalThis, 'navigator', {
        value: dom.window.navigator,
        configurable: true,
    });
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    installWpI18nStub();

    const bundle = await build({
        entryPoints: [path.join(frontend, 'src/shared/hooks/usePWA.ts')],
        bundle: true,
        write: false,
        format: 'cjs',
        platform: 'node',
        external: ['react'],
        alias: { '@': path.join(frontend, 'src') },
        plugins: [
            {
                name: 'without-push',
                setup(plugin) {
                    plugin.onLoad({ filter: /usePushSubscription\.ts$/ }, () => ({
                        contents: 'export const usePushSubscription = () => ({});',
                    }));
                },
            },
        ],
    });
    const module = { exports: {} };
    new Function('require', 'module', 'exports', bundle.outputFiles[0].text)(
        require,
        module,
        module.exports,
    );
    ({ usePWAUpdate } = module.exports);
});

after(() => dom.window.close());

function fakeWorker(state, buildId) {
    return {
        state,
        scriptURL: 'https://members.invalid/service-worker.js',
        sent: [],
        postMessage(message, transfer = []) {
            this.sent.push(message.type);
            transfer[0]?.postMessage({
                type: 'IARF_BUILD_ID',
                requestId: message.requestId,
                buildId,
            });
        },
        addEventListener() {},
        removeEventListener() {},
    };
}

async function openTab({ waiting = null } = {}) {
    reloads.length = 0;
    const container = new dom.window.EventTarget();
    const active = fakeWorker('activated', 'current');
    const registration = Object.assign(new dom.window.EventTarget(), {
        installing: null,
        waiting,
        active,
    });
    Object.assign(container, { controller: active, ready: Promise.resolve(registration) });
    Object.defineProperty(dom.window.navigator, 'serviceWorker', {
        value: container,
        configurable: true,
    });
    dom.window.IARF_PWA_WAITING_WORKER = null;

    const seen = {};
    const root = createRoot(document.getElementById('root'));
    const Tab = () => {
        Object.assign(seen, usePWAUpdate());
        return null;
    };
    await act(async () => root.render(React.createElement(Tab)));
    const arrives = (worker) =>
        act(async () => {
            window.dispatchEvent(
                new CustomEvent('iarf-pwa-update-available', {
                    detail: { worker, initial: false },
                }),
            );
            await new Promise((resolve) => setTimeout(resolve, 20));
        });
    const handsOver = (worker) =>
        act(async () => {
            worker.state = 'activated';
            container.controller = worker;
            container.dispatchEvent(new dom.window.Event('controllerchange'));
        });
    return { seen, arrives, handsOver, close: () => act(async () => root.unmount()) };
}

test('a tab stays as it is when another tab hands over to the new worker', async () => {
    const waiting = fakeWorker('installed', 'next');
    const tab = await openTab({ waiting });

    Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
    document.dispatchEvent(new window.Event('visibilitychange'));
    assert.deepEqual(waiting.sent, [], 'looking at another tab applies nothing');

    await tab.handsOver(waiting);
    assert.equal(reloads.length, 0);

    window.dispatchEvent(new window.Event('pagehide'));
    assert.deepEqual(waiting.sent, ['SKIP_WAITING'], 'leaving the page does');
    await tab.close();
});

test('Reload waits for the new worker and then reloads this tab once', async () => {
    const tab = await openTab();
    const next = fakeWorker('installed', 'next');
    await tab.arrives(next);
    assert.equal(tab.seen.updateAvailable, true);

    await act(async () => tab.seen.reloadForUpdate());
    assert.ok(next.sent.includes('SKIP_WAITING'));
    assert.equal(reloads.length, 0);
    await tab.handsOver(next);
    assert.equal(reloads.length, 1);
    await tab.close();
});

test('Reload does not wait when another tab has already handed over', async () => {
    const tab = await openTab();
    const next = fakeWorker('installed', 'next');
    await tab.arrives(next);
    await tab.handsOver(next);
    assert.equal(tab.seen.updateAvailable, true, 'the offer stays');
    assert.equal(reloads.length, 0);

    await act(async () => tab.seen.reloadForUpdate());
    assert.equal(reloads.length, 1);
    await tab.close();
});
