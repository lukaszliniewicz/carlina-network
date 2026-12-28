import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    CAPTION_SYNC_DEFERRED_JOB_TYPE,
    CAPTION_SYNC_SLOW_POLL_ERROR_MS,
    CAPTION_SYNC_SLOW_POLL_MS,
    PUBLICATION_FAST_POLL_ERROR_MS,
    PUBLICATION_FAST_POLL_MS,
    canRetryCaptionSync,
    formatCaptionSyncTime,
    hasActiveDeferredCaptionJob,
    isCaptionSyncActive,
    isCaptionSyncCooldown,
    isDeferredCaptionJob,
    isOptionalCaptionSyncRetry,
    resolveCaptionRetryJobId,
    shouldShowPublicationFailure,
} from '../src/features/lms/pages/CourseWizard/components/coursePublicationCaptionSync.ts';

const read = (relativePath: string): string =>
    readFileSync(new URL(`../${relativePath}`, import.meta.url), 'utf8');

type SyncOverrides = {
    status?: 'pending' | 'syncing' | 'quota_wait' | 'failed' | 'complete';
    provider?: string;
    message?: string;
    reason?: string;
    reset_at?: string | null;
    next_attempt_at?: string | null;
    retry_at_source?: 'daily_reset_policy' | 'provider' | 'backoff';
    job_id?: number | null;
    can_retry?: boolean;
    automatic_retry_scheduled?: boolean;
};

const sync = (overrides: SyncOverrides = {}) => ({
    status: 'failed' as const,
    provider: 'youtube',
    message: 'Quota exceeded.',
    ...overrides,
});

const future = () => new Date(Date.now() + 60 * 60 * 1000).toISOString();
const past = () => new Date(Date.now() - 60 * 60 * 1000).toISOString();

test('caption sync stays active while syncing, queued, or waiting on quota', () => {
    assert.equal(isCaptionSyncActive(sync({ status: 'pending' })), true);
    assert.equal(isCaptionSyncActive(sync({ status: 'syncing' })), true);
    assert.equal(isCaptionSyncActive(sync({ status: 'quota_wait' })), true);
    assert.equal(isCaptionSyncActive(sync({ status: 'complete' })), false);
    assert.equal(isCaptionSyncActive(sync({ status: 'failed' })), false);
    assert.equal(
        isCaptionSyncActive(sync({ status: 'failed', automatic_retry_scheduled: true })),
        true,
    );
    assert.equal(isCaptionSyncActive(null), false);
    assert.equal(isCaptionSyncActive(undefined), false);
});

test('quota waits and scheduled automatic retries count as cooldown', () => {
    assert.equal(isCaptionSyncCooldown(sync({ status: 'quota_wait', job_id: 7 })), true);
    assert.equal(
        isCaptionSyncCooldown(
            sync({ status: 'failed', automatic_retry_scheduled: true, next_attempt_at: future() }),
        ),
        true,
    );
    assert.equal(
        isCaptionSyncCooldown(
            sync({ status: 'failed', automatic_retry_scheduled: true, next_attempt_at: past() }),
        ),
        false,
    );
    assert.equal(isCaptionSyncCooldown(sync({ status: 'failed', job_id: 7 })), false);
    assert.equal(isCaptionSyncCooldown(sync({ status: 'complete' })), false);
    assert.equal(isCaptionSyncCooldown(null), false);
});

test('manual retry is only offered for failed syncs outside cooldown', () => {
    const failed = sync({ status: 'failed', job_id: 42, can_retry: true });
    assert.equal(resolveCaptionRetryJobId(failed, []), 42);
    assert.equal(canRetryCaptionSync(failed, []), true);

    assert.equal(
        canRetryCaptionSync(sync({ status: 'quota_wait', job_id: 42, can_retry: true }), []),
        false,
    );
    assert.equal(
        canRetryCaptionSync(sync({ status: 'syncing', job_id: 42, can_retry: true }), []),
        false,
    );
    assert.equal(
        canRetryCaptionSync(sync({ status: 'failed', job_id: 42, can_retry: false }), []),
        false,
    );
    assert.equal(
        canRetryCaptionSync(
            sync({ status: 'failed', automatic_retry_scheduled: true, next_attempt_at: future() }),
            [{ id: 9, job_type: CAPTION_SYNC_DEFERRED_JOB_TYPE }],
        ),
        false,
    );

    const deferredJobs = [{ id: 9, job_type: CAPTION_SYNC_DEFERRED_JOB_TYPE }];
    assert.equal(
        resolveCaptionRetryJobId(sync({ status: 'failed', can_retry: true }), deferredJobs),
        9,
    );
    assert.equal(
        canRetryCaptionSync(sync({ status: 'failed', can_retry: true }), deferredJobs),
        true,
    );
    assert.equal(resolveCaptionRetryJobId(sync({ status: 'failed' }), []), null);
    assert.equal(canRetryCaptionSync(sync({ status: 'failed' }), []), false);
    assert.equal(
        canRetryCaptionSync(sync({ status: 'complete', job_id: 42, can_retry: true }), []),
        false,
    );
});

