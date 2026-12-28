import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { createServer } from 'node:http';
import { mkdtemp, open, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { connectedServices, isSettingsRead } from './helpers/connected-services.mjs';
import { wpI18nStubScript } from './helpers/wp-i18n-stub.mjs';

// The course media matrix, from source, with a dubbed recording on a re-cut timeline. A file
// picked for one source must not stay chosen once the source changes.
const root = path.resolve(import.meta.dirname, '..');
let directory, server, browser, origin;
// Google's side of a large upload: a test says how it answers.
let drive = null;

before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-media-composer-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import MediaTrackMatrix from './src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx';
                import FeedbackHost from './src/shared/feedback/FeedbackHost.tsx';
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
                    media_tracks: [
                        {
                            id: 7,
                            entity_type: 'course',
                            entity_id: 101,
                            role: 'dub',
                            dub_mode: 'separate_video',
                            language_code: 'pl',
                            timeline_group: 'recut-pl',
                            readiness_status: 'ready',
                            is_default: 1,
                            sources: [],
                        },
                    ],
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
            sourcefile: 'media-track-composer-entry.tsx',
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
        if (pathname === '/drive-upload' && drive) return drive(request, response);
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

test('switching the source drops the file that was picked for the old source', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/wp-json/**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(
                isSettingsRead(new URL(route.request().url()).pathname) ? connectedServices : {},
            ),
        }),
    );
    try {
        await page.goto(origin + '/');
        await page.getByRole('button', { name: 'Add recording, subtitles or material' }).click();
        await page.getByRole('button', { name: 'Upload file' }).click();
        await page
            .locator('input[type=file]')
            .first()
            .setInputFiles({
                name: 'lecture.mp4',
                mimeType: 'video/mp4',
                buffer: Buffer.from('ftypmp42'),
            });
        const add = page.getByRole('button', { name: /^Add /i });
        assert.equal(await add.isEnabled(), true, 'the chosen file enables Add');

        await page.getByRole('button', { name: 'YouTube link' }).click();
        await page.getByRole('button', { name: 'Upload file' }).click();

        assert.equal(
            await page
                .locator('input[type=file]')
                .first()
                .evaluate((input) => input.files.length),
            0,
            'the field comes back empty',
        );
        assert.equal(await add.isEnabled(), false, 'Add does not send a file nobody can see');
        assert.deepEqual(errors, []);
    } finally {
        await page.close();
    }
});

test('a recording is named in words wherever its timeline is chosen or shown', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    await page.route('**/wp-json/**', (route) =>
        route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(
                isSettingsRead(new URL(route.request().url()).pathname) ? connectedServices : {},
            ),
        }),
    );
    try {
        await page.goto(origin + '/');
        await page.getByRole('button', { name: 'Add recording, subtitles or material' }).click();
        await page.waitForSelector('select');
        const visible = await page.evaluate(() => document.body.textContent || '');
        assert.match(visible, /Polish re-cut/, 'the track card names its timeline');
        assert.doesNotMatch(visible, /recut-pl/, 'the internal timeline key is not shown');
    } finally {
        await page.close();
    }
});

// A YouTube video the matrix has not yet linked: the receipt is kept in the browser, and the
// Library answers each claim in turn, the last answer repeating.
const pendingKey = 'iarf:lms:youtube-pending:0:101:course:101';
const pendingReceipt = {
    course_id: 101,
    entity_type: 'course',
    entity_id: 101,
    role: 'main',
    language: 'en',
    timeline_group: 'original',
    expected_revision: 91,
    library_version_id: 502,
    provider_ref: 'abcdefghijk',
    track_id: 7,
};
const trackSeven = {
    id: 7,
    entity_type: 'course',
    entity_id: 101,
    role: 'dub',
    dub_mode: 'separate_video',
    language_code: 'pl',
    timeline_group: 'recut-pl',
    readiness_status: 'ready',
    is_default: 1,
    sources: [],
};
const processing = { status: 409, body: { code: 'youtube_upload_processing' } };
const refused = { status: 422, body: { code: 'youtube_upload_evidence_mismatch' } };
const linked = { status: 200, body: { content_revision: 92, media_track: { id: 7 } } };
const processingText = 'Uploaded. YouTube is still preparing the video.';

async function routeYoutubeReceipt(page, answers) {
    const claims = [];
    const queue = [...answers];
    await page.route('**/wp-json/**', (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());
        const json = (answer) =>
            route.fulfill({
                status: answer.status,
                contentType: 'application/json',
                body: JSON.stringify(answer.body),
            });
        if (isSettingsRead(pathname)) return json({ status: 200, body: connectedServices });
        if (pathname.endsWith('/media-uploads/youtube/claim')) {
            claims.push(request.postDataJSON());
            return json(queue.length > 1 ? queue.shift() : queue[0]);
        }
        if (pathname.endsWith('/media-tracks'))
            return json({
                status: 200,
                body: { content_revision: 91, media_tracks: [trackSeven] },
            });
        if (request.method() === 'DELETE')
            return json({ status: 200, body: { content_revision: 92, media_tracks: [] } });
        return json({ status: 200, body: {} });
    });
    return claims;
}

async function until(check, message) {
    // Twenty seconds: a busy machine needs more than five to move a file of 105 MB.
    for (let attempt = 0; attempt < 800; attempt += 1) {
        if (await check()) return;
        await new Promise((resolve) => setTimeout(resolve, 25));
    }
    assert.fail(message);
}

async function openWithReceipt(page, answers) {
    await page.addInitScript(
        ([key, receipt]) => localStorage.setItem(key, JSON.stringify(receipt)),
        [pendingKey, pendingReceipt],
    );
    const claims = await routeYoutubeReceipt(page, answers);
    await page.goto(origin + '/');
    await page.getByText(processingText).waitFor();
    return claims;
}

const storedReceipt = (page) => page.evaluate((key) => localStorage.getItem(key), pendingKey);

test('a YouTube video still being prepared is reported as uploaded and checked again by the page', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    await page.clock.install({ time: new Date('2026-12-26T10:00:00Z') });
    try {
        const claims = await openWithReceipt(page, [processing]);
        assert.equal(claims.length, 0, 'the first automatic check waits thirty seconds');
        assert.equal(await page.getByRole('button', { name: 'Finish YouTube upload' }).count(), 0);
        await page.clock.fastForward(30_000);
        await until(() => claims.length === 1, 'the page checks YouTube after thirty seconds');
        await page.clock.fastForward(60_000);
        await until(() => claims.length === 2, 'the page checks again a minute later');
        await page.getByRole('button', { name: 'Check again' }).click();
        await until(() => claims.length === 3, 'Check again asks YouTube once more');
        await page.getByText(processingText).waitFor();
        assert.notEqual(
            await storedReceipt(page),
            null,
            'a video still processing keeps its receipt',
        );
    } finally {
        await page.close();
    }
});

test('a pending YouTube upload is discarded only after a question', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    try {
        const claims = await openWithReceipt(page, [processing]);
        await page.getByRole('button', { name: 'Discard pending upload' }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Keep it' }).click();
        assert.notEqual(await storedReceipt(page), null, 'keeping it leaves the receipt');
        await page.getByRole('button', { name: 'Discard pending upload' }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Discard upload' }).click();
        await page.getByText(processingText).waitFor({ state: 'detached' });
        assert.equal(await storedReceipt(page), null);
        assert.equal(claims.length, 0, 'discarding asks YouTube nothing');
    } finally {
        await page.close();
    }
});

test('a video YouTube refuses is reported as refused, and discarding is the only way on', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    try {
        await openWithReceipt(page, [refused]);
        await page.getByRole('button', { name: 'Check again' }).click();
        await page.getByText('YouTube did not accept this video').waitFor();
        assert.equal(await page.getByRole('button', { name: 'Check again' }).count(), 0);
        assert.equal(await page.getByRole('button', { name: 'Discard pending upload' }).count(), 1);
    } finally {
        await page.close();
    }
});

test('detaching the recording whose YouTube upload is pending discards that upload', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    try {
        await openWithReceipt(page, [processing]);
        await page.getByRole('button', { name: /^Remove / }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Detach media' }).click();
        await page.getByText(processingText).waitFor({ state: 'detached' });
        assert.equal(await storedReceipt(page), null);
    } finally {
        await page.close();
    }
});

test('a YouTube video that has finished processing is linked and its notice goes away', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(10_000);
    try {
        const claims = await openWithReceipt(page, [linked]);
        await page.getByRole('button', { name: 'Check again' }).click();
        await page.getByText(processingText).waitFor({ state: 'detached' });
        assert.equal(await storedReceipt(page), null);
        assert.equal(claims.length, 1);
    } finally {
        await page.close();
    }
});

const MB = 1024 * 1024;

/** Chooses a recording of 105 MB, which goes to Google Drive directly, and starts sending it. */
async function sendLargeRecording(page) {
    const recording = path.join(directory, 'lecture.mp4');
    const handle = await open(recording, 'w');
    await handle.truncate(105 * MB);
    await handle.close();
    const calls = [];
    await page.route('**/wp-json/**', (route) => {
        const { pathname } = new URL(route.request().url());
        const step = pathname.split('/media-uploads/')[1];
        if (step) calls.push(step);
        const bodies = {
            'google-drive': {
                content_revision: 92,
                library_version_id: 501,
                gdrive_id: 'drive-id',
                upload_url: `${origin}/drive-upload`,
                media_track: { id: 8 },
            },
            'google-drive/complete': {
                content_revision: 93,
                library_version_id: 501,
                media_track: { id: 8 },
            },
        };
        return route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(isSettingsRead(pathname) ? connectedServices : bodies[step] || {}),
        });
    });
    await page.goto(origin + '/');
    await page.getByRole('button', { name: 'Add recording, subtitles or material' }).click();
    await page.getByRole('button', { name: 'Upload file' }).click();
    await page.locator('input[type=file]').first().setInputFiles(recording);
    await page.getByRole('button', { name: /^Add /i }).click();
    return calls;
}

