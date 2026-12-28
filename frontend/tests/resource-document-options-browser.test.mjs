import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The documents panel of a resource, from source. Its Library lookups are answered here, and
// the lookup of the edition being added waits until the test releases it.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-doc-options-'));
    await build({
        stdin: {
            contents: `
                import React, { useState } from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import ResourceDocumentOptionsPanel from './src/features/lms/pages/CourseWizard/components/ResourceDocumentOptionsPanel.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                function Harness() {
                    const [options, setOptions] = useState([
                        {
                            library_item_id: 11,
                            version_ids: [111],
                            preferred_languages: ['en'],
                            label: '',
                            suitability: 'unknown',
                            scope_note: '',
                        },
                    ]);
                    return (
                        <ResourceDocumentOptionsPanel
                            courseId={5}
                            scope="catalogue"
                            primaryTitle="Primary work"
                            primaryLibraryItemId={10}
                            options={options}
                            onChange={setOptions}
                        />
                    );
                }
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <Harness />
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'resource-document-options-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        jsx: 'automatic',
        outfile: path.join(directory, 'main.js'),
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (request, response) => {
        const { pathname } = new URL(request.url, 'http://localhost');
        if (pathname === '/main.js') {
            response.setHeader('Content-Type', 'text/javascript');
            response.end(await readFile(path.join(directory, 'main.js')));
            return;
        }
        response.setHeader('Content-Type', 'text/html');
        response.end(
            `<!doctype html><div id="root"></div><script>${wpI18nStubScript}</script><script>window.IARF_Settings = { root: location.origin + '/wp-json/', nonce: '' };</script><script type="module" src="/main.js"></script>`,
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

const descriptor = (id, title) => ({
    item_id: id,
    title,
    edition_label: 'Complete edition',
    contributors: [],
    language_codes: ['en'],
    metadata_only: false,
    access: { can_read: true, can_download: false },
    versions: [
        {
            id: id * 10 + 1,
            language_codes: ['en'],
            file_type: 'PDF',
            reader_url: `https://library.example.test/read/${id}`,
            download_url: '',
        },
    ],
});
// Opens the panel, searches, and starts adding the first result with its lookup held.
async function startAddingEdition(page, release) {
    await page.route('**/wp-json/**', async (route) => {
        const url = new URL(route.request().url());
        const json = (body) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(body),
            });
        if (url.pathname.endsWith('/resources/library')) {
            return json({
                resources: [
                    {
                        library_item_id: 21,
                        title: 'Second work',
                        content_access: 'public',
                        versions: [{ id: 211 }],
                    },
                    {
                        library_item_id: 22,
                        title: 'Third work',
                        content_access: 'public',
                        versions: [{ id: 221 }],
                    },
                ],
            });
        }
        const match = /\/items\/(\d+)\/document-resource$/.exec(url.pathname);
        if (match && match[1] === '21') {
            await release;
            return json(descriptor(21, 'Second work'));
        }
        if (match) return json(descriptor(Number(match[1]), 'Primary edition'));
        return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.goto(origin + '/');
    await page.waitForLoadState('networkidle');
    if (errors.length) throw new Error(errors.join('\n'));
    await page.getByPlaceholder('Search by title…').fill('work');
    await page.getByRole('button', { name: 'Search Library' }).click();
    await page.getByRole('button', { name: 'Add edition' }).first().waitFor();
    await page.getByRole('button', { name: 'Add edition' }).first().click();
}

test('no second edition can be added while the first one is being added', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    let release;
    const released = new Promise((resolve) => (release = resolve));
    try {
        await startAddingEdition(page, released);
        const states = await page
            .getByRole('button', { name: 'Add edition' })
            .evaluateAll((buttons) => buttons.map((button) => button.disabled));
        assert.deepEqual(states, [true, true], 'every Add edition button waits for the request');
    } finally {
        release();
        await page.close();
    }
});

test('a label typed while an edition is being added is kept with that edition', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    let release;
    const released = new Promise((resolve) => (release = resolve));
    try {
        await startAddingEdition(page, released);
        await page.getByPlaceholder('e.g. German complete edition').fill('Revised label');
        release();
        await page.getByLabel('Alternative edition 2').waitFor();
        assert.equal(
            await page.getByPlaceholder('e.g. German complete edition').first().inputValue(),
            'Revised label',
            'the label typed during the request survives the addition',
        );
        assert.equal(await page.getByLabel(/^Alternative edition /).count(), 2);
    } finally {
        release();
        await page.close();
    }
});