test('quota reset times render with an explicit local timezone', () => {
    const instant = '2026-09-26T12:00:00.000Z';
    const formatted = formatCaptionSyncTime(instant);
    const withoutZone = new Intl.DateTimeFormat(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    }).format(new Date(instant));
    assert.match(formatted, /2026/);
    assert.ok(
        formatted.startsWith(withoutZone),
        `expected the date-time fields first, got: ${formatted}`,
    );
    const zoneToken = formatted.slice(withoutZone.length).trim();
    assert.ok(zoneToken.length > 0, `expected an explicit timezone token, got: ${formatted}`);
    assert.match(zoneToken, /^(GMT([+-]\d+(:\d+)?)?|UTC([+-]\d+(:\d+)?)?|[A-Za-z_]+([+-]\d+)?)$/);
    assert.equal(formatCaptionSyncTime('not-a-date'), '');
    assert.equal(formatCaptionSyncTime(null), '');
    assert.equal(formatCaptionSyncTime(undefined), '');
});

test('deferred caption jobs never look like blocking failures', () => {
    assert.equal(CAPTION_SYNC_DEFERRED_JOB_TYPE, 'caption_sync_deferred');
    assert.equal(isDeferredCaptionJob({ job_type: 'caption_sync_deferred' }), true);
    assert.equal(isDeferredCaptionJob({ job_type: 'caption_publish' }), false);
    assert.equal(isDeferredCaptionJob(null), false);
    assert.equal(
        hasActiveDeferredCaptionJob([{ job_type: 'caption_sync_deferred', job_status: 'queued' }]),
        true,
    );
    assert.equal(
        hasActiveDeferredCaptionJob([{ job_type: 'caption_sync_deferred', job_status: 'running' }]),
        true,
    );
    assert.equal(
        hasActiveDeferredCaptionJob([
            { job_type: 'caption_sync_deferred', job_status: 'succeeded' },
        ]),
        false,
    );
    assert.equal(
        hasActiveDeferredCaptionJob([{ job_type: 'caption_publish', job_status: 'failed' }]),
        false,
    );
    assert.equal(hasActiveDeferredCaptionJob([]), false);
});

test('core publication failures still surface, published courses do not', () => {
    assert.equal(shouldShowPublicationFailure('failed', 'Something broke.'), true);
    assert.equal(shouldShowPublicationFailure('published', 'Something broke.'), false);
    assert.equal(shouldShowPublicationFailure('failed', ''), false);
    assert.equal(shouldShowPublicationFailure('failed', null), false);
    assert.equal(shouldShowPublicationFailure('candidate', 'Something broke.'), false);
});

test('caption retries never roll the expected revision backward', () => {
    const deferred = [{ id: 9, job_type: CAPTION_SYNC_DEFERRED_JOB_TYPE }];
    const blocking = [{ id: 4, job_type: 'caption_publish' }];
    assert.equal(isOptionalCaptionSyncRetry(9, { required_jobs: deferred }), true);
    assert.equal(isOptionalCaptionSyncRetry(4, { required_jobs: blocking }), false);
    assert.equal(
        isOptionalCaptionSyncRetry(9, { required_jobs: [], caption_sync: { job_id: 9 } }),
        true,
    );
    assert.equal(
        isOptionalCaptionSyncRetry(4, { required_jobs: [], caption_sync: { job_id: 9 } }),
        false,
    );
    assert.equal(isOptionalCaptionSyncRetry(9, { required_jobs: blocking }), false);
    assert.equal(isOptionalCaptionSyncRetry(0, { required_jobs: deferred }), false);
    assert.equal(isOptionalCaptionSyncRetry(9, null), false);
});

test('slow poll constants stay overnight-friendly', () => {
    assert.equal(CAPTION_SYNC_SLOW_POLL_MS, 60000);
    assert.equal(CAPTION_SYNC_SLOW_POLL_ERROR_MS, 120000);
    assert.equal(PUBLICATION_FAST_POLL_MS, 3000);
    assert.equal(PUBLICATION_FAST_POLL_ERROR_MS, 15000);
});

