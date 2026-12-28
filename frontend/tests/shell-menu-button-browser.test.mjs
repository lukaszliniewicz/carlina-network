import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The logged-in shell's menu button on a phone, on an ordinary page. The shell is printed after the footer, so the
// button is pinned to stay in reach without scrolling.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let server, browser, origin, chromeCss;

const shell = (head, body) =>
    `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/chrome.css"><style>body { margin: 0; }</style>${head}</head>${body}</html>`;

const pages = {
    '/neutral-phone': shell(
        // The phone display rule for the toggle comes from the shared appearance sheet; this mirrors it.
        '<style>@media (max-width: 1023px) { .network-navigation-toggle { display: block; } }</style>',
        '<body class="has-app-sidebar"><header>Header</header><main style="height: 3000px">Long page</main>' +
            '<footer>Footer</footer><div id="iarf-network-shell-root">' +
            '<button id="menu" class="network-navigation-toggle" type="button">User navigation</button></div></body>',
    ),
};

before(async () => {
    const built = await build({
        entryPoints: [path.join(root, 'src/styles/network-shell-chrome.css')],
        bundle: true,
        write: false,
        logLevel: 'silent',
    });
    chromeCss = built.outputFiles[0].text;
    server = createServer((req, res) => {
        if (req.url === '/chrome.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(chromeCss);
        } else if (pages[req.url]) {
            res.setHeader('Content-Type', 'text/html');
            res.end(pages[req.url]);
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

async function open(pathname, width, height) {
    const tab = await browser.newPage({ viewport: { width, height } });
    await tab.goto(`${origin}${pathname}`, { waitUntil: 'load' });
    return tab;
}

test('on a phone the footer-printed menu button is in view without scrolling', async () => {
    const tab = await open('/neutral-phone', 375, 667);
    try {
        const result = await tab.evaluate(() => {
            const button = document.getElementById('menu');
            const rect = button.getBoundingClientRect();
            return {
                position: getComputedStyle(button).position,
                top: rect.top,
                bottom: rect.bottom,
                viewportHeight: window.innerHeight,
            };
        });
        assert.equal(result.position, 'fixed');
        assert.ok(
            result.top >= 0 && result.bottom <= result.viewportHeight,
            JSON.stringify(result),
        );
    } finally {
        await tab.close();
    }
});