/** Answers what Google answers once `held` bytes have arrived, and notes what is asked and sent. */
const holding = (held, log) => (request, response) => {
    const range = request.headers['content-range'] || 'whole file';
    log.push(range);
    if (range.startsWith('bytes */')) {
        response.writeHead(308, { Range: `bytes=0-${held - 1}` }).end();
        return;
    }
    let received = 0;
    request.on('data', (chunk) => {
        received += chunk.length;
    });
    request.on('end', () => {
        log.push(received);
        response.writeHead(200, { 'Content-Type': 'application/json' }).end('{}');
    });
};

test('a large recording goes on by itself after the connection broke', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(15_000);
    const log = [];
    const go = holding(100 * MB, log);
    drive = (request, response) => {
        if (request.headers['content-range']) return go(request, response);
        request.once('data', () => request.socket.destroy());
    };
    try {
        const calls = await sendLargeRecording(page);
        await until(
            () => calls.includes('google-drive/complete'),
            'the upload is completed after the break',
        );
        assert.deepEqual(log, [
            `bytes */${105 * MB}`,
            `bytes ${100 * MB}-${105 * MB - 1}/${105 * MB}`,
            5 * MB,
        ]);
        assert.deepEqual(calls, ['google-drive', 'google-drive/complete']);
    } finally {
        drive = null;
        await page.close();
    }
});

test('an upload can be stopped, and the same file goes on from there', async () => {
    const page = await browser.newPage();
    page.setDefaultTimeout(15_000);
    let started = false;
    drive = (request) => {
        started = true;
        request.pause();
    };
    try {
        const calls = await sendLargeRecording(page);
        await until(() => started, 'the file is on its way');
        await page.getByRole('button', { name: 'Stop upload' }).click();
        await page.getByText('Upload stopped. Add the same file again to go on').waitFor();
        await page.getByRole('button', { name: 'Stop upload' }).waitFor({ state: 'detached' });
        const log = [];
        drive = holding(60 * MB, log);
        await page.getByRole('button', { name: /^Add /i }).click();
        await until(() => calls.includes('google-drive/complete'), 'the rest is sent');
        assert.deepEqual(log.slice(0, 2), [
            `bytes */${105 * MB}`,
            `bytes ${60 * MB}-${105 * MB - 1}/${105 * MB}`,
        ]);
        assert.deepEqual(
            calls,
            ['google-drive', 'google-drive/complete'],
            'the second attempt starts no other upload',
        );
    } finally {
        drive = null;
        await page.close();
    }
});
