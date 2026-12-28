import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { JSDOM, VirtualConsole } from 'jsdom';

// The page side of a worker update, run from the plugin's real service-worker-client.js inside
// JSDOM. The service-worker container and the workers are stand-ins; the script, its timers and
// its events are the real ones. A waiting worker applies quietly, a new one asks once per build,
// Reload hands over and reloads, and a dismissed build stays dismissed.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const clientSource = await readFile(
    path.join(
        frontend,
        '..',
        'wp-content/plugins/iarf-network/assets/pwa/service-worker-client.js',
    ),
    'utf8',
);
const ORIGIN = 'https://members.invalid';
const SW_URL = `${ORIGIN}/wp-content/plugins/iarf-network/frontend/dist/sw.js`;
const DISMISSED_KEY = 'iarf-pwa-update-dismissed-build-v1';
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
// The fallback prompt waits 1.5 seconds before it paints.
const PROMPT_DELAY = 1800;

function fakeWorker(state, buildId, scriptURL = SW_URL) {
    const listeners = {};
    return {
        scriptURL,
        state,
        messages: [],
        postMessage(message, transfer = []) {
            this.messages.push(message);
            if (message?.type === 'IARF_GET_BUILD_ID' && transfer[0]) {
                transfer[0].postMessage({
                    type: 'IARF_BUILD_ID',
                    requestId: message.requestId,
                    buildId,
                });
            }
        },
        addEventListener(type, listener) {
            (listeners[type] ??= []).push(listener);
        },
        setState(next) {
            this.state = next;
            for (const listener of listeners.statechange ?? []) listener();
        },
    };
}

function fakeContainer({ controller = null, waiting = null } = {}) {
    const listeners = {};
    const registration = {
        installing: null,
        waiting,
        active: controller,
        update: () => Promise.resolve(),
        addEventListener(type, listener) {
            (listeners[`reg:${type}`] ??= []).push(listener);
        },
        emit(type) {
            for (const listener of listeners[`reg:${type}`] ?? []) listener();
        },
    };
    const lookups = [];
    return {
        controller,
        registration,
        registered: [],
        lookups,
        register(url, options) {
            this.registered.push({ url, options });
            return Promise.resolve(registration);
        },
        getRegistration(scope) {
            lookups.push(scope);
            return Promise.resolve(registration);
        },
        addEventListener(type, listener) {
            (listeners[type] ??= []).push(listener);
        },
        emit(type) {
            for (const listener of listeners[type] ?? []) listener();
        },
    };
}

async function openPage({
    controller,
    waiting = null,
    storage = {},
    promptStrings = null,
    workerUrl = SW_URL,
}) {
    const promptAttribute = promptStrings
        ? ` data-prompt-strings='${JSON.stringify(promptStrings)}'`
        : '';
    const container = fakeContainer({ controller, waiting });
    const navigations = [];
    const problems = [];
    const virtualConsole = new VirtualConsole();
    virtualConsole.on('jsdomError', (error) => {
        if (/navigation/i.test(error.message)) navigations.push(error.message);
        else problems.push(error.message);
    });
    virtualConsole.on('error', (message) => problems.push(String(message)));
    const dom = new JSDOM(
        `<!doctype html><html><body><script data-service-worker-url="${workerUrl}" data-fallback-prompt="true"${promptAttribute}>${clientSource}</script></body></html>`,
        {
            url: `${ORIGIN}/network/`,
            runScripts: 'dangerously',
            pretendToBeVisual: true,
            virtualConsole,
            beforeParse(window) {
                Object.defineProperty(window.navigator, 'serviceWorker', {
                    value: container,
                    configurable: true,
                });
                window.MessageChannel = MessageChannel;
                window.__updates = [];
                window.addEventListener('iarf-pwa-update-available', (event) =>
                    window.__updates.push(event.detail),
                );
                for (const [key, value] of Object.entries(storage)) {
                    window.localStorage.setItem(key, value);
                }
            },
        },
    );
    await wait(50);
    return { window: dom.window, container, navigations, problems, dom };
}

