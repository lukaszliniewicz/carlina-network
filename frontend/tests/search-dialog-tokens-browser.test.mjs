import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The search dialog on a page whose theme has not loaded the shared appearance tokens loads the token sheet itself,
// and the dialog then resolves its tokens. On a page that already has the sheet, the dialog adds nothing.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const tokensFile = path.join(
    root,
    '..',
    'wp-content',
    'plugins',
    'iarf-network',
    'inc',
    'appearance-v1',
    'tokens.css',
);
const SENTINEL = '--iarf-appearance-link';
let directory, server, browser, origin;

const entry = `
import './src/search/search-bootstrap';
import { openSearchDialog } from './src/search/search-dialog';
document.getElementById('open').addEventListener('click', () => void openSearchDialog({}));
`;

const page = (sheet) =>
    `<!doctype html><html lang="en"><head>${sheet}<link rel="stylesheet" href="/main.css"></head><body><button id="open" type="button">Search</button><script>${wpI18nStubScript}window.IARF_Settings={root:location.origin+'/wp-json/',app_root:'/network'};window.IARF_Search_Settings={root:location.origin+'/wp-json/',app_root:'/network',appearance_tokens_url:location.origin+'/tokens.css'};</script><script type="module" src="/main.js"></script></body></html>`;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-search-tokens-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'search-tokens-entry.ts',
            resolveDir: root,
            loader: 'ts',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        loader: { '.css': 'css' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else if (req.url === '/main.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(path.join(directory, 'main.css')).catch(() => ''));
        } else if (req.url === '/tokens.css') {
            res.setHeader('Content-Type', 'text/css');
            res.end(await readFile(tokensFile));
        } else if (req.url === '/plain') {
            res.setHeader('Content-Type', 'text/html');
            res.end(page(''));
        } else if (req.url === '/themed') {
            res.setHeader('Content-Type', 'text/html');
            res.end(page('<link rel="stylesheet" href="/tokens.css">'));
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
    if (directory) await rm(directory, { recursive: true, force: true });
});

const resolvedTokenSource = `getComputedStyle(document.querySelector('.iarf-network-search')).getPropertyValue('${SENTINEL}').trim()`;

test('a page without the shared tokens gets the token sheet, and the dialog resolves them', async () => {
    const tab = await browser.newPage();
    try {
        await tab.goto(`${origin}/plain`, { waitUntil: 'load' });
        await tab.click('#open');
        await tab.waitForSelector('link[data-iarf-search-tokens]', {
            state: 'attached',
            timeout: 5000,
        });
        await tab.waitForFunction(`${resolvedTokenSource} !== ''`, null, { timeout: 5000 });
        assert.equal(await tab.locator('link[data-iarf-search-tokens]').count(), 1);
    } finally {
        await tab.close();
    }
});

test('a page that already has the shared tokens gets no extra sheet', async () => {
    const tab = await browser.newPage();
    try {
        await tab.goto(`${origin}/themed`, { waitUntil: 'load' });
        await tab.click('#open');
        await tab.waitForFunction(`${resolvedTokenSource} !== ''`, null, { timeout: 5000 });
        assert.equal(await tab.locator('link[data-iarf-search-tokens]').count(), 0);
    } finally {
        await tab.close();
    }
});
