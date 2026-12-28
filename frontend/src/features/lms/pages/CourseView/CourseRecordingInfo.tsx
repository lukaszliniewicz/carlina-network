import { useCallback, useEffect, useMemo, useRef, useState, type RefObject } from 'react';
import { Link } from 'react-router';
import type { ContentLanguage, Course, CourseSyllabusItem } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import LocalizedMediaPlayer, { type RecordingControl } from '../../components/LocalizedMediaPlayer';
import { countAudience } from '../../audience/countAudience';
import { countsAudience } from '../../audience/countsAudience';
import { createWatchSteps } from '../../audience/watchSteps';
import { formatPlaceTime, useMediaPlace } from './learnerPlace';
import { timeLabel } from './timeLabel';
import {
    recordingSummary,
    recordingWithheld,
    releasedRecordings,
    sessionRecordingPlan,
    sessionRecordingToShow,
} from '../../utils/recordingPlan';
import { daysSinceSession, RECORDING_EXPECTED_DAYS } from './courseSessionTimes';
import CourseUnitSection from './CourseUnitSection';
import { UNIT_SECTION_ID } from './unitPageModel';

export function CourseRecordingSummary({
    course,
    href,
}: {
    course: Course;
    href: (session: CourseSyllabusItem) => string;
}) {
    const recording = releasedRecordings(course)[0];
    // A released recording this reader may not open: it exists, but there is no link to it.
    const released =
        Boolean(recording) || (course.syllabus ?? []).some((row) => recordingWithheld(row));
    const summary = recordingSummary(course);
    // Named for what it is, as the access sentences are (lessons plan, P1b).
    const plannedForAll =
        course.type === 'series'
            ? __('Recordings are planned for this series.', 'iarf-network')
            : course.type === 'webinar'
              ? __('Recordings are planned for this webinar.', 'iarf-network')
              : course.type === 'event'
                ? __('Recordings are planned for this event.', 'iarf-network')
                : __('Recordings are planned for this course.', 'iarf-network');
    const message = released
        ? __('Recordings available.', 'iarf-network')
        : summary.planned === summary.total
          ? plannedForAll
          : summary.planned
            ? __('Recordings are planned for some sessions.', 'iarf-network')
            : summary.notPlanned === summary.total
              ? __('No recordings are planned.', 'iarf-network')
              : '';
    if (!message) return null;
    return (
        <p className="course-recording-summary flex items-center gap-2 text-sm leading-6">
            <Icon name="video" /> {message}
            {recording && (
                <Link to={href(recording)} className="underline">
                    {__('View recordings', 'iarf-network')}
                </Link>
            )}
        </p>
    );
}

interface RecordingProps {
    course: Course;
    session: CourseSyllabusItem;
    isPast: boolean;
    isUpcoming: boolean;
    isEnrolled: boolean;
    language: string;
    languageRegistry: ContentLanguage[];
    href: (session: CourseSyllabusItem) => string;
    /** The player's seek handle, for recording times in the session's texts. */
    controlRef?: RefObject<RecordingControl | null>;
    /** Seconds to start at when the page was opened at a time (`?t=`). */
    startAt?: number | null;
    /** "Video" for a lesson worked through alone: nothing was recorded at a meeting. */
    lesson?: boolean;
    /** Whether a recording is planned is said here; false when the Meeting section says it. */
    planNote?: boolean;
}

/**
 * The recording on a session's page. A time slot with nothing of its own to watch shows its
 * session's recording instead, headed "Session recording" (lessons plan 6.2): someone who opens
 * the slot they attended finds the video there too. The player, its telemetry and its seek
 * handle then belong to the session.
 */
export default function CourseSessionRecording({
    parent,
    parentIsPast = false,
    parentIsUpcoming = false,
    ...props
}: RecordingProps & {
    /** The session a time slot belongs to. */
    parent?: CourseSyllabusItem;
    parentIsPast?: boolean;
    parentIsUpcoming?: boolean;
}) {
    if (parent) {
        const own = sessionRecordingToShow(
            props.course,
            props.session,
            props.isPast,
            props.isUpcoming,
        );
        const ofSession = sessionRecordingToShow(
            props.course,
            parent,
            parentIsPast,
            parentIsUpcoming,
        );
        const others = ofSession.timeSlotRecordings.filter(
            (recording) => Number(recording.id) !== Number(props.session.id),
        );
        if (
            !own.playable &&
            !own.legacy &&
            !recordingWithheld(props.session) &&
            (ofSession.playable ||
                ofSession.legacy ||
                others.length > 0 ||
                recordingWithheld(parent))
        )
            return (
                <RecordingSection
                    {...props}
                    session={parent}
                    isPast={parentIsPast}
                    isUpcoming={parentIsUpcoming}
                    heading={__('Session recording', 'iarf-network')}
                />
            );
    }
    return (
        <RecordingSection
            {...props}
            heading={
                props.lesson
                    ? _x('Video', 'noun, section heading on a lesson', 'iarf-network')
                    : _x('Recording', 'noun, section heading', 'iarf-network')
            }
        />
    );
}

