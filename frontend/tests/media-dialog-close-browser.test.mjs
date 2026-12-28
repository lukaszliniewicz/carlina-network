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

// The recording editor and the translation media manager, from source, with an upload held by
// Playwright. Closing either while a file is being sent asks first. "Stay here" keeps the send
// running; "Leave anyway" aborts its request.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-media-close-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import { MemoryRouter } from 'react-router';
                import CourseRecordingDialog from './src/features/lms/components/CourseRecordingDialog.tsx';
                import TranslationMediaManager from './src/features/lms/pages/CourseWizard/components/TranslationMediaManager.tsx';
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
                const session = { id: 11, title: 'Session one', description: '' };
                function Harness() {
                    const [open, setOpen] = React.useState(true);
                    if (!open) return <p>Closed</p>;
                    const onClose = () => setOpen(false);
                    const view = new URLSearchParams(window.location.search).get('view');
                    if (view === 'translation')
                        return (
                            <TranslationMediaManager
                                targetName="German"
                                course={course}
                                entityType="course"
                                entityId={101}
                                entityTitle="First course"
                                entityDescription=""
                                expectedRevision={91}
                                onRevisionChange={() => undefined}
                                defaultLanguage="en"
                                languages={[]}
                                canManageMedia
                                initialRole="main"
                                onClose={onClose}
                            />
                        );
                    return (
                        <CourseRecordingDialog
                            course={course}
                            session={session}
                            languages={[]}
                            onClose={onClose}
                        />
                    );
                }
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={client}>
                        <MemoryRouter>
                            <Harness />
                        </MemoryRouter>
                        <FeedbackHost />
                    </QueryClientProvider>,
                );
            `,
            resolveDir: root,
            sourcefile: 'media-dialog-close-entry.tsx',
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

async function open(view) {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    // Each upload request that the browser stops is recorded with the reason it gives.
    const state = { heldUpload: null, failed: [] };
    page.on('requestfailed', (request) => {
        if (request.url().includes('/media-uploads/file'))
            state.failed.push(request.failure()?.errorText ?? '');
    });
    await page.route('**/wp-json/**', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (request.method() === 'POST' && pathname.endsWith('/media-uploads/file')) {
            state.heldUpload = route;
            return undefined;
        }
        const body = pathname.endsWith('/delivery/preflight')
            ? { ready_to_upload: true, blockers: [] }
            : isSettingsRead(pathname)
              ? connectedServices
              : {};
        return route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(body),
        });
    });
    await page.goto(`${origin}/?view=${view}`);
    await page.getByRole('button', { name: 'Add recording, subtitles or material' }).waitFor();
    return { page, errors, state };
}

// Chooses an audio file and starts the send, which the route then holds.
async function startUpload(page, state) {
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
    await waitUntil(() => state.heldUpload);
}

const question = (page) => page.getByText('Leave while the media is being saved?');

test('closing the recording editor during an upload asks; Stay here keeps the send running', async () => {
    const { page, errors, state } = await open('recording');
    try {
        await startUpload(page, state);
        await page.getByRole('button', { name: 'Close recording editor' }).click();
        await question(page).waitFor();
        await page.getByRole('button', { name: 'Stay here' }).click();
        await question(page).waitFor({ state: 'detached' });

        await page.keyboard.press('Escape');
        await question(page).waitFor();
        await page.getByRole('button', { name: 'Stay here' }).click();
        await question(page).waitFor({ state: 'detached' });

        assert.equal(
            await page.getByText('Session recording').isVisible(),
            true,
            'the editor stays open',
        );
        assert.deepEqual(state.failed, [], 'the send is not stopped');
        await state.heldUpload.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ content_revision: 92, media_track: { id: 5 } }),
        });
        await page.getByText(/saved to draft/).waitFor();
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('Leave anyway on the recording editor cancels the send without an error', async () => {
    const { page, errors, state } = await open('recording');
    try {
        await startUpload(page, state);
        await page.getByRole('button', { name: 'Close recording editor' }).click();
        await page.getByRole('button', { name: 'Leave anyway' }).click();
        await page.getByText('Closed').waitFor();
        await waitUntil(() => state.failed.length > 0);
        assert.match(state.failed[0], /ABORTED/, 'the page aborted the upload request');
        assert.equal(await page.getByText('Could not save media', { exact: false }).count(), 0);
        assert.deepEqual(errors, []);
    } finally {
        await state.heldUpload?.abort().catch(() => undefined);
        await page.close();
    }
});

test('the media manager asks on its close and on Escape; Leave anyway cancels the send', async () => {
    const { page, errors, state } = await open('translation');
    try {
        await startUpload(page, state);
        await page.getByRole('button', { name: 'Close media manager' }).click();
        await question(page).waitFor();
        await page.getByRole('button', { name: 'Stay here' }).click();
        await question(page).waitFor({ state: 'detached' });
        assert.deepEqual(state.failed, [], 'Stay here keeps the send running');

        await page.getByRole('button', { name: 'Close media manager' }).focus();
        await page.keyboard.press('Escape');
        await question(page).waitFor();
        await page.getByRole('button', { name: 'Leave anyway' }).click();
        await page.getByText('Closed').waitFor();
        await waitUntil(() => state.failed.length > 0);
        assert.match(state.failed[0], /ABORTED/, 'the page aborted the upload request');
        assert.deepEqual(errors, []);
    } finally {
        await state.heldUpload?.abort().catch(() => undefined);
        await page.close();
    }
});
