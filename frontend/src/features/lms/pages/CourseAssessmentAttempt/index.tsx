import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useParams } from 'react-router';
import {
    getAssessmentAttempt,
    getCourseWork,
    removeAssessmentArtifact,
    saveAssessmentResponse,
    startAssessmentAttempt,
    submitAssessmentAttempt,
    uploadAssessmentArtifact,
    type AssessmentAttempt,
    type CourseWorkItem,
} from '@/api';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import Dialog from '@/shared/components/ui/Dialog';
import Heading from '@/shared/components/ui/Heading';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { toast } from '@/shared/feedback';
import { readDraft } from '@/shared/drafts/draftStore';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { Deadline } from './Deadline';
import { AttemptQuestion } from './AttemptQuestion';
import { RubricPanel } from './RubricPanel';
import { coveredTop } from '../../utils/coveredTop';
import { useCourseNumber } from '../../utils/useCourseNumber';
import {
    ANSWER_PAUSE_MS,
    DRAFT_KIND,
    answerIsEmpty,
    draftPlace,
    isTextAnswer,
    savedAfterDraft,
    TimeEndedError,
    textOf,
} from './answers';
import {
    countdownKey,
    serverClockOffset,
    timeBand,
    type TimeBand,
    type TimeEnd,
} from './countdown';
import { StartCard } from './StartCard';
import { confirmTimedStart } from './startAttempt';
import { assessmentTypeLabel, attemptStatusLabel } from './labels';

const settings = window.IARF_Settings || {};
const ROOT = (settings.app_root || '/network').replace(/\/+$/, '') || '/network';

const randomKey = () =>
    typeof crypto?.randomUUID === 'function'
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

const allWorkItems = (groups?: Record<string, CourseWorkItem[]>) =>
    groups ? Object.values(groups).flat() : [];

type ResponseMap = Record<string, unknown>;

/** How long the end of the time waits for the server to say whether the deadline has moved. */
const DEADLINE_ANSWER_MS = 3_000;

