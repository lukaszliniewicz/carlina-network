import { toast } from '@/shared/feedback';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useLocation, useNavigate, useParams } from 'react-router';
import {
    claimCourseTranslationInvitation,
    getCourse,
    enrollCourse,
    updateCourseProgress,
} from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import {
    courseReadLanguage,
    isCourseOverviewPath,
    resolveCourseEquivalentRedirect,
} from './prefixedContentLanguage';
import { CourseContext, type CourseContextValue } from './courseContextState';
import { invalidateAfterProgress } from './useCourseLearning';
import { opensWholeCourse } from '../../share/shareLinks';
import { useOpenedShareLink } from '../../share/useOpenedShareLink';
import type { Course } from '@/types';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import { courseManagementPath } from '../../utils/permalinks';
import { themeDecidedRoute } from '../../contentLanguageChoice';
import { pageLanguagePreference } from '../../pageLanguage';
import { recordCourseEquivalents } from '@/shared/navigation/prefixedRoutes';

const settings = window.IARF_Settings || { user_id: 0 };

const translationInviteTokenFromFragment = () => {
    if (typeof window === 'undefined') return '';
    const token =
        new URLSearchParams(window.location.hash.replace(/^#/, '')).get('translator-invite') || '';
    return /^[A-Za-z0-9_-]{43}$/.test(token) ? token : '';
};

const clearTranslationInviteFragment = () => {
    if (typeof window === 'undefined' || !window.location.hash) return;
    const next = `${window.location.pathname}${window.location.search}`;
    window.history.replaceState(window.history.state, document.title, next);
};

export function CourseProvider({ children }: { children: ReactNode }) {
    const { id } = useParams<{ id: string }>();
    const location = useLocation();
    const previewDraft = new URLSearchParams(location.search).get('view') === 'working_draft';
    const languagePreference = pageLanguagePreference(
        location.search,
        window.IARF_Settings?.content_language,
    );
    const { requestedLanguage: preferredLanguage, useSiteDefaultFallback } = languagePreference;
    const requestedLanguage = courseReadLanguage({
        origin: languagePreference.origin,
        requestedLanguage: preferredLanguage,
        signedIn: parseInt(String(settings.user_id), 10) > 0,
    });
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const [translationInviteToken] = useState(translationInviteTokenFromFragment);
    const [translationInviteClaimPending, setTranslationInviteClaimPending] = useState(
        Boolean(translationInviteToken),
    );
    const claimedInviteRef = useRef('');

    useEffect(() => {
        if (!translationInviteToken) return;
        let active = true;
        if (parseInt(String(settings.user_id), 10) <= 0) {
            // Preserve the fragment: it is never sent in HTTP requests and is
            // the only recovery path after the recipient signs in elsewhere.
            toast.error(
                __(
                    'Sign in, then reopen or continue this translator invitation link to claim access.',
                    'iarf-network',
                ),
            );
            void Promise.resolve().then(() => {
                if (active) setTranslationInviteClaimPending(false);
            });
            return () => {
                active = false;
            };
        }
        if (claimedInviteRef.current === translationInviteToken) return;
        claimedInviteRef.current = translationInviteToken;
        // A fragment is never sent in HTTP requests. Once the signed-in claim
        // is about to run, remove it so it cannot leak through copy/history.
        clearTranslationInviteFragment();
        void claimCourseTranslationInvitation(translationInviteToken)
            .then((response) => {
                if (!active) return;
                toast.success(
                    response.idempotent
                        ? __('Translator access is already active.', 'iarf-network')
                        : __('Translator access granted.', 'iarf-network'),
                );
                queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
                queryClient.invalidateQueries({ queryKey: ['lms-course-languages'] });
                queryClient.invalidateQueries({ queryKey: ['lms-course-localizations'] });
                navigate(
                    `${courseManagementPath(response.course_id, 'translations')}?language=${encodeURIComponent(response.language)}`,
                    { replace: true },
                );
            })
            .catch((error: unknown) => {
                if (active)
                    toast.error(
                        getApiErrorMessage(
                            error,
                            __('Could not claim this translator invitation.', 'iarf-network'),
                        ),
                    );
            })
            .finally(() => {
                if (active) setTranslationInviteClaimPending(false);
            });
        return () => {
            active = false;
        };
    }, [id, navigate, queryClient, translationInviteToken]);

    const { shareLink, retryShareLink } = useOpenedShareLink(id);

    // Tour & Enrollment State
    const [runTour, setRunTour] = useState(false);
    const [tourStepIndex, setTourStepIndex] = useState(0);
    const [showWelcomePrompt, setShowWelcomePrompt] = useState(false);

    const {
        data: loadedCourse,
        isLoading,
        isPlaceholderData,
        isFetching,
        refetch,
        error: courseError,
    } = useQuery({
        queryKey: [
            'lms-course',
            id,
            requestedLanguage || 'site-default',
            useSiteDefaultFallback,
            previewDraft,
        ],
        queryFn: () =>
            getCourse(id!, requestedLanguage, {
                useSiteDefaultFallback,
                ...(previewDraft ? { view: 'working_draft' as const } : {}),
            }),
        enabled: !!id && !translationInviteClaimPending && shareLink !== 'opening',
        staleTime: previewDraft ? 0 : NETWORK_QUERY_STALE_TIME.routeMetadata,
        retry: previewDraft ? false : undefined,
        gcTime: NETWORK_QUERY_GC_TIME.long,
        // Changing language for the same course should retain its revealed
        // shell while localized content arrives. Never reuse another course's
        // data for a new route.
        placeholderData: (previousCourse, previousQuery) =>
            previousQuery?.queryKey[1] === id && previousQuery?.queryKey[4] === previewDraft
                ? previousCourse
                : undefined,
    });

    const courseLoadFailed = Boolean(courseError) && getApiErrorStatus(courseError) !== 404;

    // Never retain a cached draft after its next access check fails.
    const course = previewDraft && courseError ? undefined : loadedCourse;
    const isReadOnlyPreview = Boolean(course?.read_only_preview);

    /**
     * A saved language preference is a standing request. On the overview it
     * forwards once to that language's prefixed URL when the course has one;
     * an unavailable or source-language preference stays on this page.
     * Where the theme's runtime is on the page, the route the document loaded
     * at is the theme's call (it forwards before first paint, or deliberately
     * stays); this forwarder then only follows in-app navigation.
     */
    const forwardedEquivalentRef = useRef('');
    useEffect(() => {
        if (!course || previewDraft || typeof window === 'undefined') return;
        if (themeDecidedRoute(settings)) return;
        const target = resolveCourseEquivalentRedirect({
            origin: languagePreference.origin,
            requestedLanguage: preferredLanguage,
            sourceLanguage: course.source_language,
            equivalents: course.equivalents,
            isOverviewRoute: isCourseOverviewPath(
                location.pathname,
                window.IARF_Settings?.app_root || '/network',
            ),
            signedIn: parseInt(String(settings.user_id), 10) > 0,
            search: window.location.search,
            hash: window.location.hash,
        });
        if (!target || forwardedEquivalentRef.current === target) return;
        forwardedEquivalentRef.current = target;
        window.location.replace(target);
    }, [course, languagePreference.origin, location.pathname, previewDraft, preferredLanguage]);

    /**
     * Every read says which languages the course has an equivalent in; the
     * prefixed router uses that to keep or drop the prefix on later links.
     * This page itself stays where the server served it, translated or not.
     */
    useEffect(() => {
        if (course) recordCourseEquivalents(course);
    }, [course]);

    const enrollMutation = useMutation({
        mutationFn: () =>
            isReadOnlyPreview
                ? Promise.reject(
                      new Error(
                          __(
                              'Enrolment is unavailable in a read-only draft preview.',
                              'iarf-network',
                          ),
                      ),
                  )
                : enrollCourse(course?.id ?? id!),
        onSuccess: (response) => {
            if (!['active', 'completed'].includes(response.status)) {
                toast.error(__('Your registration is awaiting approval.', 'iarf-network'));
                return;
            }
            queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            queryClient.invalidateQueries({ queryKey: ['lms-courses'] });
            setShowWelcomePrompt(true);
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to enrol', 'iarf-network'))),
    });

    const progressMutation = useMutation({
        mutationFn: ({ sessionId, completed }: { sessionId: number; completed: boolean }) =>
            isReadOnlyPreview
                ? Promise.reject(
                      new Error(
                          __(
                              'Progress tracking is unavailable in a read-only draft preview.',
                              'iarf-network',
                          ),
                      ),
                  )
                : updateCourseProgress(course?.id ?? id!, { syllabus_id: sessionId, completed }),
        // The tick shows at once; a refusal takes it back.
        onMutate: async ({ sessionId, completed }) => {
            await queryClient.cancelQueries({ queryKey: ['lms-course', id] });
            const before = queryClient.getQueriesData<Course>({ queryKey: ['lms-course', id] });
            queryClient.setQueriesData<Course>({ queryKey: ['lms-course', id] }, (loaded) => {
                if (!loaded) return loaded;
                const others = (loaded.user_progress ?? []).filter(
                    (unitId) => Number(unitId) !== Number(sessionId),
                );
                return {
                    ...loaded,
                    user_progress: completed ? [...others, Number(sessionId)] : others,
                };
            });
            return { before };
        },
        onError: (_error, _variables, context) => {
            for (const [key, loaded] of context?.before ?? [])
                queryClient.setQueryData(key, loaded);
            toast.error(__('Failed to update progress', 'iarf-network'));
        },
        onSettled: () => {
            void queryClient.invalidateQueries({ queryKey: ['lms-course', id] });
            void invalidateAfterProgress(queryClient, course?.id ?? id!);
        },
    });
    const { mutate: enroll, isPending: isEnrollmentPending } = enrollMutation;
    const { mutate: updateProgress, isPending: isProgressPending } = progressMutation;

    const value = useMemo<CourseContextValue>(
        () => ({
            course,
            // A course waiting for its link to be opened is loading too, not missing.
            isLoading:
                isLoading ||
                translationInviteClaimPending ||
                (shareLink === 'opening' && !loadedCourse),
            // Another language of the same course is loading; the previous one stays shown.
            isLanguageChanging: isPlaceholderData,
            // A read that failed for a reason other than the course not existing.
            courseLoadFailed,
            // It failed after a switch: the course has loaded here in another language.
            languageLoadFailed:
                courseLoadFailed &&
                queryClient
                    .getQueriesData<Course>({ queryKey: ['lms-course', id] })
                    .some(
                        ([key, data]) =>
                            data !== undefined && key[2] !== (requestedLanguage || 'site-default'),
                    ),
            courseRetrying: courseLoadFailed && isFetching,
            reloadCourse: () => {
                void refetch();
            },
            courseId: course?.id ?? id,
            isLoggedIn: parseInt(String(settings.user_id), 10) > 0,
            isEnrolled: isReadOnlyPreview ? false : course?.is_enrolled,
            isInstructor: isReadOnlyPreview ? false : course?.is_instructor,
            canManageCourse:
                !isReadOnlyPreview && (course?.capabilities?.can_manage_course ?? false),
            hasFullAccess: course?.capabilities
                ? opensWholeCourse(course)
                : Boolean(course?.is_enrolled || course?.is_instructor),
            shareLink,
            retryShareLink,
            // Course staff analysts read the discussion without posting in it.
            canReadDiscussion:
                !isReadOnlyPreview &&
                (course?.capabilities?.can_read_discussion ??
                    course?.capabilities?.can_join_discussion ??
                    Boolean(course?.is_enrolled || course?.is_instructor)),
            canJoinDiscussion:
                !isReadOnlyPreview &&
                (course?.capabilities?.can_join_discussion ??
                    Boolean(course?.is_enrolled || course?.is_instructor)),
            canViewParticipants:
                !isReadOnlyPreview &&
                (course?.capabilities?.can_view_participants ??
                    Boolean(course?.is_enrolled || course?.is_instructor)),
            canManageNotifications:
                !isReadOnlyPreview &&
                (course?.capabilities?.can_manage_notifications ??
                    Boolean(course?.is_enrolled || course?.is_instructor)),
            canEnroll: !isReadOnlyPreview && (course?.capabilities?.can_enroll ?? false),
            // A read-only preview offers no enrolment, so it has nothing to refuse.
            enrolRefusal: isReadOnlyPreview ? null : (course?.capabilities?.enrol_refusal ?? null),
            enrollMutation: {
                mutate: enroll,
                isPending: isEnrollmentPending,
            },
            progressMutation: {
                mutate: updateProgress,
                isPending: isProgressPending,
            },
            runTour,
            setRunTour,
            tourStepIndex,
            setTourStepIndex,
            showWelcomePrompt,
            setShowWelcomePrompt,
        }),
        [
            course,
            courseLoadFailed,
            loadedCourse,
            enroll,
            id,
            isEnrollmentPending,
            isFetching,
            isLoading,
            isPlaceholderData,
            isProgressPending,
            isReadOnlyPreview,
            queryClient,
            refetch,
            requestedLanguage,
            retryShareLink,
            runTour,
            shareLink,
            showWelcomePrompt,
            tourStepIndex,
            translationInviteClaimPending,
            updateProgress,
        ],
    );

    return <CourseContext value={value}>{children}</CourseContext>;
}
