import { useCallback, useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getCoursePublicationRequest,
    getCurrentCoursePublication,
    requestCoursePublication,
    retryCourseSyncJob,
    withdrawCoursePublication,
} from '@/api';
import type { CoursePublicationStatus } from '@/api';
import type { Course } from '@/types';
import { toast } from '@/shared/feedback';
import { NETWORK_QUERY_GC_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import {
    CAPTION_SYNC_SLOW_POLL_ERROR_MS,
    CAPTION_SYNC_SLOW_POLL_MS,
    PUBLICATION_FAST_POLL_ERROR_MS,
    PUBLICATION_FAST_POLL_MS,
    hasActiveDeferredCaptionJob,
    isCaptionSyncActive,
    isOptionalCaptionSyncRetry,
} from './coursePublicationCaptionSync';
import { __ } from '@/shared/i18n/wordpress';

type PublicationControllerOptions = {
    course: Course;
    expectedRevision: number;
    enabled: boolean;
    onRevisionChange?: (revision: number) => void;
};
type CourseSession = { courseId: number; identity: object };
type RevisionOperation = {
    courseId: number;
    identity: object;
    revision: number;
    expectedPreviewToken?: string;
    acknowledgePublishedTranslationRemoval?: boolean;
};
type RetryOperation = {
    courseId: number;
    identity: object;
    jobId: number;
    publicationRevisionId: number;
};

/** Whether this person may publish the course, whatever the site's publication switch says. */
export const canManagePublication = (course: Course) =>
    Boolean(
        course.capabilities?.can_publish ??
        course.capabilities?.can_publish_course ??
        course.capabilities?.can_manage_course,
    );

export const canPublishCourse = (course: Course, enabled: boolean) =>
    enabled && canManagePublication(course);

export const useCoursePublication = ({
    course,
    expectedRevision,
    enabled,
    onRevisionChange,
}: PublicationControllerOptions) => {
    const queryClient = useQueryClient();
    const [session, setSession] = useState<CourseSession>(() => ({
        courseId: course.id,
        identity: {},
    }));
    if (session.courseId !== course.id) setSession({ courseId: course.id, identity: {} });
    const currentSessionRef = useRef<CourseSession | null>(null);
    const publicationCommandRef = useRef<RevisionOperation | null>(null);
    useEffect(() => {
        currentSessionRef.current = session;
        return () => {
            currentSessionRef.current = null;
        };
    }, [session]);
    const initialRevisionId = Number(
        course.candidate_revision_id || course.active_publication_revision_id || 0,
    );
    const [publicationRevisionId, setPublicationRevisionId] = useState(initialRevisionId);
    const [publicationSnapshot, setPublicationSnapshot] = useState<CoursePublicationStatus | null>(
        null,
    );
    const publicationCourseIdRef = useRef(String(course.id));
    const publicationRevisionIdRef = useRef(initialRevisionId);

    const acceptPublicationRevisionId = useCallback(
        (value: unknown) => {
            const next = Number(value || 0);
            if (
                !next ||
                publicationCourseIdRef.current !== String(course.id) ||
                next <= publicationRevisionIdRef.current
            ) {
                return;
            }
            publicationRevisionIdRef.current = next;
            setPublicationRevisionId(next);
        },
        [course.id],
    );

    const acceptContentRevision = useCallback(
        (response: CoursePublicationStatus) => {
            const next = Number(response.content_revision || 0);
            if (next && publicationCourseIdRef.current === String(course.id)) {
                onRevisionChange?.(next);
            }
        },
        [course.id, onRevisionChange],
    );

    useEffect(() => {
        const next = Number(
            course.candidate_revision_id || course.active_publication_revision_id || 0,
        );
        publicationCourseIdRef.current = String(course.id);
        publicationRevisionIdRef.current = next;
        // Course identity is the boundary for the polled publication state; reset
        // local snapshots before any response for the new course can be accepted.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setPublicationRevisionId(next);
        setPublicationSnapshot(null);
    }, [course.active_publication_revision_id, course.candidate_revision_id, course.id]);

    const publicationMutation = useMutation({
        mutationFn: (operation: RevisionOperation) =>
            requestCoursePublication(
                operation.courseId,
                operation.revision,
                operation.expectedPreviewToken,
                operation.acknowledgePublishedTranslationRemoval,
            ),
        onSuccess: (response, operation) => {
            // The server write still happened after navigation; refresh cached
            // observations while keeping its acknowledgement out of the new editor.
            queryClient.invalidateQueries({ queryKey: ['lms-course'] });
            if (currentSessionRef.current?.identity !== operation.identity) return;
            const revisionId = Number(response.revision_id || response.id || 0);
            acceptPublicationRevisionId(revisionId);
            acceptContentRevision(response);
            setPublicationSnapshot(response);
            toast.success(
                response.recovery_action === 'resumed'
                    ? __(
                          'Publication resumed. Completed steps will not be repeated.',
                          'iarf-network',
                      )
                    : response.recovery_action === 'recovery_wait'
                      ? __(
                            'Publication is already queued or waiting for its scheduled retry.',
                            'iarf-network',
                        )
                      : `Publication queued${
                            response.required_jobs.length
                                ? ` (${response.required_jobs.length} checks)`
                                : ''
                        }.`,
            );
        },
        onError: (error: unknown, operation) => {
            if (currentSessionRef.current?.identity !== operation.identity) return;
            toast.error(
                getApiErrorMessage(error, __('Could not request publication.', 'iarf-network')),
            );
        },
        onSettled: (_response, _error, operation) => {
            if (publicationCommandRef.current === operation) publicationCommandRef.current = null;
        },
    });
    const { mutate: publishRevision, isPending: isPublishing } = publicationMutation;

    const {
        data: polledPublication,
        error: publicationRefreshError,
        refetch: refreshPublication,
        isFetching: isRefreshingPublication,
    } = useQuery({
        // A failed request is not an active candidate. Discover its status after
        // reopening the editor instead of disabling this query and hiding Retry.
        queryKey: [
            'lms-course-publication',
            course.id,
            publicationRevisionId,
            publicationRevisionId > 0 ? null : expectedRevision,
        ],
        queryFn: () =>
            publicationRevisionId > 0
                ? getCoursePublicationRequest(course.id, publicationRevisionId, { silent: true })
                : getCurrentCoursePublication(course.id, { silent: true }),
        enabled,
        refetchInterval: (query) => {
            const revisionState = String(query.state.data?.revision_state || '');
            if (['published', 'failed', 'superseded', 'not_requested'].includes(revisionState)) {
                // A published course stays published while YouTube captions finish
                // separately. Keep a slow refresh for active caption sync instead of
                // stopping entirely or polling every few seconds overnight. A newer
                // failed candidate must not hide the still-published revision's sync.
                if (
                    isCaptionSyncActive(query.state.data?.caption_sync) ||
                    hasActiveDeferredCaptionJob(query.state.data?.required_jobs)
                ) {
                    return query.state.error
                        ? CAPTION_SYNC_SLOW_POLL_ERROR_MS
                        : CAPTION_SYNC_SLOW_POLL_MS;
                }
                return false;
            }
            return query.state.error ? PUBLICATION_FAST_POLL_ERROR_MS : PUBLICATION_FAST_POLL_MS;
        },
        staleTime: 0,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // Publication state is rendered inline with explicit retries; a global
        // timeout toast per 3s poll would be noise, and retries would pile overlapping requests.
        retry: false,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
    const publicationStatus = polledPublication || publicationSnapshot;

    useEffect(() => {
        if (
            !publicationStatus ||
            !['published', 'failed', 'superseded'].includes(publicationStatus.revision_state)
        ) {
            return;
        }
        queryClient.invalidateQueries({ queryKey: ['lms-course'] });
        queryClient.invalidateQueries({ queryKey: ['lms-course-languages', course.id] });
    }, [course.id, publicationStatus, queryClient]);

    const retryMutation = useMutation({
        mutationFn: (operation: RetryOperation) =>
            retryCourseSyncJob(operation.courseId, operation.jobId),
        onSuccess: (response, operation) => {
            const revisionId = Number(response.revision_id || operation.publicationRevisionId);
            queryClient.invalidateQueries({
                queryKey: ['lms-course-publication', operation.courseId, revisionId],
            });
            if (currentSessionRef.current?.identity !== operation.identity) return;
            setPublicationSnapshot(response);
            acceptPublicationRevisionId(revisionId);
            // A deferred caption retry reports the older published content revision;
            // accepting it would roll the editor's expected revision backward.
            if (!isOptionalCaptionSyncRetry(operation.jobId, response)) {
                acceptContentRevision(response);
            }
            toast.success(__('Publication job queued for retry.', 'iarf-network'));
        },
        onError: (error: unknown, operation) => {
            if (currentSessionRef.current?.identity !== operation.identity) return;
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not retry the publication job.', 'iarf-network'),
                ),
            );
        },
    });

    const withdrawalMutation = useMutation({
        mutationFn: (operation: RevisionOperation) =>
            withdrawCoursePublication(operation.courseId, operation.revision),
        onSuccess: (response, operation) => {
            queryClient.invalidateQueries({ queryKey: ['lms-course'] });
            queryClient.invalidateQueries({ queryKey: ['lms-courses'] });
            queryClient.invalidateQueries({
                queryKey: ['lms-course-languages', operation.courseId],
            });
            if (currentSessionRef.current?.identity !== operation.identity) return;
            onRevisionChange?.(Number(response.content_revision || 0));
            publicationRevisionIdRef.current = 0;
            setPublicationRevisionId(0);
            setPublicationSnapshot(null);
            toast.success(__('Course returned to draft.', 'iarf-network'));
        },
        onError: (error: unknown, operation) => {
            if (currentSessionRef.current?.identity !== operation.identity) return;
            toast.error(
                getApiErrorMessage(
                    error,
                    __('Could not return the course to draft.', 'iarf-network'),
                ),
            );
        },
    });

    const canPublish = canPublishCourse(course, enabled);
    const canWithdraw = canPublish && course.status === 'published';

    const requestPublication = useCallback(
        (
            revision = expectedRevision,
            expectedPreviewToken?: string,
            acknowledgePublishedTranslationRemoval = false,
        ) => {
            if (
                !canPublish ||
                isPublishing ||
                publicationCommandRef.current ||
                currentSessionRef.current?.identity !== session.identity
            )
                return;
            const operation = {
                courseId: session.courseId,
                identity: session.identity,
                revision: Number(revision),
                expectedPreviewToken,
                acknowledgePublishedTranslationRemoval,
            };
            // Lock before mutate schedules notifications, including two handlers
            // released by the same draft-preparation promise in one event turn.
            publicationCommandRef.current = operation;
            publishRevision(operation);
        },
        [canPublish, expectedRevision, isPublishing, publishRevision, session],
    );

    return {
        canPublish,
        canWithdraw,
        isPublishing,
        isWithdrawing: withdrawalMutation.isPending,
        isRetrying: retryMutation.isPending,
        publicationStatus,
        publicationRefreshError: publicationRefreshError
            ? getApiErrorMessage(
                  publicationRefreshError,
                  __(
                      'Could not refresh publication status. The last known state is shown.',
                      'iarf-network',
                  ),
              )
            : null,
        isRefreshingPublication,
        refreshPublication: () => {
            void refreshPublication();
        },
        requestPublication,
        withdrawPublication: (revision = expectedRevision) => {
            if (
                !canWithdraw ||
                withdrawalMutation.isPending ||
                currentSessionRef.current?.identity !== session.identity
            )
                return;
            withdrawalMutation.mutate({
                courseId: session.courseId,
                identity: session.identity,
                revision: Number(revision),
            });
        },
        retryJob: (jobId: number) => {
            if (currentSessionRef.current?.identity !== session.identity) return;
            retryMutation.mutate({
                courseId: session.courseId,
                identity: session.identity,
                jobId,
                publicationRevisionId,
            });
        },
    };
};
