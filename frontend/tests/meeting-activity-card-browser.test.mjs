import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Network 1.1.763 read the document labels before declaring them, so every feed
// holding a meeting post with documents failed to render.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-meeting-card-'));
    await build({
        entryPoints: [path.join(root, 'e2e/harness/meeting-activity-card.tsx')],
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        const url = new URL(req.url, 'http://fixture');
        if (url.pathname === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        if (url.pathname !== '/') {
            res.statusCode = 404;
            res.end();
            return;
        }
        res.setHeader('Content-Type', 'text/html');
        res.end(
            `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
        );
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

test('a meeting post with documents renders and lists each document', async () => {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    try {
        await page.goto(origin);
        const feed = page.getByRole('region', { name: 'Feed' });
        await feed.getByText('Council meeting').waitFor({ timeout: 5000 });
        await feed.getByRole('button', { name: /Documents/ }).click();
        assert.equal(
            await feed.getByRole('link', { name: /Agenda/ }).getAttribute('href'),
            'https://docs.example.org/agenda',
        );
        assert.equal(
            await feed.getByRole('link', { name: /Draft minutes/ }).getAttribute('href'),
            '/files/minutes.pdf',
        );
        assert.deepEqual(errors, []);
    } catch (error) {
        throw new Error(`${error.message}\npage errors: ${errors.join(' | ') || 'none'}`);
    } finally {
        await page.close();
    }
});
