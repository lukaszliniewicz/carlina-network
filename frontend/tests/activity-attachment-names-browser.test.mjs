import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, readdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-attachment-names-'));
    await build({
        entryPoints: [path.join(root, 'e2e/harness/activity-attachment-names.tsx')],
        bundle: true,
        minify: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    const assets = path.join(root, 'dist/assets');
    const names = (await readdir(assets)).filter(
        (name) => name.endsWith('.css') && !name.startsWith('shell-'),
    );
    assert.ok(names.length, 'build Network CSS before running browser checks');
    server = createServer(async (req, res) => {
        try {
            const url = new URL(req.url, 'http://fixture');
            if (url.pathname === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            if (url.pathname.startsWith('/css/') && names.includes(path.basename(url.pathname))) {
                res.setHeader('Content-Type', 'text/css');
                res.end(await readFile(path.join(assets, path.basename(url.pathname))));
                return;
            }
            if (url.pathname !== '/') {
                res.statusCode = 404;
                res.end();
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            // An intentionally conflicting theme reset exercises the shared button contract.
            res.end(
                `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1">${names.map((name) => `<link rel="stylesheet" href="/css/${name}">`).join('')}<style>:root { --iarf-color-primary: #246fbd; } button { font-family: serif; font-size: 19px; font-weight: 700; }</style></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script type="module" src="/main.js"></script></body></html>`,
            );
        } catch (error) {
            res.statusCode = 500;
            res.end(String(error));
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

for (const width of [390, 1280]) {
    test(`attachment name can be edited and retained at ${width}px`, async () => {
        const page = await browser.newPage({ viewport: { width, height: 850 } });
        try {
            await page.goto(origin);
            const input = page.getByRole('textbox', { name: 'Display name' });
            await input.waitFor();
            assert.equal(await input.inputValue(), 'meeting-agenda.pdf');
            await input.fill('Meeting agenda — September');
            await page.getByRole('button', { name: 'Save Changes' }).click();
            const link = page.getByRole('link', { name: /Meeting agenda — September/ });
            await link.waitFor();
            assert.equal(await link.getAttribute('href'), '/protected-file');
            await page.getByRole('button', { name: 'Edit again' }).click();
            assert.equal(await input.inputValue(), 'Meeting agenda — September');
            const dimensions = await input.evaluate((el) => ({
                width: el.getBoundingClientRect().width,
                right: el.getBoundingClientRect().right,
                screen: window.innerWidth,
            }));
            assert.ok(dimensions.width > 90 && dimensions.right <= dimensions.screen);
            await page.screenshot({
                path: `/tmp/iarf-attachment-names-${width}.png`,
                fullPage: true,
            });
            await page
                .getByRole('button', { name: 'Remove Meeting agenda — September', exact: true })
                .click();
            assert.equal(await input.count(), 0);
        } finally {
            await page.close();
        }
    });
}
