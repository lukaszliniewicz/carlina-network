import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import type { Course } from '@/types';
import type {
    CoursePublicationCaptionSync,
    CoursePublicationJob,
    CoursePublicationStatus,
    CoursePublicationPreview,
} from '@/api';
import { cancelCoursePublicationRequest, getCoursePublicationPreview } from '@/api';
import { Heading } from '@/shared/components/ui';
import Icon from '@/shared/components/Icon';
import { useCoursePublication } from './useCoursePublication';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import {
    canRetryCaptionSync,
    formatCaptionSyncTime,
    isCaptionSyncActive,
    isDeferredCaptionJob,
    resolveCaptionRetryJobId,
    shouldShowPublicationFailure,
} from './coursePublicationCaptionSync';
import { __, sprintf } from '@/shared/i18n/wordpress';

const CoursePublicationReview = lazy(() =>
    loadChunkWithRecovery(() => import('./CoursePublicationReview')),
);

type BeforePublishResult = boolean | number | void;

type CaptionSyncTone = 'amber' | 'red' | 'green';

const captionSyncCopy = (
    status: string,
): { title: string; body: string; tone: CaptionSyncTone } => {
    switch (status) {
        case 'pending':
            return {
                title: __('YouTube captions queued', 'iarf-network'),
                body: __(
                    'Caption updates are waiting to sync. The course stays published and playable with its built-in subtitles meanwhile.',
                    'iarf-network',
                ),
                tone: 'amber',
            };
        case 'syncing':
            return {
                title: __('Syncing YouTube captions…', 'iarf-network'),
                body: __(
                    'Caption updates are on their way to YouTube. This can take a few minutes; the course stays published meanwhile.',
                    'iarf-network',
                ),
                tone: 'amber',
            };
        case 'quota_wait':
            return {
                title: __('YouTube captions paused (daily quota)', 'iarf-network'),
                body: __(
                    'The daily YouTube API quota is used up. The course stays published and playable; captions retry automatically after the reset.',
                    'iarf-network',
                ),
                tone: 'amber',
            };
        case 'failed':
            return {
                title: __('YouTube caption sync needs attention', 'iarf-network'),
                body: __(
                    'Caption sync hit a problem, but the course stays published with its built-in subtitles.',
                    'iarf-network',
                ),
                tone: 'red',
            };
        default:
            return {
                title: __('YouTube captions up to date', 'iarf-network'),
                body: __('All caption updates finished syncing to YouTube.', 'iarf-network'),
                tone: 'green',
            };
    }
};

const captionSyncToneClass: Record<CaptionSyncTone, string> = {
    amber: 'border-amber-200 bg-amber-50 text-amber-900',
    red: 'border-red-200 bg-red-50 text-red-700',
    green: 'border-green-200 bg-green-50 text-green-700',
};

const captionSyncIcon: Record<CaptionSyncTone, string> = {
    amber: 'clock',
    red: 'exclamation-triangle',
    green: 'check-circle',
};

type CaptionSyncStatusBlockProps = {
    captionSync: CoursePublicationCaptionSync;
    jobs?: CoursePublicationJob[];
    isRetrying: boolean;
    isRefreshing?: boolean;
    onRefresh?: () => void;
    onRetry: (jobId: number) => void;
};