test('published caption sync stays retryable under a newer failed candidate', () => {
    const candidateJobs = [{ id: 41, job_type: 'caption_publish', job_status: 'failed' }];
    const publishedSync = sync({ status: 'failed', job_id: 9, can_retry: true });
    assert.equal(resolveCaptionRetryJobId(publishedSync, candidateJobs), 9);
    assert.equal(canRetryCaptionSync(publishedSync, candidateJobs), true);
    assert.equal(
        isOptionalCaptionSyncRetry(9, {
            required_jobs: candidateJobs,
            caption_sync: { job_id: 9 },
        }),
        true,
    );
    assert.equal(
        isOptionalCaptionSyncRetry(41, {
            required_jobs: candidateJobs,
            caption_sync: { job_id: 9 },
        }),
        false,
    );
});

test('panel renders a separate friendly caption status with local reset times', () => {
    const panel = read('src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx');
    assert.match(panel, /coursePublicationCaptionSync/);
    assert.match(panel, /Expected reset/);
    // The published revision's caption_sync renders even when the outer
    // response describes a newer failed/superseded candidate: no state gate.
    assert.match(panel, /\{captionSync &&\s*\(?\s*<CaptionSyncStatusBlock/);
    assert.match(panel, /Scheduled retry/);
    assert.match(panel, /Retry caption sync/);
    assert.match(panel, /Refresh now/);
    assert.match(panel, /canRetryCaptionSync/);
    assert.match(panel, /shouldShowPublicationFailure/);
    assert.match(panel, /<time/);
    assert.match(panel, /dateTime/);
    assert.match(panel, /role="alert"/);
    assert.match(panel, /role="status"/);
    assert.match(panel, /onRetry\(Number\(job\.id\)\)/);
});

test('terminal states keep polling slowly while the published captions settle', () => {
    const hook = read('src/features/lms/pages/CourseWizard/components/useCoursePublication.ts');
    assert.match(hook, /isCaptionSyncActive/);
    assert.match(hook, /hasActiveDeferredCaptionJob/);
    assert.match(hook, /CAPTION_SYNC_SLOW_POLL_MS/);
    assert.match(hook, /CAPTION_SYNC_SLOW_POLL_ERROR_MS/);
    assert.match(hook, /PUBLICATION_FAST_POLL_MS/);
    assert.match(hook, /PUBLICATION_FAST_POLL_ERROR_MS/);
    // caption_sync belongs to the current published revision even when the
    // outer response is a newer failed/superseded candidate: no published-only gate.
    assert.doesNotMatch(hook, /revisionState === 'published'/);
    // The mounted publication-controller fixture verifies that a caption retry
    // acknowledgement cannot replace the newer working revision.
    assert.match(hook, /retry: false/);
});

test('help text no longer claims YouTube completion blocks publication', () => {
    const catalogueSettings = read(
        'src/features/lms/pages/CourseCatalog/CatalogueSettingsPanel.tsx',
    );
    const panel = read('src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx');
    assert.doesNotMatch(catalogueSettings, /only after Library, Drive, YouTube, captions/);
    assert.match(catalogueSettings, /caption sync continues separately/i);
    assert.match(panel, /Captions on YouTube may take a little longer/);
});

test('API exposes the optional caption sync shape', () => {
    const api = read('src/api/lms.ts');
    assert.match(api, /caption_sync\?: CoursePublicationCaptionSync \| null/);
    assert.match(api, /quota_wait/);
    assert.match(api, /reset_at\?: string \| null/);
    assert.match(api, /next_attempt_at\?: string \| null/);
    assert.match(api, /retry_at_source\?:/);
    assert.match(api, /automatic_retry_scheduled\?: boolean/);
});

test('a failed newer candidate does not stop polling published caption work', () => {
    const hook = read('src/features/lms/pages/CourseWizard/components/useCoursePublication.ts');
    const terminalBlock = hook.slice(
        hook.indexOf('refetchInterval:'),
        hook.indexOf('staleTime:', hook.indexOf('refetchInterval:')),
    );
    assert.match(terminalBlock, /\['published', 'failed', 'superseded', 'not_requested'\]/);
    assert.match(terminalBlock, /isCaptionSyncActive\(query\.state\.data\?\.caption_sync\)/);
    assert.doesNotMatch(terminalBlock, /revisionState\s*===\s*['"]published['"]/);
    assert.match(terminalBlock, /CAPTION_SYNC_SLOW_POLL_MS/);
});
