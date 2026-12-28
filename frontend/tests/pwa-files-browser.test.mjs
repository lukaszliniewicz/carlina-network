import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// The PWA install bridge and the service worker registration were inline on every
// page (18 KB); since December 2026 they are cached files loaded with `defer`. These
// pages are what PHP prints: the inline catcher keeps an install prompt that arrives
// before the deferred bridge has run, and the bridge must still be ready before the
// app's modules start.

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const pluginRoot = path.join(repositoryRoot, 'wp-content/plugins/iarf-network');
const plugin = readFileSync(path.join(pluginRoot, 'iarf-network.php'), 'utf8');
const catcher = JSON.parse(
    plugin.match(
        /wp_print_inline_script_tag\(\s*("window\.addEventListener\('beforeinstallprompt'[^\n]*"),\n/,
    )[1],
);
const bridge = readFileSync(path.join(pluginRoot, 'assets/pwa/install-bridge.js'), 'utf8');
const serviceWorkerClient = readFileSync(
    path.join(pluginRoot, 'assets/pwa/service-worker-client.js'),
    'utf8',
);

// A prompt event as Chromium shapes it; the page records what happened to it.
const earlyPrompt = `<script>
window.fixture = { prompted: 0 };
var event = new Event('beforeinstallprompt', { cancelable: true });
event.prompt = function () { window.fixture.prompted += 1; return Promise.resolve(); };
event.userChoice = Promise.resolve({ outcome: 'accepted' });
window.dispatchEvent(event);
window.fixture.earlyPrevented = event.defaultPrevented;
window.fixture.bridgeAtDispatch = !!window.IARF_PWA;
</script>`;
// Like the app: a module that reads the bridge as soon as it runs.
const appModule = `<script type="module">
window.fixture = window.fixture || {};
window.fixture.atModuleStart = window.IARF_PWA ? window.IARF_PWA.getState() : null;
</script>`;

const pages = {
    '/early': `<!doctype html><html lang="en"><head><script>${catcher}</script><script src="/install-bridge.js" defer></script></head><body>${earlyPrompt}${appModule}</body></html>`,
    '/plain': `<!doctype html><html lang="en"><head><script>${catcher}</script><script src="/install-bridge.js" defer></script></head><body>${appModule}</body></html>`,
};

let server, browser, origin;
before(async () => {
    server = createServer((req, res) => {
        const pathname = new URL(req.url, 'http://localhost').pathname;
        res.setHeader('Cache-Control', 'no-store');
        if (pathname === '/install-bridge.js' || pathname === '/service-worker-client.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(pathname === '/install-bridge.js' ? bridge : serviceWorkerClient);
        } else if (pathname === '/service-worker.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end("self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));");
        } else if (pathname === '/worker-page') {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><body><h1>Page</h1><script id="iarf-network-pwa-service-worker" src="/service-worker-client.js" defer data-service-worker-url="${origin}/service-worker.js" data-fallback-prompt="true"></script></body></html>`,
            );
        } else if (pages[pathname]) {
            res.setHeader('Content-Type', 'text/html');
            res.end(pages[pathname]);
        } else {
            res.statusCode = 404;
            res.end();
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

const open = async (pathname) => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${origin}${pathname}`);
    await page.waitForFunction(() => window.fixture && 'atModuleStart' in window.fixture);
    return { page, errors };
};

test('an install prompt that arrives before the deferred bridge is kept for it', async () => {
    const { page, errors } = await open('/early');
    const fixture = await page.evaluate(() => window.fixture);
    assert.equal(fixture.bridgeAtDispatch, false, 'the prompt arrived before the bridge ran');
    assert.equal(fixture.earlyPrevented, true, 'the browser banner stays suppressed');
    assert.equal(fixture.atModuleStart?.isInstallable, true, 'the app sees the prompt');
    assert.equal(fixture.atModuleStart?.installMode, 'native');

    const result = await page.evaluate(() => window.IARF_PWA.install());
    assert.deepEqual(
        { prompted: result.prompted, outcome: result.outcome },
        { prompted: true, outcome: 'accepted' },
    );
    assert.equal(await page.evaluate(() => window.fixture.prompted), 1);

    // Once the bridge runs it owns later prompts and tells the app.
    const later = await page.evaluate(() => {
        let announced = false;
        window.addEventListener('iarf-pwa-installable', () => (announced = true));
        const event = new Event('beforeinstallprompt', { cancelable: true });
        event.prompt = () => Promise.resolve();
        window.dispatchEvent(event);
        return {
            announced,
            prevented: event.defaultPrevented,
            installable: window.IARF_PWA.getState().isInstallable,
        };
    });
    assert.deepEqual(later, { announced: true, prevented: true, installable: true });
    assert.deepEqual(errors, []);
    await page.close();
});

test('without a prompt the bridge offers the manual route, ready before the app', async () => {
    const { page, errors } = await open('/plain');
    const state = await page.evaluate(() => window.fixture.atModuleStart);
    assert.equal(state?.isInstallable, false);
    assert.equal(state?.isInstalled, false);
    assert.equal(state?.installMode, 'manual');
    assert.equal(await page.evaluate(() => window.IARF_PWA.__bridgeVersion), '1.1.0');
    assert.deepEqual(errors, []);
    await page.close();
});

test('the service worker client registers the worker the page names', async () => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const registered = page.waitForEvent('console', (message) =>
        message.text().startsWith('SW Registered'),
    );
    await page.goto(`${origin}/worker-page`);
    await registered;
    const scope = await page.evaluate(async () => {
        const registration = await navigator.serviceWorker.ready;
        return { script: registration.active.scriptURL, scope: registration.scope };
    });
    assert.deepEqual(scope, { script: `${origin}/service-worker.js`, scope: `${origin}/` });
    assert.deepEqual(errors, []);
    await page.close();
});