const CaptionSyncStatusBlock = ({
    captionSync,
    jobs,
    isRetrying,
    isRefreshing,
    onRefresh,
    onRetry,
}: CaptionSyncStatusBlockProps) => {
    const copy = captionSyncCopy(String(captionSync.status || ''));
    const retryJobId = resolveCaptionRetryJobId(captionSync, jobs);
    const showRetry = canRetryCaptionSync(captionSync, jobs) && retryJobId !== null;
    const syncing = isCaptionSyncActive(captionSync);
    const detailMessage = String(captionSync.message || '').trim();
    const reasonLabel = String(captionSync.reason || '')
        .trim()
        .replace(/_/g, ' ');
    const resetRaw = String(captionSync.reset_at || '');
    const resetTime = formatCaptionSyncTime(captionSync.reset_at);
    const nextAttemptRaw = String(captionSync.next_attempt_at || '');
    const nextAttemptTime = formatCaptionSyncTime(captionSync.next_attempt_at);
    return (
        <div
            aria-label={__('YouTube caption synchronization', 'iarf-network')}
            role={copy.tone === 'red' ? 'alert' : 'status'}
            className={`mt-2 rounded border p-2 ${captionSyncToneClass[copy.tone]}`}
        >
            <div className="flex items-center gap-1.5 font-bold">
                <Icon name={captionSyncIcon[copy.tone]} /> {copy.title}
            </div>
            <p className="mt-1 font-normal leading-5">{copy.body}</p>
            {detailMessage && <p className="mt-1 break-words font-normal">{detailMessage}</p>}
            {!detailMessage && reasonLabel && (
                <p className="mt-1 font-normal">
                    {sprintf(__('Reason: %s', 'iarf-network'), reasonLabel)}
                </p>
            )}
            {resetRaw && (
                <div className="mt-1 flex justify-between gap-3">
                    <span>{__('Expected reset', 'iarf-network')}</span>
                    <strong className="text-right">
                        <time dateTime={resetRaw}>{resetTime || resetRaw}</time>
                    </strong>
                </div>
            )}
            {resetRaw && (
                <p className="mt-1 font-normal">
                    {__('Estimated from the daily quota policy.', 'iarf-network')}
                </p>
            )}
            {nextAttemptRaw && (
                <div className="mt-1 flex justify-between gap-3">
                    <span>{__('Scheduled retry', 'iarf-network')}</span>
                    <strong className="text-right">
                        <time dateTime={nextAttemptRaw}>
                            {nextAttemptTime || nextAttemptRaw}
                            {captionSync.automatic_retry_scheduled
                                ? ' · ' + __('automatic', 'iarf-network')
                                : ''}
                        </time>
                    </strong>
                </div>
            )}
            {captionSync.automatic_retry_scheduled &&
                (syncing || captionSync.status === 'failed') && (
                    <p className="mt-1 font-normal">
                        {__('No action needed: retry is scheduled automatically.', 'iarf-network')}
                    </p>
                )}
            <div className="mt-2 flex flex-wrap gap-2">
                {showRetry && (
                    <button
                        type="button"
                        onClick={() => onRetry(retryJobId)}
                        disabled={isRetrying}
                        className="rounded border border-red-200 bg-white px-2 py-1 font-bold text-red-700 disabled:opacity-50"
                    >
                        {__('Retry caption sync', 'iarf-network')}
                    </button>
                )}
                {syncing && onRefresh && (
                    <button
                        type="button"
                        onClick={onRefresh}
                        disabled={isRefreshing}
                        className="rounded border border-gray-300 bg-white px-2 py-1 font-bold text-gray-700 disabled:opacity-50"
                    >
                        {isRefreshing
                            ? __('Refreshing…', 'iarf-network')
                            : __('Refresh now', 'iarf-network')}
                    </button>
                )}
            </div>
            {syncing && (
                <p className="mt-1 font-normal">
                    {__(
                        'Status refreshes automatically about once a minute while captions sync.',
                        'iarf-network',
                    )}
                </p>
            )}
        </div>
    );
};

type PublicationStatusCardProps = {
    course: Course;
    publicationStatus?: CoursePublicationStatus | null;
    isRetrying: boolean;
    refreshError?: string | null;
    isRefreshing?: boolean;
    onRefresh?: () => void;
    onRetry: (jobId: number) => void;
    className?: string;
    workingRevision?: number;
    saveState?: 'saved' | 'unsaved' | 'syncing' | 'conflict' | 'error';
};

