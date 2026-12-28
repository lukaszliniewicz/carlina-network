import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { connectedServices, isSettingsRead } from './helpers/connected-services.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The course media matrix, from source, with its upload request held by Playwright. While a
// file is still being sent, leaving the page must ask first, as the shared guard does.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-media-leave-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import MediaTrackMatrix from './src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
                import { installUnsavedWorkGuard } from './src/shared/unsaved/unsavedWork.ts';
                installUnsavedWorkGuard();
                const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
                const course = {
                    id: 101,
                    slug: '101',
                    title: 'First course',
                    type: 'course',
                    status: 'draft',
                    timezone: 'UTC',
                    source_language: 'en',
                    content_revision: 91,
                    capabilities: { can_manage_course: true },
                    media_tracks: [],
                };
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <MediaTrackMatrix
                            course={course}
                            entityType="course"
                            entityId={101}
                            expectedRevision={91}
                            onRevisionChange={() => undefined}
                            canManageMedia
                            initialRole="main"
                            defaultLanguage="en"
                        />
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'media-upload-leave-entry.tsx',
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

async function waitUntil(predicate) {
    for (let attempt = 0; attempt < 200; attempt += 1) {
        if (predicate()) return;
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    assert.fail('the condition was not reached in time');
}

test('leaving the page while a media file is being sent asks first', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const dialogs = [];
    page.on('dialog', (dialog) => {
        dialogs.push(dialog.type());
        dialog.dismiss().catch(() => undefined);
    });
    let heldUpload = null;
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (request.method() === 'POST' && pathname.endsWith('/media-uploads/file')) {
            heldUpload = route;
            return undefined;
        }
        return route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(isSettingsRead(pathname) ? connectedServices : {}),
        });
    });
    try {
        await page.goto(origin + '/');
        await page.getByRole('button', { name: 'Add recording, subtitles or material' }).click();
        await page
            .getByRole('button', { name: /Upload (file|VTT)/ })
            .first()
            .click();
        await page.waitForSelector('input[type=file]');
        await page
            .locator('input[type=file]')
            .first()
            .setInputFiles({
                name: 'lecture.mp3',
                mimeType: 'audio/mpeg',
                buffer: Buffer.from('ID3\u0003\u0000\u0000\u0000\u0000\u0000\u0000'),
            });
        await page.getByRole('button', { name: /^Add /i }).first().click();
        await waitUntil(() => heldUpload);

        await page.reload({ waitUntil: 'commit' }).catch(() => undefined);
        await new Promise((resolve) => setTimeout(resolve, 500));

        assert.deepEqual(
            dialogs,
            ['beforeunload'],
            'the browser asks before the upload is stopped',
        );
        assert.deepEqual(errors, []);
    } finally {
        await heldUpload?.abort().catch(() => undefined);
        await page.close();
    }
});