/** An update that arrives after the page has loaded, as the prompt expects. */
function arriveDuringSession(page) {
    const next = fakeWorker('installing', 'sw-v1-next');
    page.container.registration.installing = next;
    page.container.registration.emit('updatefound');
    next.setState('installed');
}

const prompt = (window) => window.document.querySelector('[data-iarf-update-reload]');
const sent = (worker, type) => worker.messages.filter((message) => message.type === type).length;

test('a worker already waiting at load is applied quietly when the page is hidden', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const waiting = fakeWorker('installed', 'sw-v1-next');
    const page = await openPage({ controller: active, waiting });
    await wait(PROMPT_DELAY);

    assert.equal(prompt(page.window), null, 'no prompt is painted');
    assert.equal(sent(waiting, 'IARF_GET_BUILD_ID'), 0, 'the build is not asked for');
    assert.equal(page.window.IARF_PWA_WAITING_WORKER, waiting, 'the app is told the worker waits');
    assert.equal(page.window.__updates[0].initial, true);
    assert.equal(sent(waiting, 'SKIP_WAITING'), 0, 'nothing is applied while the page is open');

    page.window.dispatchEvent(new page.window.Event('pagehide'));
    assert.equal(sent(waiting, 'SKIP_WAITING'), 1, 'the waiting worker is told to take over');
    assert.deepEqual(page.problems, []);
    page.dom.window.close();
});

test('looking at another tab neither applies the waiting worker nor reloads the page', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const waiting = fakeWorker('installed', 'sw-v1-next');
    const page = await openPage({ controller: active, waiting });
    Object.defineProperty(page.window.document, 'visibilityState', {
        value: 'hidden',
        configurable: true,
    });
    page.window.document.dispatchEvent(new page.window.Event('visibilitychange'));
    assert.equal(sent(waiting, 'SKIP_WAITING'), 0, 'the member comes back to the same page');

    // Another tab was closed or navigated, and the new worker claims every open tab.
    waiting.state = 'activated';
    page.container.controller = waiting;
    page.container.emit('controllerchange');
    assert.equal(page.navigations.length, 0, 'a page nobody asked to reload stays as it is');
    assert.deepEqual(page.problems, []);
    page.dom.window.close();
});

test('Reload works at once when another tab has already handed over to the new worker', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const page = await openPage({ controller: active });
    const next = fakeWorker('installing', 'sw-v1-next');
    page.container.registration.installing = next;
    page.container.registration.emit('updatefound');
    next.setState('installed');
    await wait(PROMPT_DELAY);

    next.setState('activated');
    page.container.controller = next;
    page.container.emit('controllerchange');
    assert.equal(page.navigations.length, 0, 'the page waits for its member');
    prompt(page.window).click();
    assert.equal(page.navigations.length, 1, 'and reloads when the member says so');
    page.dom.window.close();
});

test('an update that arrives during a session asks once, and Reload hands over and reloads', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const page = await openPage({ controller: active });
    const next = fakeWorker('installing', 'sw-v1-next');
    page.container.registration.installing = next;
    page.container.registration.emit('updatefound');
    next.setState('installed');
    await wait(PROMPT_DELAY);

    assert.equal(
        page.window.document.querySelectorAll('[data-iarf-update-reload]').length,
        1,
        'one prompt is shown',
    );
    assert.equal(sent(next, 'IARF_GET_BUILD_ID'), 1, 'the build identity is asked for once');
    assert.equal(page.window.__updates.at(-1).initial, false);

    prompt(page.window).click();
    assert.equal(sent(next, 'SKIP_WAITING'), 1, 'Reload tells the new worker to take over');
    assert.equal(page.navigations.length, 0, 'the page waits for the new worker to take control');

    next.state = 'activated';
    page.container.controller = next;
    page.container.emit('controllerchange');
    assert.equal(page.navigations.length, 1, 'the page reloads once the new worker controls it');
    assert.deepEqual(page.problems, []);
    page.dom.window.close();
});