export const PublicationStatusCard = ({
    course,
    publicationStatus,
    isRetrying,
    onRetry,
    className = '',
    refreshError,
    isRefreshing,
    onRefresh,
    workingRevision,
    saveState,
}: PublicationStatusCardProps) => {
    const rawState = String(
        publicationStatus?.revision_state ||
            (course.sync_state === 'dirty' ? 'dirty' : course.publication_state) ||
            'draft',
    );
    const stateLabel =
        rawState === 'dirty'
            ? __('Working draft differs from public version', 'iarf-network')
            : String(rawState)
                  .replace(/_/g, ' ')
                  .replace(/^./, (character) => character.toUpperCase());
    const saveLabel =
        saveState === 'saved'
            ? __('Draft saved automatically', 'iarf-network')
            : saveState === 'syncing'
              ? __('Saving draft…', 'iarf-network')
              : saveState === 'unsaved'
                ? __('Draft save pending', 'iarf-network')
                : saveState === 'conflict'
                  ? __('Conflict: choose a version', 'iarf-network')
                  : saveState === 'error'
                    ? __('Draft save failed', 'iarf-network')
                    : '';
    const jobs = publicationStatus?.required_jobs || [];
    const captionSync = publicationStatus?.caption_sync ?? null;
    // Deferred caption jobs are reported in the dedicated caption block below;
    // they never turn a successfully published course into a failure.
    const visibleJobs = jobs.filter((job) => !isDeferredCaptionJob(job));
    const showFailureMessage = shouldShowPublicationFailure(
        publicationStatus?.revision_state,
        publicationStatus?.failure_message,
    );
    return (
        <div
            className={`rounded-lg border border-gray-200 bg-white p-3 text-xs text-gray-600 ${className}`}
        >
            <div className="mb-2 font-bold text-gray-800">{__('Publication', 'iarf-network')}</div>
            <div className="flex justify-between gap-3">
                <span>
                    {course.status === 'published'
                        ? __('Public version', 'iarf-network')
                        : __('Last public version', 'iarf-network')}
                </span>
                <strong>{course.published_revision || __('None', 'iarf-network')}</strong>
            </div>
            {workingRevision !== undefined && (
                <div className="mt-1 flex justify-between gap-3">
                    <span>{__('Working version', 'iarf-network')}</span>
                    <strong>{workingRevision}</strong>
                </div>
            )}
            <div className="mt-1 flex justify-between gap-3">
                <span>{__('Status', 'iarf-network')}</span>
                <strong className="text-right">{stateLabel}</strong>
            </div>
            {saveLabel && (
                <div
                    className={`mt-2 flex items-center gap-1.5 rounded-md px-2 py-1.5 font-semibold ${saveState === 'saved' ? 'bg-green-50 text-green-700' : saveState === 'error' || saveState === 'conflict' ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700'}`}
                >
                    <Icon name={saveState === 'saved' ? 'check-circle' : 'save'} /> {saveLabel}
                </div>
            )}
            {refreshError && (
                <div
                    role="status"
                    className="mt-2 rounded border border-amber-200 bg-amber-50 p-2 text-amber-900"
                >
                    {refreshError}
                    {onRefresh && (
                        <button
                            type="button"
                            onClick={onRefresh}
                            disabled={isRefreshing}
                            className="ml-2 font-bold underline disabled:opacity-50"
                        >
                            {__('Refresh status', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}
            {captionSync && (
                <CaptionSyncStatusBlock
                    captionSync={captionSync}
                    jobs={jobs}
                    isRetrying={isRetrying}
                    isRefreshing={isRefreshing}
                    onRefresh={onRefresh}
                    onRetry={onRetry}
                />
            )}
            {showFailureMessage && (
                <div
                    role="alert"
                    className="mt-2 rounded border border-red-200 bg-red-50 p-2 text-red-700"
                >
                    {publicationStatus?.failure_message}
                </div>
            )}
            {visibleJobs.length ? (
                <div className="mt-3 space-y-2">
                    {visibleJobs.map((job) => (
                        <div key={job.id} className="rounded border border-gray-100 bg-gray-50 p-2">
                            <div className="flex items-center justify-between gap-2">
                                <span className="font-semibold">
                                    {String(job.job_type || '').replace(/_/g, ' ')}
                                </span>
                                <span className="font-bold">{job.job_status}</span>
                            </div>
                            {job.last_error && (
                                <div className="mt-1 break-words text-red-700">
                                    {job.last_error}
                                </div>
                            )}
                            {['failed', 'dead_letter'].includes(job.job_status) && (
                                <button
                                    type="button"
                                    onClick={() => onRetry(Number(job.id))}
                                    disabled={isRetrying}
                                    className="mt-2 rounded border border-red-200 bg-white px-2 py-1 font-bold text-red-700 disabled:opacity-50"
                                >
                                    {__('Retry', 'iarf-network')}
                                </button>
                            )}
                        </div>
                    ))}
                </div>
            ) : (
                <>
                    {typeof course.sync_state === 'object' && course.sync_state?.pending_jobs ? (
                        <div className="mt-2 text-amber-700">
                            {sprintf(
                                __('%d background job(s) pending', 'iarf-network'),
                                course.sync_state.pending_jobs,
                            )}
                        </div>
                    ) : null}
                    {typeof course.sync_state === 'string' &&
                    course.sync_state &&
                    course.sync_state !== 'dirty' ? (
                        <div className="mt-2 text-gray-500">
                            {String(course.sync_state).replace(/_/g, ' ')}
                        </div>
                    ) : null}
                </>
            )}
        </div>
    );
};

type CoursePublicationPanelProps = {
    course: Course;
    expectedRevision: number;
    enabled: boolean;
    beforePublish?: () => Promise<BeforePublishResult>;
    publishDisabledReason?: string;
    onRevisionChange?: (revision: number) => void;
};

export default function CoursePublicationPanel({
    course,
    expectedRevision,
    enabled,
    beforePublish,
    publishDisabledReason,
    onRevisionChange,
}: CoursePublicationPanelProps) {
    const [review, setReview] = useState<CoursePublicationPreview | null>(null);
    const [reviewing, setReviewing] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const activeCourseIdRef = useRef<number | null>(course.id);
    useEffect(() => {
        activeCourseIdRef.current = course.id;
        return () => {
            activeCourseIdRef.current = null;
        };
    }, [course.id]);
    const currentReview = review?.course_id === Number(course.id) ? review : null;
    const publication = useCoursePublication({
        course,
        expectedRevision,
        enabled,
        onRevisionChange,
    });

    const handlePublish = async () => {
        if (publishDisabledReason || reviewing) return;
        const reviewedCourseId = course.id;
        setReviewing(true);
        setReview(null);
        try {
            const prepared = beforePublish ? await beforePublish() : undefined;
            if (prepared === false || activeCourseIdRef.current !== reviewedCourseId) return;
            const preview = await getCoursePublicationPreview(
                reviewedCourseId,
                typeof prepared === 'number' ? prepared : expectedRevision,
            );
            if (activeCourseIdRef.current !== reviewedCourseId) return;
            if (!/^[a-f0-9]{64}$/i.test(preview.review_token))
                throw new Error(
                    __(
                        'The publication review is unavailable. Refresh and try again.',
                        'iarf-network',
                    ),
                );
            setReview(preview);
        } catch (error) {
            if (activeCourseIdRef.current === reviewedCourseId)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Could not review this publication.', 'iarf-network'),
                    ),
                );
        } finally {
            setReviewing(false);
        }
    };

    const handleCancelCandidate = async () => {
        const candidate = publication.publicationStatus;
        if (!candidate || cancelling || !publication.canPublish) return;
        if (
            !(await confirmDialog({
                title: __('Cancel this publication request?', 'iarf-network'),
                message: __(
                    'The current published course stays available. This stops the pending request and keeps its working draft and uploaded files.',
                    'iarf-network',
                ),
                confirmLabel: __('Cancel request', 'iarf-network'),
            }))
        )
            return;
        setCancelling(true);
        const cancelledCourseId = course.id;
        try {
            const cancelled = await cancelCoursePublicationRequest(
                course.id,
                candidate.revision_id,
                expectedRevision,
            );
            if (activeCourseIdRef.current !== cancelledCourseId) return;
            // Cancelling moves the course on, so the next review or edit builds on the new revision.
            if (cancelled.course_content_revision)
                onRevisionChange?.(cancelled.course_content_revision);
            setReview(null);
            publication.refreshPublication();
            toast.success(__('Publication request cancelled.', 'iarf-network'));
        } catch (error) {
            if (activeCourseIdRef.current === cancelledCourseId)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __(
                            'Could not cancel this request. A running operation may need to finish first.',
                            'iarf-network',
                        ),
                    ),
                );
        } finally {
            setCancelling(false);
        }
    };

    const handleWithdraw = async () => {
        if (
            !(await confirmDialog({
                title: __('Return this course to draft?', 'iarf-network'),
                message: __(
                    'The course disappears from the course and Library listings. Its future sessions leave the calendar and no reminders are sent until you publish it again. Its content, media, meetings and last public version are kept.',
                    'iarf-network',
                ),
                confirmLabel: __('Return to draft', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        publication.withdrawPublication(expectedRevision);
    };

    return (
        <section
            aria-label={__('Course publication', 'iarf-network')}
            className="mb-6 rounded-xl border border-blue-200 bg-blue-50/60 p-4 shadow-sm"
        >
            <div className="flex flex-col gap-4">
                <div>
                    <Heading as="h2" size="body" weight="bold" className="text-gray-900">
                        {__('Publishing this course', 'iarf-network')}
                    </Heading>
                    <p className="mt-1 text-sm text-gray-600">
                        {course.status === 'published'
                            ? __(
                                  'The course is public. What you change from now on stays a draft until you publish again.',
                                  'iarf-network',
                              )
                            : __(
                                  'Publishing makes the saved course public once all checks have passed.',
                                  'iarf-network',
                              )}
                    </p>
                    <p className="mt-1 text-sm text-gray-600">
                        {__(
                            'Captions on YouTube may take a little longer. The course is public meanwhile, and their progress is shown below.',
                            'iarf-network',
                        )}
                    </p>
                    {publication.canPublish && publishDisabledReason && (
                        <p role="status" className="mt-2 text-sm font-semibold text-amber-800">
                            {publishDisabledReason}
                        </p>
                    )}
                    {publication.canPublish && (
                        <button
                            type="button"
                            onClick={() => void handlePublish()}
                            disabled={
                                reviewing ||
                                publication.isPublishing ||
                                Boolean(publishDisabledReason)
                            }
                            className="mt-3 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white disabled:opacity-50"
                        >
                            {reviewing
                                ? __('Preparing review…', 'iarf-network')
                                : publication.isPublishing
                                  ? __('Queuing…', 'iarf-network')
                                  : __('Review publication', 'iarf-network')}
                        </button>
                    )}
                    {currentReview && publication.canPublish && (
                        <Suspense
                            fallback={
                                <p role="status">{__('Opening the review…', 'iarf-network')}</p>
                            }
                        >
                            <CoursePublicationReview
                                review={currentReview}
                                course={course}
                                disabled={
                                    publication.isPublishing || Boolean(publishDisabledReason)
                                }
                                onPublish={(acknowledgePublishedTranslationRemoval) => {
                                    publication.requestPublication(
                                        currentReview.content_revision,
                                        currentReview.review_token,
                                        acknowledgePublishedTranslationRemoval,
                                    );
                                    setReview(null);
                                }}
                                onKeepEditing={() => setReview(null)}
                            />
                        </Suspense>
                    )}
                    {publication.canPublish &&
                        publication.publicationStatus &&
                        ['candidate', 'failed'].includes(
                            publication.publicationStatus.revision_state,
                        ) && (
                            <button
                                type="button"
                                disabled={cancelling || publication.isPublishing}
                                className="ml-2 mt-3 rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold disabled:opacity-50"
                                onClick={() => void handleCancelCandidate()}
                            >
                                {cancelling
                                    ? __('Cancelling…', 'iarf-network')
                                    : __('Cancel publication request', 'iarf-network')}
                            </button>
                        )}
                    {publication.canWithdraw && (
                        <button
                            type="button"
                            onClick={() => void handleWithdraw()}
                            disabled={publication.isWithdrawing || publication.isPublishing}
                            className="ml-2 mt-3 rounded-lg border border-red-200 bg-white px-4 py-2 text-sm font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                        >
                            {publication.isWithdrawing
                                ? __('Returning to draft…', 'iarf-network')
                                : __('Return to draft', 'iarf-network')}
                        </button>
                    )}
                </div>
                <PublicationStatusCard
                    course={course}
                    publicationStatus={publication.publicationStatus}
                    refreshError={publication.publicationRefreshError}
                    isRefreshing={publication.isRefreshingPublication}
                    onRefresh={publication.refreshPublication}
                    isRetrying={publication.isRetrying}
                    onRetry={publication.retryJob}
                    className="w-full"
                />
            </div>
        </section>
    );
}
