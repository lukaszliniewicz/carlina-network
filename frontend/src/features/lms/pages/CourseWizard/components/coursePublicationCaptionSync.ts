import type { CoursePublicationCaptionSync, CoursePublicationJob } from '@/api';
import { displayLocale } from '../../../../../shared/i18n/locale.ts';

/**
 * Drive-first publication keeps YouTube caption synchronization separate from
 * the blocking Library/Drive checks. These helpers keep that separation
 * visible: a published course never looks failed because captions are still
 * syncing, paused on quota, or retrying on their own schedule.
 */

export const CAPTION_SYNC_DEFERRED_JOB_TYPE = 'caption_sync_deferred';

export const CAPTION_SYNC_SLOW_POLL_MS = 60000;

export const CAPTION_SYNC_SLOW_POLL_ERROR_MS = 120000;

export const PUBLICATION_FAST_POLL_MS = 3000;

export const PUBLICATION_FAST_POLL_ERROR_MS = 15000;

export const isDeferredCaptionJob = (
    job: Pick<CoursePublicationJob, 'job_type'> | null | undefined,
): boolean => String(job?.job_type || '') === CAPTION_SYNC_DEFERRED_JOB_TYPE;

export const isCaptionSyncActive = (
    sync:
        | Pick<CoursePublicationCaptionSync, 'status' | 'automatic_retry_scheduled'>
        | null
        | undefined,
): boolean => {
    if (!sync) return false;
    if (sync.status === 'pending' || sync.status === 'syncing' || sync.status === 'quota_wait') {
        return true;
    }
    return sync.status === 'failed' && sync.automatic_retry_scheduled === true;
};

export const hasActiveDeferredCaptionJob = (
    jobs: Pick<CoursePublicationJob, 'job_type' | 'job_status'>[] | null | undefined,
): boolean =>
    Boolean(
        jobs?.some(
            (job) =>
                isDeferredCaptionJob(job) &&
                ['queued', 'running'].includes(String(job.job_status || '')),
        ),
    );

const isFutureTimestamp = (value: string | null | undefined): boolean => {
    if (!value) return false;
    const parsed = Date.parse(value);
    return !Number.isNaN(parsed) && parsed > Date.now();
};

export const isCaptionSyncCooldown = (
    sync:
        | Pick<
              CoursePublicationCaptionSync,
              'status' | 'automatic_retry_scheduled' | 'next_attempt_at'
          >
        | null
        | undefined,
): boolean => {
    if (!sync) return false;
    if (sync.status === 'quota_wait') return true;
    return sync.automatic_retry_scheduled === true && isFutureTimestamp(sync.next_attempt_at);
};

export const resolveCaptionRetryJobId = (
    sync: Pick<CoursePublicationCaptionSync, 'job_id'> | null | undefined,
    jobs: Pick<CoursePublicationJob, 'id' | 'job_type'>[] | null | undefined,
): number | null => {
    const direct = Number(sync?.job_id || 0);
    if (direct > 0) return direct;
    const deferred = (jobs || []).find((job) => isDeferredCaptionJob(job));
    const fallback = Number(deferred?.id || 0);
    return fallback > 0 ? fallback : null;
};

export const canRetryCaptionSync = (
    sync:
        | Pick<
              CoursePublicationCaptionSync,
              'status' | 'can_retry' | 'automatic_retry_scheduled' | 'next_attempt_at' | 'job_id'
          >
        | null
        | undefined,
    jobs: Pick<CoursePublicationJob, 'id' | 'job_type'>[] | null | undefined,
): boolean => {
    if (!sync || sync.status !== 'failed') return false;
    if (sync.can_retry === false) return false;
    if (isCaptionSyncCooldown(sync)) return false;
    return resolveCaptionRetryJobId(sync, jobs) !== null;
};

export const formatCaptionSyncTime = (value: string | null | undefined): string => {
    if (!value) return '';
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) return '';
    // dateStyle/timeStyle cannot be combined with timeZoneName, so the
    // components are spelled out to keep an explicit local zone token.
    return new Intl.DateTimeFormat(displayLocale(), {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        timeZoneName: 'short',
    }).format(parsed);
};

export const isOptionalCaptionSyncRetry = (
    jobId: number | string | null | undefined,
    response:
        | {
              required_jobs?: Pick<CoursePublicationJob, 'id' | 'job_type'>[] | null;
              caption_sync?: Pick<CoursePublicationCaptionSync, 'job_id'> | null;
          }
        | null
        | undefined,
): boolean => {
    const target = Number(jobId || 0);
    if (!target) return false;
    // Prefer the retried job's own type from the response shape...
    const retriedJob = (response?.required_jobs || []).find((job) => Number(job.id) === target);
    if (retriedJob) return isDeferredCaptionJob(retriedJob);
    // ...fall back to the caption sync record when the job list omits it.
    return Number(response?.caption_sync?.job_id || 0) === target;
};

export const shouldShowPublicationFailure = (
    revisionState: string | null | undefined,
    failureMessage: string | null | undefined,
): boolean => String(revisionState || '') === 'failed' && Boolean(failureMessage);