test('Later remembers the build, and a later page stays quiet for it', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const page = await openPage({ controller: active });
    const next = fakeWorker('installing', 'sw-v1-next');
    page.container.registration.installing = next;
    page.container.registration.emit('updatefound');
    next.setState('installed');
    await wait(PROMPT_DELAY);

    page.window.document.querySelector('[data-iarf-update-later]').click();
    assert.equal(page.window.localStorage.getItem(DISMISSED_KEY), 'sw-v1-next');
    assert.equal(prompt(page.window), null, 'the prompt is removed');

    page.window.dispatchEvent(new page.window.Event('pagehide'));
    assert.equal(sent(next, 'SKIP_WAITING'), 1, 'the dismissed build is applied when hidden');
    page.dom.window.close();

    const later = await openPage({
        controller: fakeWorker('activated', 'sw-v1-current'),
        storage: { [DISMISSED_KEY]: 'sw-v1-next' },
    });
    const again = fakeWorker('installing', 'sw-v1-next');
    later.container.registration.installing = again;
    later.container.registration.emit('updatefound');
    again.setState('installed');
    await wait(PROMPT_DELAY);

    assert.equal(prompt(later.window), null, 'a dismissed build does not prompt again');
    later.window.dispatchEvent(new later.window.Event('pagehide'));
    assert.equal(sent(again, 'SKIP_WAITING'), 1, 'and it still applies when the page is hidden');
    assert.deepEqual(later.problems, []);
    later.dom.window.close();
});

test('the fallback prompt shows the words the page passes, as text', async () => {
    const words = {
        title: 'Update verfügbar',
        message: 'Eine neue Version ist bereit.',
        reload: 'Neu laden',
        later: 'Später',
        heading: 'Update <b>jetzt</b>',
        dismiss: 'Hinweis schließen',
    };
    const active = fakeWorker('activated', 'sw-v1-current');
    const page = await openPage({ controller: active, promptStrings: words });
    arriveDuringSession(page);
    await wait(PROMPT_DELAY);
    const button = prompt(page.window);
    assert.ok(button, 'the fallback prompt is shown');
    const toast = button.closest('[role="status"]');
    assert.equal(button.textContent.trim(), 'Neu laden');
    assert.equal(toast.querySelector('h4').textContent, 'Update <b>jetzt</b>');
    assert.equal(toast.querySelector('h4 b'), null, 'the heading is text, not markup');
    assert.equal(toast.querySelector('p').textContent, 'Eine neue Version ist bereit.');
    assert.equal(toast.querySelector('[data-iarf-update-later]').textContent.trim(), 'Später');
    assert.equal(
        toast.querySelector('[data-iarf-update-dismiss]').getAttribute('aria-label'),
        'Hinweis schließen',
    );
});

test('without words from the page the fallback prompt stays in English', async () => {
    const active = fakeWorker('activated', 'sw-v1-current');
    const page = await openPage({ controller: active });
    arriveDuringSession(page);
    await wait(PROMPT_DELAY);
    const button = prompt(page.window);
    assert.ok(button, 'the fallback prompt is shown');
    const toast = button.closest('[role="status"]');
    assert.equal(button.textContent.trim(), 'Reload');
    assert.equal(toast.querySelector('h4').textContent, 'Update Available');
    assert.equal(toast.querySelector('[data-iarf-update-later]').textContent.trim(), 'Later');
});

test('the worker registers for the site root: / at the root of the domain, its folder in a subdirectory', async () => {
    // The page names the worker at the site's own address, home_url('/service-worker.js').
    const atRoot = await openPage({ controller: null, workerUrl: `${ORIGIN}/service-worker.js` });
    assert.deepEqual(atRoot.container.lookups, ['/']);
    assert.equal(atRoot.container.registered.length, 1);
    assert.equal(atRoot.container.registered[0].options.scope, '/');

    const inBlog = await openPage({
        controller: null,
        workerUrl: `${ORIGIN}/blog/service-worker.js`,
    });
    assert.deepEqual(inBlog.container.lookups, ['/blog/']);
    assert.equal(inBlog.container.registered.length, 1);
    assert.equal(inBlog.container.registered[0].url, `${ORIGIN}/blog/service-worker.js`);
    assert.equal(inBlog.container.registered[0].options.scope, '/blog/');
    assert.equal(inBlog.container.registered[0].options.updateViaCache, 'none');
});