export default function CourseAssessmentAttempt() {
    const { id = '', placementId = '' } = useParams();
    const { courseId, numberQuery } = useCourseNumber(id);
    const placement = Number(placementId);
    const queryClient = useQueryClient();
    const [attemptId, setAttemptId] = useState<number>(0);
    const [responses, setResponses] = useState<ResponseMap>({});
    const [loadedAttemptId, setLoadedAttemptId] = useState(0);
    const [saveState, setSaveState] = useState<'idle' | 'saving' | 'saved' | 'error'>('idle');
    // Why the last submission did not go through, said beside the button, and the attempt it was made for.
    const [submitProblem, setSubmitProblem] = useState<{ key: string; text: string } | null>(null);
    const [confirmingSubmit, setConfirmingSubmit] = useState(false);
    // The question the submit confirmation linked to: its first answer takes the focus once the question closes.
    const [questionRequest, setQuestionRequest] = useState<{ id: string } | null>(null);
    const [currentTime, setCurrentTime] = useState(() => Date.now());
    const saveChainRef = useRef<Promise<AssessmentAttempt | null>>(Promise.resolve(null));
    // Saves queued or running, and answers whose last save failed: "saved" shows only when both are empty.
    const pendingSavesRef = useRef(0);
    const failedAnswersRef = useRef(new Set<string>());
    // Written answers the server does not hold yet, and the timer that sends them once typing pauses.
    const typedRef = useRef(new Map<string, unknown>());
    const pauseTimerRef = useRef(0);
    const flushTypedRef = useRef<() => void>(() => undefined);
    // Answers this page opened with from the copy kept on this device, with when it was kept.
    const [restored, setRestored] = useState<Record<string, number>>({});
    // The countdown: the page's clock, how the time limit ended for an attempt, and the band last announced.
    // Each is kept for one attempt and deadline, so another attempt, or a reopened one, starts clean.
    const [clockMs, setClockMs] = useState(() => Date.now());
    const [timeEnd, setTimeEnd] = useState<TimeEnd | null>(null);
    const endedKeyRef = useRef('');
    const endTimeRef = useRef<(key: string) => void>(() => undefined);
    const bandRef = useRef<{ key: string; band: TimeBand }>({ key: '', band: 'open' });
    const [hasUnsentText, setHasUnsentText] = useState(false);
    useUnsavedWork(hasUnsentText);
    const syncUnsent = useCallback(
        () => setHasUnsentText(typedRef.current.size > 0 || failedAnswersRef.current.size > 0),
        [],
    );
    const forgetRestored = useCallback(
        (itemUuid: string) =>
            setRestored((current) =>
                itemUuid in current
                    ? Object.fromEntries(
                          Object.entries(current).filter(([key]) => key !== itemUuid),
                      )
                    : current,
            ),
        [],
    );
    // Typed words are sent once typing has paused for a moment.
    const scheduleTypedSend = useCallback(() => {
        window.clearTimeout(pauseTimerRef.current);
        pauseTimerRef.current = window.setTimeout(() => flushTypedRef.current(), ANSWER_PAUSE_MS);
    }, []);

    const workQuery = useQuery({
        queryKey: ['lms-course-work', courseId],
        queryFn: () => getCourseWork(courseId),
        enabled: courseId > 0,
        staleTime: 15_000,
        retry: false,
    });
    const workItem = useMemo(
        () => allWorkItems(workQuery.data?.groups).find((item) => item.placement_id === placement),
        [placement, workQuery.data],
    );
    useEffect(() => {
        if (!workItem?.due_at) return undefined;
        const timer = window.setInterval(() => setCurrentTime(Date.now()), 30_000);
        return () => window.clearInterval(timer);
    }, [workItem?.due_at]);
    const effectiveAttemptId = attemptId || workItem?.attempt?.id || 0;

    const attemptQuery = useQuery({
        queryKey: ['lms-assessment-attempt', courseId, effectiveAttemptId],
        queryFn: () => getAssessmentAttempt(courseId, effectiveAttemptId),
        enabled: courseId > 0 && effectiveAttemptId > 0,
        staleTime: 10_000,
        retry: false,
    });
    const attempt = attemptQuery.data;
    // The time left is counted on the server's clock: its time in the last reply, corrected for this device.
    const offsetMs = serverClockOffset(attempt?.server_now, attemptQuery.dataUpdatedAt);
    const deadlineText = attempt?.deadline_at ?? attempt?.server_deadline_at ?? null;
    const deadlineMs = deadlineText ? Date.parse(deadlineText) : Number.NaN;
    const attemptOpen = ['in_progress', 'reopened'].includes(attempt?.status ?? '');
    const counting = attemptOpen && !Number.isNaN(deadlineMs);
    const remainingMs = counting ? deadlineMs - (clockMs + offsetMs) : null;
    const attemptExpired = Boolean(attempt?.expired);
    const attemptKey = attempt ? countdownKey(attempt.id, deadlineText) : '';
    const timeEndHere =
        timeEnd && timeEnd.key === attemptKey && (timeEnd.phase !== 'closed' || !attemptOpen)
            ? timeEnd
            : null;
    const timeUp = timeEndHere !== null;

    // The bar and the status card stick under the site's own header, which can be taller than the page's top.
    const barRef = useRef<HTMLElement>(null);
    const [covered, setCovered] = useState({ top: 0, bottom: 0 });
    const attemptLoaded = Boolean(attempt);
    useEffect(() => {
        const measure = () => {
            const top = coveredTop();
            const bottom = top + (barRef.current?.offsetHeight ?? 0);
            setCovered((current) =>
                current.top === top && current.bottom === bottom ? current : { top, bottom },
            );
            // A question reached by a link or by focus lands below the bars, not under them.
            document.documentElement.style.scrollPaddingTop = `${bottom + 16}px`;
        };
        const frame = window.requestAnimationFrame(measure);
        window.addEventListener('scroll', measure, { passive: true });
        window.addEventListener('resize', measure);
        return () => {
            window.cancelAnimationFrame(frame);
            window.removeEventListener('scroll', measure);
            window.removeEventListener('resize', measure);
            document.documentElement.style.removeProperty('scroll-padding-top');
        };
    }, [attemptLoaded]);

    useEffect(() => {
        if (!questionRequest) return;
        document
            .getElementById(questionRequest.id)
            ?.closest('section')
            ?.querySelector<HTMLElement>('textarea, input, button')
            ?.focus();
    }, [questionRequest]);

    useEffect(() => {
        if (!attempt || loadedAttemptId === attempt.id) return;
        const initial: ResponseMap = {};
        attempt.responses.forEach((response) => {
            initial[response.item_uuid] = response.response;
        });
        // A copy kept on this device replaces the server's words only where they differ, and is sent as typing is.
        const kept: Record<string, number> = {};
        if (['in_progress', 'reopened'].includes(attempt.status)) {
            for (const item of attempt.assessment.items) {
                const itemUuid = String(item.item_uuid);
                if (!isTextAnswer(item)) continue;
                const draft = readDraft(DRAFT_KIND, draftPlace(attempt.id, itemUuid), (stored) =>
                    typeof stored === 'string' ? stored : null,
                );
                if (!draft || draft.value === textOf(initial[itemUuid])) continue;
                // An answer saved later, from another device, is not replaced by the older words kept here. An empty
                // one replaces nothing: closing an attempt records it for a question the learner had not sent.
                const saved = attempt.responses.find((row) => row.item_uuid === itemUuid)?.saved_at;
                if (
                    textOf(initial[itemUuid]) !== '' &&
                    savedAfterDraft(saved, draft.keptAt, offsetMs)
                )
                    continue;
                initial[itemUuid] = { text: draft.value };
                kept[itemUuid] = draft.keptAt;
                typedRef.current.set(itemUuid, initial[itemUuid]);
            }
        }
        // eslint-disable-next-line react-hooks/set-state-in-effect -- hydrate local form state once per immutable attempt identity.
        setResponses(initial);
        setRestored(kept);
        setLoadedAttemptId(attempt.id);
        if (typedRef.current.size > 0) {
            syncUnsent();
            scheduleTypedSend();
        }
    }, [attempt, loadedAttemptId, offsetMs, scheduleTypedSend, syncUnsent]);

    // Words typed for an earlier attempt, or still waiting to be sent, never reach the attempt being started.
    const forgetEarlierAnswers = () => {
        typedRef.current.clear();
        failedAnswersRef.current.clear();
        window.clearTimeout(pauseTimerRef.current);
        setSaveState('idle');
        syncUnsent();
    };

    const startMutation = useMutation({
        mutationFn: () => startAssessmentAttempt(courseId, placement, randomKey()),
        onSuccess: (started) => {
            forgetEarlierAnswers();
            setAttemptId(started.id);
            queryClient.setQueryData(['lms-assessment-attempt', courseId, started.id], started);
            queryClient.invalidateQueries({ queryKey: ['lms-course-work', courseId] });
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('The activity could not be started.', 'iarf-network')),
            ),
    });

    // A timed activity says how long it runs before it begins; another attempt asks the same way.
    const beginAttempt = async (again: boolean) => {
        const minutes = workItem?.time_limit_minutes;
        if (minutes && !(await confirmTimedStart(minutes, again))) return;
        startMutation.mutate();
    };

    const adoptAttempt = (fresh: AssessmentAttempt) =>
        queryClient.setQueryData(['lms-assessment-attempt', courseId, fresh.id], fresh);

    // Words the server does not hold yet: typed and not sent, or sent and refused.
    const wordsLeftUnsent = () => typedRef.current.size > 0 || failedAnswersRef.current.size > 0;

    const refreshAttempt = (id: number) =>
        getAssessmentAttempt(courseId, id).then(adoptAttempt, () => undefined);

    // A send that failed at the time limit is checked against the server, so an attempt it has closed shows as closed.
    const settleTimeEnd = (id: number, key: string) =>
        getAssessmentAttempt(courseId, id).then(
            (fresh) => {
                adoptAttempt(fresh);
                if (['in_progress', 'reopened'].includes(fresh.status)) {
                    setTimeEnd({ key, phase: 'failed', lostWords: false });
                    return;
                }
                setSubmitProblem(null);
                setTimeEnd({ key, phase: 'closed', lostWords: wordsLeftUnsent() });
            },
            () => setTimeEnd({ key, phase: 'failed', lostWords: false }),
        );

    // The server handed nothing in, because the deadline had moved: the page opens again with the new one.
    const goOn = (id: number, key: string) =>
        getAssessmentAttempt(courseId, id).then(
            (fresh) => {
                adoptAttempt(fresh);
                setTimeEnd((current) => (current?.key === key ? null : current));
                toast.success(__('The deadline has been moved. You can go on.', 'iarf-network'));
            },
            () => setTimeEnd({ key, phase: 'failed', lostWords: false }),
        );

    // A save that failed may still have reached the server, and a refused one is out of date, so the
    // attempt is read again. An answer the server already holds counts as saved; any other is sent
    // once more with the fresh revision, so one lost response does not block the next save.
    const storeAnswer = async (current: AssessmentAttempt, itemUuid: string, value: unknown) => {
        try {
            const saved = await saveAssessmentResponse(
                courseId,
                current.id,
                itemUuid,
                value,
                current.attempt_revision,
            );
            adoptAttempt(saved);
            return saved;
        } catch (failure) {
            const fresh = await getAssessmentAttempt(courseId, current.id).catch(() => null);
            if (!fresh) throw failure;
            adoptAttempt(fresh);
            const stored = fresh.responses.find((row) => row.item_uuid === itemUuid);
            if (stored && JSON.stringify(stored.response) === JSON.stringify(value)) return fresh;
            const resent = await saveAssessmentResponse(
                courseId,
                fresh.id,
                itemUuid,
                value,
                fresh.attempt_revision,
            );
            adoptAttempt(resent);
            return resent;
        }
    };

    const finishSave = () => {
        pendingSavesRef.current -= 1;
        syncUnsent();
        if (pendingSavesRef.current > 0) return;
        // "Saved" is claimed only when the server holds every written answer.
        if (failedAnswersRef.current.size > 0) setSaveState('error');
        else if (typedRef.current.size > 0) setSaveState('idle');
        else setSaveState('saved');
    };

    const commitResponse = (itemUuid: string, value: unknown) => {
        // What is sent now is the latest of the words, so nothing typed for this answer waits behind it.
        typedRef.current.delete(itemUuid);
        syncUnsent();
        if (!attempt || !['in_progress', 'reopened'].includes(attempt.status)) return;
        // Leaving an answer the server already holds sends nothing; one whose save failed is sent again.
        const stored = attempt.responses.find((row) => row.item_uuid === itemUuid);
        if (
            stored &&
            !failedAnswersRef.current.has(itemUuid) &&
            JSON.stringify(stored.response) === JSON.stringify(value)
        )
            return;
        const attemptId = attempt.id;
        pendingSavesRef.current += 1;
        setSaveState('saving');
        saveChainRef.current = saveChainRef.current
            .catch(() => null)
            .then(() => {
                const current =
                    queryClient.getQueryData<AssessmentAttempt>([
                        'lms-assessment-attempt',
                        courseId,
                        attemptId,
                    ]) || attempt;
                return storeAnswer(current, itemUuid, value);
            })
            .then(
                (saved) => {
                    failedAnswersRef.current.delete(itemUuid);
                    forgetRestored(itemUuid);
                    finishSave();
                    return saved;
                },
                (error: unknown) => {
                    failedAnswersRef.current.add(itemUuid);
                    finishSave();
                    toast.error(
                        getApiErrorMessage(
                            error,
                            __('This response could not be saved.', 'iarf-network'),
                        ),
                    );
                    return null;
                },
            );
    };

    const flushTyped = () => {
        for (const [itemUuid, value] of [...typedRef.current]) commitResponse(itemUuid, value);
        syncUnsent();
    };
    // The timer and the page's own events read the latest closure through this ref.
    useEffect(() => {
        flushTypedRef.current = flushTyped;
    });
    // Typed words are sent when the page is hidden or closed, not only after a pause.
    useEffect(() => {
        const onHidden = () => {
            if (document.visibilityState === 'hidden') flushTypedRef.current();
        };
        const onClose = () => flushTypedRef.current();
        document.addEventListener('visibilitychange', onHidden);
        window.addEventListener('pagehide', onClose);
        return () => {
            document.removeEventListener('visibilitychange', onHidden);
            window.removeEventListener('pagehide', onClose);
            window.clearTimeout(pauseTimerRef.current);
            flushTypedRef.current();
        };
    }, []);

    // Discarding the copy on this device shows the words the server holds; the copy goes with them.
    const discardRestored = (itemUuid: string) => {
        const held = attempt?.responses.find((row) => row.item_uuid === itemUuid);
        typedRef.current.delete(itemUuid);
        forgetRestored(itemUuid);
        setResponses((current) => ({ ...current, [itemUuid]: held?.response ?? { text: '' } }));
        syncUnsent();
    };

    const artifactMutation = useMutation({
        mutationFn: async ({
            itemUuid,
            file,
            artifactId,
        }: {
            itemUuid: string;
            file?: File;
            artifactId?: number;
        }) => {
            if (!attempt) throw new Error(__('Start the activity first.', 'iarf-network'));
            await saveChainRef.current;
            const current =
                queryClient.getQueryData<AssessmentAttempt>([
                    'lms-assessment-attempt',
                    courseId,
                    attempt.id,
                ]) || attempt;
            return file
                ? uploadAssessmentArtifact(
                      courseId,
                      attempt.id,
                      itemUuid,
                      file,
                      current.attempt_revision,
                  )
                : removeAssessmentArtifact(
                      courseId,
                      attempt.id,
                      Number(artifactId),
                      current.attempt_revision,
                  );
        },
        onSuccess: (saved) => {
            // Only the files change here: what the learner is typing is not replaced by the server's copy.
            adoptAttempt(saved);
        },
        onError: (error) => {
            if (attempt) void refreshAttempt(attempt.id);
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The assignment file could not be changed.', 'iarf-network'),
                ),
            );
        },
    });

    // Answers the server does not hold are sent first, and one that cannot be sent stops the submission.
    const sendUnsentAnswers = async () => {
        if (!attempt) throw new Error(__('Start the activity first.', 'iarf-network'));
        await saveChainRef.current;
        let current =
            queryClient.getQueryData<AssessmentAttempt>([
                'lms-assessment-attempt',
                courseId,
                attempt.id,
            ]) || attempt;
        for (const [index, item] of attempt.assessment.items.entries()) {
            const itemUuid = String(item.item_uuid);
            const value = responses[itemUuid];
            const held = current.responses.find((row) => row.item_uuid === itemUuid);
            if (value === undefined || JSON.stringify(value) === JSON.stringify(held?.response))
                continue;
            try {
                current = await storeAnswer(current, itemUuid, value);
                typedRef.current.delete(itemUuid);
                failedAnswersRef.current.delete(itemUuid);
                forgetRestored(itemUuid);
            } catch (failure) {
                // The server closed the attempt at its time limit: it shows the attempt as it now stands.
                if (getApiErrorCode(failure) === 'assessment_deadline_passed')
                    throw new TimeEndedError();
                throw new Error(
                    sprintf(
                        /* translators: %d: the number of the question whose answer could not be saved. */
                        __(
                            'Your answer to question %d could not be saved, so the attempt was not submitted.',
                            'iarf-network',
                        ),
                        index + 1,
                    ),
                );
            }
        }
        // The server now holds every answer, so an earlier failed save is no longer news.
        failedAnswersRef.current.clear();
        if (typedRef.current.size === 0)
            setSaveState((state) => (state === 'error' ? 'saved' : state));
        syncUnsent();
        return current;
    };

    const reviewMutation = useMutation({
        mutationFn: sendUnsentAnswers,
        onMutate: () => setSubmitProblem(null),
        onSuccess: () => setConfirmingSubmit(true),
        onError: (error) => {
            if (error instanceof TimeEndedError) {
                setTimeEnd({ key: attemptKey, phase: 'closed', lostWords: wordsLeftUnsent() });
                if (attempt) void refreshAttempt(attempt.id);
                return;
            }
            setSubmitProblem({
                key: attemptKey,
                text: getApiErrorMessage(
                    error,
                    __('The activity could not be submitted.', 'iarf-network'),
                ),
            });
        },
    });

    const submitMutation = useMutation({
        mutationFn: async ({ atDeadline }: { atDeadline: boolean }) => {
            if (!attempt) throw new Error(__('Start the activity first.', 'iarf-network'));
            const current = await sendUnsentAnswers();
            return submitAssessmentAttempt(
                courseId,
                attempt.id,
                current.attempt_revision,
                atDeadline,
            );
        },
        onMutate: () => setSubmitProblem(null),
        onSuccess: (submitted) => {
            queryClient.setQueryData(['lms-assessment-attempt', courseId, submitted.id], submitted);
            queryClient.invalidateQueries({ queryKey: ['lms-course-work', courseId] });
            setTimeEnd((current) =>
                current?.phase === 'sending' ? { ...current, phase: 'closed' } : current,
            );
            toast.success(
                submitted.status === 'needs_grading'
                    ? __('Submitted for feedback.', 'iarf-network')
                    : __('Assessment submitted.', 'iarf-network'),
            );
        },
        onError: (error) => {
            const timingNow = timeEnd?.key === attemptKey && timeEnd.phase === 'sending';
            if (error instanceof TimeEndedError) {
                setTimeEnd({ key: attemptKey, phase: 'closed', lostWords: wordsLeftUnsent() });
                if (attempt) void refreshAttempt(attempt.id);
                return;
            }
            if (attempt && getApiErrorCode(error) === 'assessment_deadline_moved') {
                void goOn(attempt.id, attemptKey);
                return;
            }
            if (attempt && timingNow) {
                setTimeEnd({ key: attemptKey, phase: 'failed', lostWords: false });
                void settleTimeEnd(attempt.id, attemptKey);
            } else if (attempt) {
                void refreshAttempt(attempt.id);
            }
            setSubmitProblem({
                key: attemptKey,
                text: getApiErrorMessage(
                    error,
                    __('The activity could not be submitted.', 'iarf-network'),
                ),
            });
        },
    });

    // The course team may have moved the deadline while this page was open. The question is short: without an
    // answer in time the page hands in as it would have, and the server refuses that when the deadline has moved.
    const deadlineMoved = async (): Promise<boolean> => {
        if (!attempt || !navigator.onLine) return false;
        const fresh = await Promise.race([
            getAssessmentAttempt(courseId, attempt.id).catch(() => null),
            new Promise<null>((resolve) => window.setTimeout(resolve, DEADLINE_ANSWER_MS, null)),
        ]);
        if (!fresh || !['in_progress', 'reopened'].includes(fresh.status)) return false;
        const deadline = fresh.deadline_at ?? fresh.server_deadline_at;
        if (deadline && Date.parse(deadline) <= deadlineMs) return false;
        adoptAttempt(fresh);
        return true;
    };

    // Time has run out for this attempt: the fields lock, the saved answers are sent and submitted, and the page says so.
    const endTime = async (key: string) => {
        setTimeEnd({ key, phase: 'sending', lostWords: false });
        if (!(await deadlineMoved())) {
            submitMutation.mutate({ atDeadline: true });
            return;
        }
        setTimeEnd((current) => (current?.key === key ? null : current));
        toast.success(__('The deadline has been moved. You can go on.', 'iarf-network'));
    };
    useEffect(() => {
        endTimeRef.current = (key) => void endTime(key);
    });

    // A send that failed at the time limit is sent again when the learner asks, or when the browser is back online.
    const retryEnd = () => {
        if (submitMutation.isPending) return;
        setTimeEnd({ key: attemptKey, phase: 'sending', lostWords: false });
        submitMutation.mutate({ atDeadline: true });
    };
    const retryRef = useRef<() => void>(() => undefined);
    useEffect(() => {
        retryRef.current = timeEndHere?.phase === 'failed' ? retryEnd : () => undefined;
    });
    useEffect(() => {
        const onOnline = () => retryRef.current();
        window.addEventListener('online', onOnline);
        return () => window.removeEventListener('online', onOnline);
    }, []);

    // The countdown ticks once a second. A minute before the end the typed words are sent; at zero, or once the
    // server reports the attempt as expired, the attempt ends, once for its attempt and deadline.
    useEffect(() => {
        if (!counting) return undefined;
        const tick = () => {
            const now = Date.now();
            setClockMs(now);
            const band = timeBand(deadlineMs - (now + offsetMs));
            if (bandRef.current.key !== attemptKey || bandRef.current.band !== band) {
                bandRef.current = { key: attemptKey, band };
                if (band === 'one') flushTypedRef.current();
            }
            if ((band === 'ended' || attemptExpired) && endedKeyRef.current !== attemptKey) {
                endedKeyRef.current = attemptKey;
                endTimeRef.current(attemptKey);
            }
        };
        const timer = window.setInterval(tick, 1000);
        return () => window.clearInterval(timer);
    }, [attemptKey, attemptExpired, counting, deadlineMs, offsetMs]);

    if (workQuery.isLoading || numberQuery.isLoading)
        return (
            <div className="p-12 text-center text-gray-500">
                {__('Loading activity…', 'iarf-network')}
            </div>
        );
    if (workQuery.isLoadingError || numberQuery.isLoadingError)
        return (
            <main className="mx-auto max-w-3xl p-5 sm:p-10">
                <LoadFailed
                    query={numberQuery.isLoadingError ? numberQuery : workQuery}
                    message={__('Your course work could not be loaded.', 'iarf-network')}
                />
                <Link
                    className="inline-flex items-center gap-1.5 text-sm font-bold text-gray-500 hover:text-primary"
                    to={`${ROOT}/courses/${id}/work`}
                >
                    <Icon name="arrow-left" /> {__('Back to Course Work', 'iarf-network')}
                </Link>
            </main>
        );
    if (!workItem)
        return (
            <div className="mx-auto my-12 max-w-xl rounded-2xl border border-red-200 bg-red-50 p-8 text-center">
                <Heading
                    as="h1"
                    size="section"
                    weight="bold"
                    className="text-xl font-bold text-red-900"
                >
                    {__('Activity unavailable', 'iarf-network')}
                </Heading>
                <p className="mt-2 text-sm text-red-700">
                    {__(
                        'This activity is not part of the current published course.',
                        'iarf-network',
                    )}
                </p>
                <Link
                    className="mt-5 inline-flex rounded-lg bg-white px-4 py-2 font-bold text-primary"
                    to={`${ROOT}/courses/${id}/work`}
                >
                    {__('Back to Course Work', 'iarf-network')}
                </Link>
            </div>
        );

    if (!effectiveAttemptId)
        return (
            <StartCard
                item={workItem}
                backHref={`${ROOT}/courses/${id}/work`}
                starting={startMutation.isPending}
                onBegin={() => beginAttempt(false)}
            />
        );

    if (attemptQuery.isLoadingError)
        return (
            <main className="mx-auto max-w-3xl p-5 sm:p-10">
                <LoadFailed
                    query={attemptQuery}
                    message={__('The attempt could not be loaded.', 'iarf-network')}
                />
                <Link
                    className="inline-flex items-center gap-1.5 text-sm font-bold text-gray-500 hover:text-primary"
                    to={`${ROOT}/courses/${id}/work`}
                >
                    <Icon name="arrow-left" /> {__('Back to Course Work', 'iarf-network')}
                </Link>
            </main>
        );
    if (attemptQuery.isLoading || !attempt)
        return (
            <div className="p-12 text-center text-gray-500">
                {__('Opening your saved work…', 'iarf-network')}
            </div>
        );
    const editable = ['in_progress', 'reopened'].includes(attempt.status);
    // Once time has run out the fields lock, even while the answers are being sent.
    const answering = editable && !timeUp;
    const terminal = ['auto_graded', 'graded', 'returned'].includes(attempt.status);
    const attemptsRemain =
        terminal &&
        // As many as the published activity allows now, which is what the server and the list of open work go by.
        (workItem.attempts_used ?? attempt.attempt_number) <
            Math.max(1, Number(workItem.max_attempts || 1)) &&
        (!workItem.due_at || new Date(workItem.due_at).getTime() >= currentTime) &&
        // A locked or closed activity offers no further attempt.
        !workItem.lock &&
        workItem.state !== 'closed';

    const band = remainingMs === null ? 'open' : timeBand(remainingMs);
    const notice = timeEndHere
        ? timeEndHere.phase === 'sending' && !submitMutation.isPaused
            ? __('Time is up. Saving your answers…', 'iarf-network')
            : timeEndHere.phase !== 'closed'
              ? __('Time is up. Your answers could not be sent yet.', 'iarf-network')
              : __('Time is up. Your saved answers have been submitted.', 'iarf-network')
        : band === 'one'
          ? __('One minute left.', 'iarf-network')
          : band === 'five'
            ? __('Five minutes left.', 'iarf-network')
            : '';
    // Without a connection the send waits by itself and goes out once the browser is back online.
    const keptNote =
        timeEndHere?.phase === 'failed' || (timeEndHere && submitMutation.isPaused)
            ? __(
                  'The words you typed stay on this device until they reach the server.',
                  'iarf-network',
              )
            : '';
    const lostWordsNote =
        timeEndHere?.phase === 'closed' && timeEndHere.lostWords
            ? __('Some of the words you typed did not reach the server.', 'iarf-network')
            : '';
    const problem = submitProblem?.key === attemptKey ? submitProblem.text : '';
    const emptyItems = attempt.assessment.items.filter((item) =>
        answerIsEmpty(item, responses[String(item.item_uuid)], attempt),
    );
    const firstEmptyId = emptyItems[0] ? `question-${String(emptyItems[0].item_uuid)}` : '';

    return (
        <main className="min-h-screen bg-gray-50">
            <header
                ref={barRef}
                className="sticky z-30 border-b border-gray-200 bg-white/95 px-4 py-3 shadow-sm backdrop-blur sm:px-8"
                style={{ top: covered.top }}
            >
                <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-3">
                    <Link
                        className="rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-primary"
                        to={`${ROOT}/courses/${id}/work`}
                        aria-label={__('Back to Course Work', 'iarf-network')}
                    >
                        <Icon name="arrow-left" />
                    </Link>
                    <div className="min-w-0 flex-1">
                        <p className="text-[11px] font-bold uppercase tracking-wider text-primary">
                            {assessmentTypeLabel(attempt.assessment.assessment_type)} ·{' '}
                            {attempt.evaluation_mode === 'pass_fail'
                                ? __('Pass/fail', 'iarf-network')
                                : __('Graded', 'iarf-network')}{' '}
                            ·{' '}
                            {sprintf(
                                /* translators: %d: the number of the attempt. */
                                __('Attempt %d', 'iarf-network'),
                                attempt.attempt_number,
                            )}
                        </p>
                        <Heading
                            as="h1"
                            size="subsection"
                            weight="bold"
                            className="truncate text-lg font-bold text-gray-900"
                        >
                            {attempt.assessment.title}
                        </Heading>
                    </div>
                    <Deadline remainingMs={editable ? remainingMs : null} />
                    {editable && (
                        <span
                            aria-live="polite"
                            className={`text-xs font-semibold ${saveState === 'error' ? 'text-red-600' : 'text-gray-500'}`}
                        >
                            {saveState === 'saving'
                                ? __('Saving…', 'iarf-network')
                                : saveState === 'saved'
                                  ? __('All changes saved', 'iarf-network')
                                  : saveState === 'error'
                                    ? __('Save failed', 'iarf-network')
                                    : ''}
                        </span>
                    )}
                </div>
            </header>

            <div role="status" className="mx-auto max-w-6xl px-4 sm:px-8">
                {notice && (
                    <div className="mt-6 rounded-xl bg-amber-50 p-4 text-sm font-semibold text-amber-900">
                        <p>{notice}</p>
                        {keptNote && <p className="mt-1 font-normal">{keptNote}</p>}
                        {lostWordsNote && <p className="mt-1 font-normal">{lostWordsNote}</p>}
                        {timeEndHere?.phase === 'failed' && (
                            <button
                                type="button"
                                disabled={submitMutation.isPending}
                                onClick={retryEnd}
                                className="mt-3 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:opacity-50"
                            >
                                {__('Try again', 'iarf-network')}
                            </button>
                        )}
                    </div>
                )}
            </div>

            <div className="mx-auto grid max-w-6xl gap-6 p-4 sm:p-8 lg:grid-cols-[minmax(0,1fr)_260px]">
                <div className="space-y-5">
                    {attempt.assessment.instructions && (
                        <SafeHtml
                            as="div"
                            className="prose max-w-none rounded-2xl border border-blue-100 bg-blue-50 p-5 text-blue-950"
                            html={attempt.assessment.instructions}
                        />
                    )}
                    {attempt.learner_note && (
                        <section className="rounded-2xl border border-violet-200 bg-violet-50 p-5 text-violet-900">
                            <Heading as="h2" size="card" weight="bold" className="font-bold">
                                {__('Note from the course team', 'iarf-network')}
                            </Heading>
                            <p className="mt-2 whitespace-pre-line text-sm leading-6">
                                {attempt.learner_note}
                            </p>
                        </section>
                    )}
                    {attempt.assessment.items.map((item, index) => {
                        const itemUuid = String(item.item_uuid);
                        const criteria = (attempt.assessment.rubric || []).filter(
                            (criterion) => criterion.item_uuid === itemUuid,
                        );
                        const scores = (attempt.rubric_scores || []).filter(
                            (score) => score.item_uuid === itemUuid,
                        );
                        return (
                            <div key={`${attempt.id}:${itemUuid}`}>
                                <AttemptQuestion
                                    item={item}
                                    index={index}
                                    value={responses[itemUuid]}
                                    attempt={attempt}
                                    editable={answering}
                                    busy={artifactMutation.isPending}
                                    restoredAt={restored[itemUuid]}
                                    onDiscardRestored={() => discardRestored(itemUuid)}
                                    onChange={(value) => {
                                        setSaveState((current) =>
                                            current === 'saved' ? 'idle' : current,
                                        );
                                        if (isTextAnswer(item)) {
                                            // Typed words wait for a pause, for the page to be hidden, or for the answer to be left.
                                            typedRef.current.set(itemUuid, value);
                                            forgetRestored(itemUuid);
                                            syncUnsent();
                                            scheduleTypedSend();
                                        }
                                        setResponses((current) => ({
                                            ...current,
                                            [itemUuid]: value,
                                        }));
                                    }}
                                    onCommit={(value) => commitResponse(itemUuid, value)}
                                    onUpload={(file) => artifactMutation.mutate({ itemUuid, file })}
                                    onRemoveArtifact={(artifactId) =>
                                        artifactMutation.mutate({ itemUuid, artifactId })
                                    }
                                />
                                <RubricPanel criteria={criteria} scores={scores} />
                            </div>
                        );
                    })}
                </div>

                <aside className="lg:sticky lg:self-start" style={{ top: covered.bottom + 16 }}>
                    <div className="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm">
                        <Heading
                            as="h2"
                            size="card"
                            weight="bold"
                            className="font-bold text-gray-900"
                        >
                            {__('Attempt status', 'iarf-network')}
                        </Heading>
                        <div className="mt-3 flex items-center gap-2 text-sm text-gray-600">
                            <Icon
                                name={
                                    terminal ? 'check-circle' : editable ? 'pen' : 'hourglass-half'
                                }
                                className={terminal ? 'text-green-600' : 'text-primary'}
                            />{' '}
                            {attemptStatusLabel(attempt.status)}
                        </div>
                        {attempt.evaluation_mode === 'pass_fail' && attempt.passed != null && (
                            <div
                                className={`mt-5 rounded-xl p-4 text-center ${attempt.passed ? 'bg-emerald-50' : 'bg-red-50'}`}
                            >
                                <div
                                    className={`text-xl font-bold ${attempt.passed ? 'text-emerald-800' : 'text-red-800'}`}
                                >
                                    <Icon name={attempt.passed ? 'check-circle' : 'times-circle'} />{' '}
                                    {attempt.passed
                                        ? __('Passed', 'iarf-network')
                                        : __('Not passed', 'iarf-network')}
                                </div>
                                <div
                                    className={`mt-1 text-xs ${attempt.passed ? 'text-emerald-700' : 'text-red-700'}`}
                                >
                                    {attempt.passed
                                        ? __('You met this activity requirement.', 'iarf-network')
                                        : __(
                                              'This activity requirement is not yet met.',
                                              'iarf-network',
                                          )}
                                </div>
                            </div>
                        )}
                        {attempt.evaluation_mode === 'graded' && attempt.points_earned != null && (
                            <div className="mt-5 rounded-xl bg-gray-50 p-4 text-center">
                                <div className="text-2xl font-bold text-gray-900">
                                    {attempt.points_earned}/{attempt.points_possible}
                                </div>
                                <div
                                    className={`mt-1 text-xs font-bold ${attempt.passed ? 'text-green-700' : 'text-red-600'}`}
                                >
                                    {attempt.passed
                                        ? __('Passing result', 'iarf-network')
                                        : __('Passing target not yet met', 'iarf-network')}
                                </div>
                            </div>
                        )}
                        {problem && (
                            <p
                                role="alert"
                                className="mt-5 rounded-lg bg-red-50 p-3 text-xs leading-5 text-red-700"
                            >
                                {problem}
                            </p>
                        )}
                        {answering && (
                            <button
                                disabled={
                                    reviewMutation.isPending ||
                                    submitMutation.isPending ||
                                    artifactMutation.isPending
                                }
                                onClick={() => reviewMutation.mutate()}
                                className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-primary px-4 py-3 font-bold text-white shadow hover:opacity-90 disabled:opacity-50"
                            >
                                <Icon name="paper-plane" />{' '}
                                {submitMutation.isPending
                                    ? __('Submitting…', 'iarf-network')
                                    : __('Submit attempt', 'iarf-network')}
                            </button>
                        )}
                        {attemptsRemain && (
                            <button
                                disabled={startMutation.isPending}
                                onClick={() => beginAttempt(true)}
                                className="mt-3 flex w-full items-center justify-center gap-2 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3 font-bold text-primary hover:border-primary disabled:opacity-50"
                            >
                                <Icon name="rotate-right" />{' '}
                                {startMutation.isPending
                                    ? __('Starting…', 'iarf-network')
                                    : __('Try another attempt', 'iarf-network')}
                            </button>
                        )}
                        {attempt.status === 'needs_grading' && (
                            <p className="mt-4 rounded-lg bg-violet-50 p-3 text-xs leading-5 text-violet-800">
                                {__(
                                    'Your submission is safely recorded and is waiting for a course grader.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        {attempt.status === 'graded' && (
                            <p className="mt-4 rounded-lg bg-violet-50 p-3 text-xs leading-5 text-violet-800">
                                {attempt.feedback_pending
                                    ? __(
                                          'Your work has been reviewed. Your result is shown above, and written feedback follows when the work is returned.',
                                          'iarf-network',
                                      )
                                    : __('Your work has been reviewed.', 'iarf-network')}
                            </p>
                        )}
                        {attempt.status === 'returned' && (
                            <p className="mt-4 rounded-lg bg-orange-50 p-3 text-xs leading-5 text-orange-900">
                                {__(
                                    'Feedback has been returned. A grader can reopen this attempt if revisions are needed.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                    </div>
                </aside>
            </div>
            {confirmingSubmit && (
                <Dialog
                    title={__('Submit this attempt?', 'iarf-network')}
                    onClose={() => setConfirmingSubmit(false)}
                    onSubmit={() => {
                        setConfirmingSubmit(false);
                        submitMutation.mutate({ atDeadline: false });
                    }}
                    submitLabel={__('Submit attempt', 'iarf-network')}
                    size="sm"
                >
                    <p className="text-sm text-slate-700">
                        {__('Your answers cannot be changed after you submit.', 'iarf-network')}
                    </p>
                    {emptyItems.length > 0 && (
                        <p className="mt-3 text-sm text-slate-700">
                            {sprintf(
                                /* translators: %d: the number of questions without an answer. */
                                _n(
                                    '%d question is empty.',
                                    '%d questions are empty.',
                                    emptyItems.length,
                                    'iarf-network',
                                ),
                                emptyItems.length,
                            )}{' '}
                            <a
                                href={`#${firstEmptyId}`}
                                className="font-semibold text-primary underline-offset-2 hover:underline"
                                onClick={(event) => {
                                    event.preventDefault();
                                    setConfirmingSubmit(false);
                                    setQuestionRequest({ id: firstEmptyId });
                                }}
                            >
                                {__('Go to the first one', 'iarf-network')}
                            </a>
                        </p>
                    )}
                </Dialog>
            )}
        </main>
    );
}
