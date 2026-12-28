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

// The stale-link audit on the redirects screen scans again when Run audit is pressed while it is
// open. Each scan reports one more stale link, so a second result shows that the scan ran again.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import AdminRedirects from './src/features/directory/pages/AdminRedirects.tsx';
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
createRoot(document.getElementById('root')).render(
    createElement(QueryClientProvider, { client }, createElement(AdminRedirects)),
);
`;
const stubs = {
    '@/api': `
        let scans = 0;
        export const getNetworkRedirects = async () => [];
        export const auditNetworkRedirects = async () => {
            scans += 1;
            return { count: scans, matches: [] };
        };
        export const createNetworkRedirect = async () => ({});
        export const updateNetworkRedirect = async () => ({});
        export const deleteNetworkRedirect = async () => ({});
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { success() {}, error() {}, info() {}, warning() {} };
    `,
    '@/shared/components/Icon': `export default function Icon() { return null; }`,
    '@/shared/components/ui': `
        import React from 'react';
        export const HeaderRow = ({ children, actions }) =>
            React.createElement('div', null, children, actions);
    `,
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-redirects-audit-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'redirects-audit-entry.tsx',
            resolveDir: root,
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outdir: directory,
        entryNames: 'main',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        loader: { '.css': 'css' },
        logLevel: 'silent',
        plugins: [
            {
                name: 'redirects-audit-stubs',
                setup(builder) {
                    builder.onResolve(
                        { filter: /^@\/(api|shared\/feedback|shared\/components\/(Icon|ui))$/ },
                        (args) => ({
                            path: args.path,
                            namespace: 'stub',
                        }),
                    );
                    builder.onLoad({ filter: /.*/, namespace: 'stub' }, (args) => ({
                        contents: stubs[args.path],
                        loader: 'js',
                        resolveDir: root,
                    }));
                },
            },
        ],
    });
    server = createServer(async (req, res) => {
        if (req.url === '/main.js') {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                '<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root"></div><script type="module" src="/main.js"></script></body></html>',
            );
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

test('Run audit scans again when the audit is already open', async () => {
    const page = await browser.newPage();
    await page.addInitScript({ content: wpI18nStubScript });
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    try {
        await page.goto(origin);
        const run = page.getByRole('button', { name: 'Run audit', exact: true });
        await run.click();
        await page.getByText(/^1 stale link found\.$/).waitFor();
        await run.click();
        await page.getByText(/^2 stale links found\.$/).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
