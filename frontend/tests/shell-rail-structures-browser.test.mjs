import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';

// The sidebar rail's room on two page structures: an IARF-shaped page, whose .content-area wrapper carries the margin,
// and a neutral page without the wrapper, which gets the room from the body.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let server, browser, origin, chromeCss;

const shell = (head, body) =>
    `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/chrome.css"><style>body { margin: 0; }</style>${head}</head>${body}</html>`;

const pages = {
    '/iarf': shell(
        '',
        '<body class="has-app-sidebar"><div class="content-area"><p id="content">Content</p></div></body>',
    ),
    '/neutral': shell(
        '',
        '<body class="has-app-sidebar"><header id="head">Header</header><main id="content">Content</main></body>',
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

test('an IARF-shaped page keeps its margin and gets no body padding', async () => {
    const tab = await open('/iarf', 1280, 800);
    try {
        const result = await tab.evaluate(() => ({
            bodyPadding: getComputedStyle(document.body).paddingLeft,
            contentLeft: document.getElementById('content').getBoundingClientRect().left,
        }));
        assert.equal(result.bodyPadding, '0px');
        assert.equal(result.contentLeft, 84);
    } finally {
        await tab.close();
    }
});

test('a neutral page without a .content-area wrapper leaves the rail clear', async () => {
    const tab = await open('/neutral', 1280, 800);
    try {
        const result = await tab.evaluate(() => ({
            bodyPadding: getComputedStyle(document.body).paddingLeft,
            headerLeft: document.getElementById('head').getBoundingClientRect().left,
        }));
        assert.equal(result.bodyPadding, '84px');
        assert.equal(result.headerLeft, 84);
    } finally {
        await tab.close();
    }
});