function RecordingSection({
    course,
    session,
    isPast,
    isUpcoming,
    isEnrolled,
    language,
    languageRegistry,
    href,
    controlRef,
    startAt = null,
    heading,
    planNote = true,
}: RecordingProps & { heading: string }) {
    const { tracks, playable, legacy, timeSlotRecordings } = sessionRecordingToShow(
        course,
        session,
        isPast,
        isUpcoming,
    );
    const sectionRef = useRef<HTMLElement>(null);
    // A session held at several times with no recording of its own: its times' recordings,
    // one at a time, chosen by the time's name (P11).
    const [chosenId, setChosenId] = useState<string | null>(null);
    const chosen =
        timeSlotRecordings.find((recording) => String(recording.id) === chosenId) ??
        timeSlotRecordings[0] ??
        null;
    const plan = sessionRecordingPlan(course, session);
    // Released, but this reader may not open it: the page says one is available, not that it is pending.
    const withheld =
        !playable && !legacy && !timeSlotRecordings.length && recordingWithheld(session);
    const showPending =
        !withheld &&
        !playable &&
        !legacy &&
        !timeSlotRecordings.length &&
        isPast &&
        plan === 'planned';
    const recordingOverdue = showPending && daysSinceSession(session) > RECORDING_EXPECTED_DAYS;
    const showSection =
        playable || legacy || timeSlotRecordings.length > 0 || withheld || showPending;
    if (!showSection)
        return plan === 'unspecified' || !planNote ? null : (
            <p className="course-recording-plan-note mb-6 flex items-start gap-2 text-sm leading-6">
                <Icon name="video" className="mt-1 shrink-0" />
                {plan === 'planned'
                    ? __('A recording is planned for this session.', 'iarf-network')
                    : __('No recording is planned for this session.', 'iarf-network')}
            </p>
        );

    const player = (owner: CourseSyllabusItem, ownerTracks: typeof tracks) => (
        <RecordingPlayer
            key={owner.id}
            course={course}
            session={owner}
            tracks={ownerTracks}
            isEnrolled={isEnrolled}
            language={language}
            languageRegistry={languageRegistry}
            controlRef={controlRef}
            startAt={startAt}
            sectionRef={sectionRef}
        />
    );

    return (
        <CourseUnitSection
            ref={sectionRef}
            id={UNIT_SECTION_ID.recording}
            icon="play"
            title={heading}
            lead={
                playable || chosen
                    ? __(
                          'Watch at your own pace. Your place is kept on this device.',
                          'iarf-network',
                      )
                    : undefined
            }
            className="course-session-recording mb-8"
        >
            {playable && player(session, tracks)}
            {legacy && (
                <div className="bg-blue-50 border border-blue-200 rounded-xl p-8 text-center mb-6">
                    <Icon name="cloud-arrow-down" className="text-4xl text-blue-500 mb-4" />
                    <h3 className="text-xl font-bold text-gray-900 mb-2">
                        {__('Cloud Recording Available', 'iarf-network')}
                    </h3>
                    <a
                        href={session.recording_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="mt-2 inline-flex items-center gap-2 rounded-lg bg-blue-600 px-6 py-2.5 font-bold text-white hover:text-white shadow transition-colors hover:bg-blue-700"
                    >
                        <Icon name="play" /> {__('View Zoom Recording', 'iarf-network')}
                    </a>
                </div>
            )}
            {chosen && (
                <>
                    {timeSlotRecordings.length > 1 ? (
                        <div
                            role="group"
                            aria-label={__('Recorded times', 'iarf-network')}
                            className="course-recording-switch"
                        >
                            {timeSlotRecordings.map((recording) => (
                                <button
                                    key={recording.id}
                                    type="button"
                                    aria-pressed={recording === chosen}
                                    onClick={() => setChosenId(String(recording.id))}
                                >
                                    {timeLabel(session, recording)}
                                </button>
                            ))}
                        </div>
                    ) : null}
                    {player(chosen, sessionRecordingToShow(course, chosen, true, false).tracks)}
                    <p className="course-recording-of">
                        <Link to={href(chosen)}>
                            {sprintf(
                                /* translators: %s: the name of the time slot that was recorded, e.g. "Main session". */
                                __('Open the page for %s', 'iarf-network'),
                                timeLabel(session, chosen),
                            )}
                        </Link>
                    </p>
                </>
            )}
            {withheld && (
                <p className="course-recording-summary mb-6 flex items-center gap-2 text-sm leading-6">
                    <Icon name="video" /> {__('Recordings available.', 'iarf-network')}
                </p>
            )}
            {showPending && (
                <div
                    role="status"
                    className="course-recording-placeholder flex items-start gap-3 rounded-lg border border-dashed px-4 py-3 text-sm leading-6"
                >
                    <Icon name="video" className="mt-1 shrink-0" />
                    <p>
                        <span className="font-medium">
                            {recordingOverdue
                                ? __('No recording has been added.', 'iarf-network')
                                : __('Video not yet available.', 'iarf-network')}
                        </span>
                        <br />
                        {recordingOverdue
                            ? __(
                                  'One was planned for this session, but it has not been published.',
                                  'iarf-network',
                              )
                            : __('Please check back later.', 'iarf-network')}
                    </p>
                </div>
            )}
        </CourseUnitSection>
    );
}

/** A recording's player, with "Resume from" and the start at a time from a text. */
function RecordingPlayer({
    course,
    session,
    tracks,
    isEnrolled,
    language,
    languageRegistry,
    controlRef,
    startAt,
    sectionRef,
}: Pick<
    RecordingProps,
    'course' | 'session' | 'isEnrolled' | 'language' | 'languageRegistry' | 'controlRef'
> & {
    tracks: ReturnType<typeof sessionRecordingToShow>['tracks'];
    startAt: number | null;
    sectionRef: RefObject<HTMLElement | null>;
}) {
    const ownControlRef = useRef<RecordingControl | null>(null);
    const playerRef = controlRef ?? ownControlRef;
    // Opened at a time from a course text: seek once, bring the player into view and move the
    // focus to it, a frame later than the layout's own scroll to the top on arriving from
    // another view.
    const startedRef = useRef('');
    useEffect(() => {
        if (startAt === null) return;
        const key = `${session.id}:${startAt}`;
        if (startedRef.current === key) return;
        const frame = window.requestAnimationFrame(() => {
            if (!playerRef.current) return;
            startedRef.current = key;
            playerRef.current.seekTo(startAt);
            const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            sectionRef.current?.scrollIntoView({
                block: 'start',
                behavior: reduce ? 'auto' : 'smooth',
            });
            sectionRef.current?.focus({ preventScroll: true });
        });
        return () => window.cancelAnimationFrame(frame);
    }, [playerRef, sectionRef, session.id, startAt]);
    // Where the learner stopped, on this device (P10); a time from a text wins.
    const place = useMediaPlace(`media:${course.id}:${session.id}`);
    // How far recordings are watched, by everyone who can open them, as totals.
    const counted = countsAudience(course);
    const courseId = Number(course.id);
    const sessionId = Number(session.id);
    const onWatched = useMemo(
        () =>
            counted
                ? createWatchSteps((metric) =>
                      countAudience(courseId, { object: 'video', id: sessionId, metric }),
                  )
                : null,
        [counted, courseId, sessionId],
    );
    const { onProgress: keepPlace } = place;
    const onProgress = useCallback(
        (position: number, duration: number, playing: boolean) => {
            keepPlace(position, duration);
            onWatched?.(position, duration, playing);
        },
        [keepPlace, onWatched],
    );
    return (
        <>
            {place.offer !== null && startAt === null && (
                <button
                    type="button"
                    className="course-recording-resume"
                    onClick={() => {
                        const at = place.offer;
                        place.dismiss();
                        if (at !== null) playerRef.current?.play(at);
                    }}
                >
                    <Icon name="play" />
                    {sprintf(
                        /* translators: %s: a time in the recording, e.g. "12:34". */
                        __('Resume from %s', 'iarf-network'),
                        formatPlaceTime(place.offer),
                    )}
                </button>
            )}
            <LocalizedMediaPlayer
                entity={{
                    ...session,
                    source_language: course.source_language,
                    media_tracks: tracks,
                }}
                pageLanguage={language}
                languageRegistry={languageRegistry}
                controlRef={playerRef}
                onProgress={onProgress}
                className="mb-6"
                telemetry={{
                    enabled: Boolean(isEnrolled && course.feature_flags?.learning_events),
                    courseId: Number(course.id),
                    syllabusId: Number(session.id),
                }}
            />
        </>
    );
}
