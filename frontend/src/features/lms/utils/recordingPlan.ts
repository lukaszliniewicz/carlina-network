import type {
    Course,
    CourseMediaTrack,
    CourseSyllabusItem,
    RecordingPlan,
    SessionRecordingPlan,
} from '@/types';

export const normalizeRecordingPlan = (value: unknown): RecordingPlan =>
    value === 'planned' || value === 'not_planned' ? value : 'unspecified';

export const inheritRecordingPlan = (
    value: SessionRecordingPlan | undefined,
    parent: RecordingPlan,
): RecordingPlan => (value === 'planned' || value === 'not_planned' ? value : parent);

export function sessionRecordingPlan(course: Course, session: CourseSyllabusItem): RecordingPlan {
    const visit = (
        items: CourseSyllabusItem[],
        parent: RecordingPlan,
    ): RecordingPlan | undefined => {
        for (const item of items) {
            const resolved = inheritRecordingPlan(item.recording_plan, parent);
            if (Number(item.id) === Number(session.id)) return resolved;
            const child = visit(item.occurrences || [], resolved);
            if (child !== undefined) return child;
        }
    };
    return (
        visit(course.syllabus || [], normalizeRecordingPlan(course.recording_plan)) ??
        inheritRecordingPlan(session.recording_plan, normalizeRecordingPlan(course.recording_plan))
    );
}

export function recordingSummary(course: Course): {
    planned: number;
    notPlanned: number;
    unspecified: number;
    total: number;
} {
    const plans: RecordingPlan[] = [];
    const visit = (items: CourseSyllabusItem[], parent: RecordingPlan) => {
        for (const item of items) {
            const plan = inheritRecordingPlan(item.recording_plan, parent);
            if (item.occurrences?.length) visit(item.occurrences, plan);
            else plans.push(plan);
        }
    };
    const coursePlan = normalizeRecordingPlan(course.recording_plan);
    visit(course.syllabus || [], coursePlan);
    if (!plans.length) plans.push(coursePlan);
    return {
        planned: plans.filter((plan) => plan === 'planned').length,
        notPlanned: plans.filter((plan) => plan === 'not_planned').length,
        unspecified: plans.filter((plan) => plan === 'unspecified').length,
        total: plans.length,
    };
}

export function sessionRecordingTracks(
    course: Course,
    session: CourseSyllabusItem,
): CourseMediaTrack[] {
    const tracks = [
        ...(session.media_tracks || []),
        ...(course.media_tracks || []).filter(
            (track) =>
                track.entity_type === 'syllabus' && Number(track.entity_id) === Number(session.id),
        ),
    ];
    // Learner projections intentionally omit internal IDs. Deduplicate those
    // records by the logical track tuple instead of collapsing every one to
    // the same undefined key (and retaining only the final dub).
    return [
        ...new Map(
            tracks.map((track) => [
                track.id
                    ? `id:${track.id}`
                    : JSON.stringify([
                          track.entity_type || 'syllabus',
                          track.entity_id || session.id,
                          track.role,
                          (track.language_code || track.language || 'und').toLowerCase(),
                          track.timeline_group || 'original',
                      ]),
                track,
            ]),
        ).values(),
    ];
}

export const isPlayableRecordingTrack = (track: CourseMediaTrack): boolean =>
    track.readiness_status === 'ready' &&
    (track.role === 'main' || (track.role === 'dub' && track.dub_mode === 'separate_video')) &&
    (track.sources || []).some(
        (source) =>
            source.readiness_status === 'ready' &&
            (source.provider === 'youtube'
                ? /^[A-Za-z0-9_-]{11}$/.test(source.provider_ref || '')
                : Boolean(source.source_url)),
    );

export function releasedRecordings(
    course: Course,
    sessions = course.syllabus || [],
): CourseSyllabusItem[] {
    return sessions.flatMap((session) => {
        const start = session.start_date?.replace(' ', 'T');
        const upcoming = Boolean(
            start &&
            new Date(/Z$|[+-]\d\d:\d\d$/.test(start) ? start : `${start}Z`).getTime() > Date.now(),
        );
        const available =
            !upcoming &&
            (Boolean(session.recording_url) ||
                sessionRecordingTracks(course, session).some(isPlayableRecordingTrack));
        return [
            ...(available ? [session] : []),
            ...releasedRecordings(course, session.occurrences || []),
        ];
    });
}

/** What there is to watch for a session: its own recording, or those of its time slots. */
export function sessionRecordingToShow(
    course: Course,
    session: CourseSyllabusItem,
    isPast: boolean,
    isUpcoming: boolean,
) {
    const tracks = sessionRecordingTracks(course, session);
    const playable = !isUpcoming && tracks.some(isPlayableRecordingTrack);
    const legacy = !playable && isPast && session.recording_url;
    const timeSlotRecordings =
        !playable && !legacy ? releasedRecordings(course, session.occurrences || []) : [];
    return { tracks, playable, legacy, timeSlotRecordings };
}

/**
 * Whether a session's page has a recording to watch, as the page's recording section decides it: the
 * page's own, or on a time slot's page with nothing of its own, its session's. Links to the time
 * slots' recordings count; a recording that is only planned does not.
 */
export function hasRecordingToWatch({
    course,
    session,
    isPast,
    isUpcoming,
    parent,
    parentIsPast = false,
    parentIsUpcoming = false,
}: {
    course: Course;
    session: CourseSyllabusItem;
    isPast: boolean;
    isUpcoming: boolean;
    parent?: CourseSyllabusItem;
    parentIsPast?: boolean;
    parentIsUpcoming?: boolean;
}): boolean {
    const watchable = (shown: ReturnType<typeof sessionRecordingToShow>, own: CourseSyllabusItem) =>
        Boolean(shown.playable || shown.legacy) ||
        shown.timeSlotRecordings.some((recording) => Number(recording.id) !== Number(own.id));
    if (watchable(sessionRecordingToShow(course, session, isPast, isUpcoming), session))
        return true;
    return Boolean(
        parent &&
        watchable(sessionRecordingToShow(course, parent, parentIsPast, parentIsUpcoming), session),
    );
}

/**
 * Whether a session, or one of its time slots, has a released recording that this reader may not
 * open. The server withholds the recording and says only that it exists (`recording_released`).
 */
export function recordingWithheld(session: CourseSyllabusItem): boolean {
    return (
        session.recording_released === true ||
        (session.occurrences || []).some((slot) => recordingWithheld(slot))
    );
}

/**
 * Whether a unit's page has its recording section (P11): a recording to watch, as
 * hasRecordingToWatch decides it, a released recording this reader may not open, or the placeholder
 * of one that was planned and is not out yet. The page and its contents in the outline both ask
 * this, so they list the same sections.
 */
export function recordingSectionShown(options: Parameters<typeof hasRecordingToWatch>[0]): boolean {
    if (hasRecordingToWatch(options)) return true;
    const { course, session, isPast, isUpcoming, parent } = options;
    if (recordingWithheld(session) || (parent && recordingWithheld(parent))) return true;
    const own = sessionRecordingToShow(course, session, isPast, isUpcoming);
    return (
        !own.playable &&
        !own.legacy &&
        own.timeSlotRecordings.length === 0 &&
        isPast &&
        sessionRecordingPlan(course, session) === 'planned'
    );
}
