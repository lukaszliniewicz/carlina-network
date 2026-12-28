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

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let directory, server, origin, browser;
before(async () => {
    directory = await mkdtemp(path.join(tmpdir(), 'iarf-publication-recovery-'));
    await build({
        stdin: {
            contents: `
                import React from 'react';
                import { createRoot } from 'react-dom/client';
                import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
                import { useCoursePublication } from './src/features/lms/pages/CourseWizard/components/useCoursePublication';
                import CoursePublicationPanel, { PublicationStatusCard } from './src/features/lms/pages/CourseWizard/components/CoursePublicationPanel';
                import FeedbackHost from './src/shared/feedback/FeedbackHost';
                const initialCourse = { id: 63, title: 'Publication recovery fixture', status: 'published',
                    content_revision: 94, published_revision: 37, candidate_revision_id: 0,
                    active_publication_revision_id: 0, publication_state: 'published', sync_state: 'sync_failed',
                    capabilities: { can_publish: true } };
                function Fixture() {
                    const [course, setCourse] = React.useState(initialCourse);
                    const [revision, setRevision] = React.useState(94);
                    const publication = useCoursePublication({ course, expectedRevision: revision,
                        onRevisionChange: setRevision,
                        enabled: !new URLSearchParams(location.search).has('disabled') });
                    if (new URLSearchParams(location.search).has('panel')) return <><output data-testid="identity">{course.id}:{revision}</output><CoursePublicationPanel
                        course={course} expectedRevision={revision} enabled beforePublish={async () => revision}
                        onRevisionChange={setRevision} /><FeedbackHost /></>;
                    return <>
                        <output data-testid="identity">{course.id}:{revision}</output>
                        <button onClick={() => {setCourse({...initialCourse, id: 64, content_revision: 7}); setRevision(7);}}>Change course</button>
                        <button disabled={publication.isPublishing} onClick={() => publication.requestPublication()}>Publish</button>
                        <button onClick={() => publication.withdrawPublication()}>Withdraw</button>
                        <button onClick={() => publication.retryJob(102)}>Retry optional captions</button>
                        <PublicationStatusCard course={course} publicationStatus={publication.publicationStatus}
                            isRetrying={publication.isRetrying} onRetry={publication.retryJob} />
                    </>;
                }
                createRoot(document.getElementById('root')).render(
                    <QueryClientProvider client={new QueryClient({defaultOptions:{queries:{retry:false}}})}>
                        <Fixture />
                    </QueryClientProvider>
                );
            `,
            resolveDir: root,
            sourcefile: 'publication-recovery-entry.tsx',
            loader: 'tsx',
        },
        bundle: true,
        format: 'esm',
        outfile: path.join(directory, 'main.js'),
        jsx: 'automatic',
        alias: { '@': path.join(root, 'src') },
        define: { 'process.env.NODE_ENV': '"production"' },
        logLevel: 'silent',
    });
    server = createServer(async (req, res) => {
        try {
            if (req.url === '/main.js') {
                res.setHeader('Content-Type', 'text/javascript');
                res.end(await readFile(path.join(directory, 'main.js')));
                return;
            }
            res.setHeader('Content-Type', 'text/html');
            res.end(`<!doctype html><html lang="en"><head><title>Publication recovery</title></head>
                <body><div id="root"></div><script>${wpI18nStubScript}window.IARF_Settings={nonce:'fixture',user_id:1,root:location.origin+'/wp-json/'};</script>
                <script type="module" src="/main.js"></script></body></html>`);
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

function failedPublication() {
    return {
        id: 42,
        revision_id: 42,
        course_id: 63,
        content_revision: 94,
        revision_state: 'failed',
        current: true,
        terminal: true,
        poll_after: null,
        failure_code: 'compensation_failed',
        failure_message: 'Previous caption activation failed.',
        recommended_action: 'retry_failed_job',
        can_retry: true,
        retryable: true,
        can_retry_after_remediation: false,
        published_revision: 37,
        required_jobs: [
            {
                id: 100,
                job_type: 'caption_publish',
                job_order: 2,
                job_status: 'succeeded',
                attempts: 2,
            },
            {
                id: 102,
                job_type: 'promote',
                job_order: 4,
                job_status: 'dead_letter',
                attempts: 6,
                last_error: 'Previous caption activation failed.',
            },
        ],
    };
}

async function fixture({
    empty = false,
    disabled = false,
    holdWrite = false,
    optionalCaptionRetry = false,
    panel = false,
    frozen = false,
} = {}) {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    const requests = [],
        errors = [];
    let releaseWrite;
    const pendingWrite = new Promise((resolve) => {
        releaseWrite = resolve;
    });
    let status = empty
        ? {
              ...failedPublication(),
              id: 0,
              revision_id: 0,
              revision_state: 'not_requested',
              failure_message: null,
              required_jobs: [],
              can_retry: false,
              recommended_action: 'request_publication',
          }
        : failedPublication();
    if (optionalCaptionRetry) {
        status.required_jobs = [
            { id: 102, job_type: 'caption_sync_deferred', job_status: 'failed', attempts: 1 },
        ];
    }
    page.on('pageerror', (error) => errors.push(String(error)));
    await page.route('**/*', async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.startsWith('/wp-json/')) {
            requests.push({
                method: request.method(),
                path: url.pathname,
                body: request.postDataJSON(),
            });
            if (url.pathname.endsWith('/publication-preview')) {
                return route.fulfill({
                    json: {
                        course_id: 63,
                        content_revision: 94,
                        published_revision_id: 37,
                        review_token: 'a'.repeat(64),
                        reviewed_scope: {
                            candidate_source: frozen ? 'immutable_request' : 'working_draft',
                        },
                        draft_changes: {
                            text: [
                                {
                                    path: 'course.title',
                                    before: 'Previous title',
                                    after: 'Reviewed title',
                                },
                                {
                                    path: 'course.description',
                                    before: null,
                                    after: {
                                        value:
                                            'Repeated context. '.repeat(30) +
                                            'Complete review ending.',
                                    },
                                },
                            ],
                            media: [],
                            localization_workflow: [],
                            other: [],
                        },
                        notification_policy: { announcements: 'default', reminders: 'inherit' },
                        publication_effects: {
                            calendar: [{ syllabus_id: 12, action: 'update' }],
                            zoom_policy: frozen ? 'defer' : 'required',
                        },
                    },
                });
            }
            if (holdWrite && request.method() === 'POST') {
                await pendingWrite;
                return route.fulfill({
                    status: 200,
                    json: { ...failedPublication(), content_revision: 95 },
                });
            }
            if (url.pathname.includes('/courses/64/')) {
                return route.fulfill({
                    json: { ...failedPublication(), course_id: 64, content_revision: 7 },
                });
            }
            if (
                optionalCaptionRetry &&
                request.method() === 'POST' &&
                url.pathname.endsWith('/sync-jobs/102/retry')
            ) {
                status = { ...status, content_revision: 37, revision_state: 'published' };
                return route.fulfill({ json: status });
            }
            if (
                request.method() === 'POST' &&
                url.pathname.endsWith('/publication-requests/42/cancel')
            ) {
                status = {
                    ...status,
                    revision_state: 'cancelled',
                    failure_message: null,
                    can_retry: false,
                    recommended_action: 'request_publication',
                };
                return route.fulfill({ json: { ...status, course_content_revision: 95 } });
            }
            if (request.method() === 'POST' && url.pathname.endsWith('/publication-requests')) {
                status = {
                    ...status,
                    revision_state: 'candidate',
                    terminal: false,
                    failure_code: '',
                    failure_message: null,
                    can_retry: false,
                    recommended_action: 'poll',
                    poll_after: 2,
                    recovery_action: 'resumed',
                    resumed_job_id: 102,
                    required_jobs: status.required_jobs.map((job) =>
                        job.id === 102
                            ? { ...job, job_status: 'queued', attempts: 0, last_error: null }
                            : job,
                    ),
                };
                return route.fulfill({ status: 202, json: status });
            }
            return route.fulfill({ json: status });
        }
        return route.continue();
    });
    await page.goto(`${origin}/${disabled ? '?disabled' : panel ? '?panel' : ''}`);
    return { context, page, requests, errors, releaseWrite };
}

test('publication panel reviews the whole course before sending its exact review token', async () => {
    const f = await fixture({ panel: true });
    try {
        await f.page.getByRole('button', { name: 'Review publication', exact: true }).click();
        const review = f.page.getByRole('dialog', { name: 'Review before publishing' });
        await review.getByText('This publishes the whole saved course', { exact: false }).waitFor();
        // The panel is a narrow box in the workspace; the review has room of its own.
        assert.equal(
            await review.evaluate((node) => node.closest('[aria-label="Course publication"]')),
            null,
            'the review is inside the panel',
        );
        await f.page
            .getByText('The Zoom meetings are checked before the course becomes public.', {
                exact: true,
            })
            .waitFor();
        await f.page.getByText('Show the calendar changes', { exact: true }).click();
        await f.page.getByText('Course session: update listing', { exact: true }).waitFor();
        assert.equal(f.requests.filter((request) => request.method === 'POST').length, 0);
        await f.page.getByText('Show all changes', { exact: true }).click();
        await f.page.getByText('After: Reviewed title', { exact: true }).waitFor();
        await f.page.getByText(/After: .*Complete review ending\./).waitFor();
        const submitted = f.page.waitForResponse(
            (response) => response.request().method() === 'POST',
        );
        await f.page.getByRole('button', { name: 'Publish the course', exact: true }).click();
        await submitted;
        assert.deepEqual(f.requests.find((request) => request.method === 'POST').body, {
            expected_revision: 94,
            expected_preview_token: 'a'.repeat(64),
        });
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('an immutable request review shows deferred Zoom and omits a replacement policy on retry', async () => {
    const f = await fixture({ panel: true, frozen: true });
    try {
        await f.page.getByRole('button', { name: 'Review publication', exact: true }).click();
        await f.page
            .getByText('This continues the publication you asked for earlier', { exact: false })
            .waitFor();
        await f.page
            .getByText('New Zoom meetings may be created a little after publishing', {
                exact: false,
            })
            .waitFor();
        const submitted = f.page.waitForResponse(
            (response) => response.request().method() === 'POST',
        );
        await f.page.getByRole('button', { name: 'Publish the course', exact: true }).click();
        await submitted;
        const write = f.requests.find((request) => request.method === 'POST');
        assert.equal(Object.hasOwn(write.body, 'zoom_policy'), false);
        assert.equal(write.body.expected_preview_token, 'a'.repeat(64));
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('optional caption retry retains the newer working revision', async () => {
    const f = await fixture({ optionalCaptionRetry: true });
    try {
        await f.page.getByTestId('identity').waitFor();
        const response = f.page.waitForResponse((value) => value.request().method() === 'POST');
        await f.page.getByRole('button', { name: 'Retry optional captions', exact: true }).click();
        await response;
        await f.page.waitForTimeout(200);
        assert.equal(await f.page.getByTestId('identity').textContent(), '63:94');
        assert.equal(f.requests.filter((request) => request.method === 'POST').length, 1);
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

for (const action of ['Publish', 'Retry', 'Withdraw']) {
    test(`late ${action} response cannot change a different course revision`, async () => {
        const f = await fixture({ holdWrite: true });
        try {
            await f.page.getByRole('button', { name: 'Retry', exact: true }).waitFor();
            const request = f.page.waitForRequest((value) => value.method() === 'POST');
            await f.page.getByRole('button', { name: action, exact: true }).click();
            await request;
            await f.page.getByRole('button', { name: 'Change course', exact: true }).click();
            assert.equal(await f.page.getByTestId('identity').textContent(), '64:7');
            const response = f.page.waitForResponse((value) => value.request().method() === 'POST');
            f.releaseWrite();
            await response;
            await f.page.waitForTimeout(200);
            assert.equal(await f.page.getByTestId('identity').textContent(), '64:7');
            const writes = f.requests.filter((request) => request.method === 'POST');
            assert.equal(writes.length, 1);
            assert.equal(
                writes[0].path,
                '/wp-json/iarf-lms/v1/courses/63/' +
                    {
                        Publish: 'publication-requests',
                        Retry: 'sync-jobs/102/retry',
                        Withdraw: 'publication/withdraw',
                    }[action],
            );
            if (action !== 'Retry') assert.deepEqual(writes[0].body, { expected_revision: 94 });
            assert.deepEqual(f.errors, []);
        } finally {
            f.releaseWrite();
            await f.context.close();
        }
    });
}

test('reopening a failed publication discovers its jobs without an active candidate or a write', async () => {
    const f = await fixture();
    try {
        await f.page.getByRole('button', { name: 'Retry', exact: true }).waitFor();
        assert.ok(
            f.requests.some(
                (r) => r.method === 'GET' && r.path.endsWith('/courses/63/publication'),
            ),
        );
        assert.equal(f.requests.filter((r) => r.method !== 'GET').length, 0);
        assert.equal(await f.page.getByText('dead_letter', { exact: true }).count(), 1);
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('Publish resumes the existing failed revision and keeps successful caption uploads', async () => {
    const f = await fixture();
    try {
        await f.page.getByRole('button', { name: 'Retry', exact: true }).waitFor();
        const discovery = f.page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname.endsWith('/publication-requests/42') &&
                response.request().method() === 'GET' &&
                response.status() === 200,
        );
        await f.page.getByRole('button', { name: 'Publish', exact: true }).click();
        await f.page.getByText('queued', { exact: true }).waitFor();
        await discovery;
        const writes = f.requests.filter((r) => r.method === 'POST');
        assert.equal(writes.length, 1);
        assert.deepEqual(writes[0].body, { expected_revision: 94 });
        assert.ok(f.requests.some((r) => r.path.endsWith('/publication-requests/42')));
        assert.equal(await f.page.getByText('succeeded', { exact: true }).count(), 1);
        assert.equal(await f.page.getByRole('button', { name: 'Retry', exact: true }).count(), 0);
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('a draft with no publication request is discovered once rather than polled every three seconds', async () => {
    const f = await fixture({ empty: true });
    try {
        await f.page.getByText('Not requested', { exact: true }).waitFor();
        await f.page.waitForTimeout(3250);
        assert.equal(
            f.requests.filter((r) => r.path.endsWith('/courses/63/publication')).length,
            1,
        );
        assert.equal(f.requests.filter((r) => r.method !== 'GET').length, 0);
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('disabled publication feature does not discover requests', async () => {
    const f = await fixture({ disabled: true });
    try {
        await f.page.getByRole('button', { name: 'Publish', exact: true }).waitFor();
        assert.equal(f.requests.length, 0);
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});

test('cancelling a request moves the panel to the revision the server answers with', async () => {
    const f = await fixture({ panel: true });
    try {
        await f.page.getByRole('button', { name: 'Cancel publication request' }).click();
        await f.page.getByRole('button', { name: 'Cancel request', exact: true }).click();
        // The next review builds on this revision; with the old one the server refuses it.
        await f.page.getByText('63:95', { exact: true }).waitFor();
        const cancel = f.requests.find((request) => request.path.endsWith('/42/cancel'));
        assert.deepEqual(cancel.body, { expected_revision: 94 });
        assert.deepEqual(f.errors, []);
    } finally {
        await f.context.close();
    }
});
