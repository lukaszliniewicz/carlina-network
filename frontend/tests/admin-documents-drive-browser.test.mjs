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

// Closing a group's row on the documents screen must not throw away its unsaved Drive settings.
// Opening the row again shows the settings as they were left.

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
let directory, server, browser, origin;
const entry = `
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import AdminDocuments from './src/features/directory/pages/AdminDocuments.tsx';
const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
createRoot(document.getElementById('root')).render(
    createElement(QueryClientProvider, { client }, createElement(AdminDocuments)),
);
`;
const stubs = {
    '@/api': `
        const groups = [
            { id: 1, name: 'Board', slug: 'board', gdrive_folders: [], docs_enabled: true, docs_open_to: '' },
        ];
        export const adminGetGroupsDrive = async () => {
            if (window.groupsFail) throw new Error('groups unreadable');
            return groups;
        };
        export const adminSetDocsAccess = async () => ({});
        export const adminUpdateGroupDrive = async () => ({});
        export const searchGroupDriveFolders = async () => [];
        export const setGroupDocsAccess = async () => ({});
    `,
    '@/shared/feedback': `
        export const confirmDialog = async () => true;
        export const toast = { success() {}, error() {}, info() {}, warning() {} };
    `,
    '@/shared/components/ScopedPortal': `
        import React from 'react';
        export default function ScopedPortal({ children }) { return React.createElement(React.Fragment, null, children); }
    `,
    '@/shared/components/ui': `
        import React from 'react';
        export const TextField = ({ value, onChange, placeholder }) =>
            React.createElement('input', { value, onChange, placeholder, type: 'search' });
        export const LoadFailed = ({ message }) =>
            React.createElement('p', { role: 'alert' }, message || 'The list could not be loaded.');
    `,
    // Connected by default, as IARF runs; a test sets window.lmsConnectionsAnswer to change the answer.
    '@/features/lms/useLmsConnections': `
        export function useLmsConnectionsQuery() {
            const answer = window.lmsConnectionsAnswer || { data: { connections: { google_drive: true } } };
            return { isPending: false, isLoadingError: false, isFetching: false, refetch: () => undefined, ...answer };
        }
    `,
};

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-admin-documents-'));
    await build({
        stdin: {
            contents: entry,
            sourcefile: 'admin-documents-entry.tsx',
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
                name: 'admin-documents-stubs',
                setup(builder) {
                    builder.onResolve(
                        {
                            filter: /^@\/(api|shared\/feedback|shared\/components\/ScopedPortal|shared\/components\/ui|features\/lms\/useLmsConnections)$/,
                        },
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

test('unsaved Drive settings of a group survive closing and reopening its row', async () => {
    const page = await browser.newPage();
    await page.addInitScript({ content: wpI18nStubScript });
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    try {
        await page.goto(origin);
        const row = page.getByRole('heading', { name: 'Board', exact: true });
        await row.click();
        const enable = page.getByRole('checkbox', { name: 'Enable Documents', exact: true });
        await enable.waitFor();
        await enable.uncheck();
        await row.click();
        await row.click();
        await enable.waitFor();
        assert.equal(await enable.isChecked(), false);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

/** Opens the screen in a new page, with the answers the test sets before the page's scripts run. */
async function openScreen(setup) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (failure) => errors.push(failure.message));
    page.setDefaultTimeout(5000);
    await page.addInitScript({ content: wpI18nStubScript });
    await page.addInitScript(setup);
    await page.goto(origin);
    return { page, errors };
}

test('a site settings read that fails is shown as failed, not as Drive being not connected', async () => {
    const { page, errors } = await openScreen(() => {
        window.lmsConnectionsAnswer = { isLoadingError: true, error: new Error('unreadable') };
    });
    try {
        await page.getByRole('alert').waitFor();
        assert.equal(await page.getByText('which is not connected on this site.').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('an answer that says Drive is not connected is shown as not connected', async () => {
    const { page, errors } = await openScreen(() => {
        window.lmsConnectionsAnswer = { data: { connections: { google_drive: false } } };
    });
    try {
        await page.getByText('which is not connected on this site.').waitFor();
        assert.equal(await page.getByRole('alert').count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a group list that cannot be read is shown as failed, not as an empty list', async () => {
    const { page, errors } = await openScreen(() => {
        window.groupsFail = true;
    });
    try {
        await page.getByRole('alert').waitFor();
        assert.equal(await page.getByRole('heading', { name: 'Board', exact: true }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});
