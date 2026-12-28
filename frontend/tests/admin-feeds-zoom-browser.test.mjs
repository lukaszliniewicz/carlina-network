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

// The feeds and Zoom screens say when their settings could not be read, offer a retry, and do not
// show a blank form that could be saved over the real settings. A failed save is reported.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import AdminFeeds from './src/features/directory/pages/AdminFeeds.tsx';
import AdminZoom from './src/features/directory/pages/AdminZoom.tsx';
const page = new URLSearchParams(location.search).get('page') === 'zoom' ? AdminZoom : AdminFeeds;
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
createRoot(document.getElementById('root')).render(
    createElement(QueryClientProvider, { client }, createElement(page)),
);
`;
const stubs = {
    '@/api': `
        const failing = (name) => {
            if (!window.failures[name]) return false;
            window.failures[name] -= 1;
            return true;
        };
        export const getAdminZoomSettings = async () => {
            if (failing('zoomRead')) throw new Error('The server is busy.');
            return { account_id: 'saved-account', client_id: 'saved-client', host_user: 'host@example.test' };
        };
        export const updateAdminZoomSettings = async () => {
            if (failing('save')) throw new Error('The server refused the change.');
            return {};
        };
        export const getGlobalSettings = async () => {
            if (failing('feedsRead')) throw new Error('The server is busy.');
            return { feed_image_style: 'half', forum_themes: [] };
        };
        export const updateGlobalSettings = async () => {
            if (failing('feedsSave')) throw new Error('The server refused the change.');
            return {};
        };
    `,
    '@/shared/feedback': `
        window.notices = window.notices || [];
        const note = (kind) => (message) => window.notices.push([kind, message]);
        export const toast = { success: note('success'), error: note('error'), info: note('info'), warning: note('warning') };
        export const confirmDialog = async () => true;
    `,
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-feeds-zoom-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'feeds-zoom-entry.tsx',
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
                name: 'feeds-zoom-stubs',
                setup(builder) {
                    builder.onResolve({ filter: /^@\/(api|shared\/feedback)$/ }, (args) => ({
                        path: args.path,
                        namespace: 'stub',
                    }));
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
        if (req.url?.startsWith('/main.js')) {
            res.setHeader('Content-Type', 'text/javascript');
            res.end(await readFile(path.join(directory, 'main.js')));
        } else {
            res.setHeader('Content-Type', 'text/html');
            res.end(
                `<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><div id="root"></div><script>${wpI18nStubScript}</script><script>window.IARF_Settings = { app_root: "/network" };</script><script type="module" src="/main.js"></script></body></html>`,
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

const open = async (screen, failures) => {
    const context = await browser.newContext();
    await context.addInitScript((initial) => {
        window.failures = initial;
    }, failures);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    await page.goto(`${origin}/?page=${screen}`);
    return { context, page, errors };
};

test('the Zoom screen says its settings could not be read, and retries', async () => {
    const { context, page, errors } = await open('zoom', { zoomRead: 1 });
    try {
        await page.getByText('The Zoom settings could not be loaded.', { exact: true }).waitFor();
        assert.equal(await page.locator('input[name="account_id"]').count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.locator('input[name="account_id"]').waitFor();
        assert.equal(await page.locator('input[name="account_id"]').inputValue(), 'saved-account');
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a Zoom save the server refuses is reported', async () => {
    const { context, page, errors } = await open('zoom', { save: 1 });
    try {
        await page.locator('input[name="account_id"]').waitFor();
        await page.locator('form button[type="submit"]').first().click();
        await page.waitForFunction(() => window.notices.some(([kind]) => kind === 'error'));
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('the feeds screen says its settings could not be read, and retries', async () => {
    const { context, page, errors } = await open('feeds', { feedsRead: 1 });
    try {
        await page.getByText('The feed settings could not be loaded.', { exact: true }).waitFor();
        assert.equal(await page.getByText('Global Discussion Themes', { exact: true }).count(), 0);
        await page.getByRole('button', { name: 'Try again', exact: true }).click();
        await page.getByText('Global Discussion Themes', { exact: true }).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});

test('a feeds save the server refuses is reported', async () => {
    const { context, page, errors } = await open('feeds', { feedsSave: 1 });
    try {
        await page.getByText('Global Discussion Themes', { exact: true }).waitFor();
        await page.locator('form button[type="submit"]').first().click();
        await page.waitForFunction(() => window.notices.some(([kind]) => kind === 'error'));
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
});
