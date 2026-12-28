import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// Print in a certificate shown in the page: the frame's print() must be allowed to open the print
// dialog. A sandboxed frame refuses print() silently unless allow-modals is set, so this checks the
// frame receives beforeprint and that no refusal is logged.

const frontend = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const certificate =
    '<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><h1>Certificate of completion</h1><p>Course</p></body></html>';
let browser, server, origin;

before(async () => {
    const compiled = await build({
        stdin: {
            contents: `import React from 'react';
import { createRoot } from 'react-dom/client';
import CertificateViewer from './src/features/lms/learning/CertificateViewer.tsx';
const html = ${JSON.stringify(certificate)};
createRoot(document.getElementById('root')).render(
    React.createElement(CertificateViewer, {
        title: 'Certificate',
        html,
        filename: 'certificate.html',
        onClose: () => {},
    }),
);`,
            resolveDir: frontend,
            loader: 'tsx',
        },
        bundle: true,
        write: false,
        platform: 'browser',
        format: 'iife',
        jsx: 'automatic',
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'empty' },
        logLevel: 'silent',
    });
    const script = compiled.outputFiles[0].text;
    const pageHtml = `<!doctype html><html lang="en"><head><meta charset="utf-8"><script>${wpI18nStubScript}</script></head><body><div id="root"></div><script src="/bundle.js"></script></body></html>`;
    server = createServer((request, response) => {
        if (request.url === '/bundle.js') {
            response.setHeader('content-type', 'text/javascript; charset=utf-8');
            response.end(script);
            return;
        }
        response.setHeader('content-type', 'text/html; charset=utf-8');
        response.end(pageHtml);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    origin = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    await browser?.close();
    if (server) await new Promise((resolve) => server.close(resolve));
});

test('Print in a certificate reaches its frame, and no refusal is logged', async () => {
    const context = await browser.newContext();
    const page = await context.newPage();
    const logged = [];
    const errors = [];
    page.on('console', (message) => logged.push(message.text()));
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(`${origin}/`);
    await page.waitForSelector('iframe[title="Certificate"]', { timeout: 10000 });
    // The listener is attached from the page, as a reader's browser would see the frame.
    await page.evaluate(() => {
        const frame = document.querySelector('iframe[title="Certificate"]');
        window.__beforePrint = 0;
        frame.contentWindow.addEventListener('beforeprint', () => {
            window.__beforePrint += 1;
        });
    });
    await page.getByRole('button', { name: 'Print' }).click();
    await page
        .waitForFunction(() => window.__beforePrint > 0, undefined, { timeout: 3000 })
        .catch(() => {});
    const beforePrint = await page.evaluate(() => window.__beforePrint);
    await context.close();
    assert.deepEqual(errors, []);
    assert.equal(
        logged.filter((text) => text.includes("Ignored call to 'print()'")).length,
        0,
        logged.join('\n'),
    );
    assert.ok(beforePrint > 0, 'the certificate frame received beforeprint');
});
