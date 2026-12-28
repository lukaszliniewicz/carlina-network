import type { Course, CourseSyllabusItem, CourseUpcomingSession } from '../../../types/index.ts';
import {
    normalizeSessionDuration,
    parseCourseSessionInstant,
    resolveSessionZoom,
    sessionStartMs,
} from './courseCalendarExport.ts';

/**
 * When and where a course meets: rule 3 of the LMS structure plan, the next meeting, and the
 * join address's decision. Pure functions over the course read, so tests run them in Node.
 * Meeting links come only from the read itself, which carries them only for people who may
 * view the course's content; nothing here fetches or widens them.
 */

/** From ten minutes before the start until the end, a meeting is live. */
export const LIVE_LEAD_MS = 10 * 60_000;
/** The join address goes straight to a meeting that is live or starts within the hour. */
export const JOIN_LEAD_MS = 60 * 60_000;
/** The catalogue offers Join from thirty minutes before the start. */
export const CATALOGUE_JOIN_LEAD_MS = 30 * 60_000;

/** What rule 3 reads about one unit (a top-level syllabus row). */
export interface UnitSchedule {
    id: number;
    /** The unit has at least one time slot. */
    timeSlots: boolean;
    /** The unit has a Zoom meeting (`zoom_mode` other than `none`). */
    zoomMeeting: boolean;
    /** The unit has a start time. */
    dated: boolean;
}

export type CourseKind = Partial<Pick<Course, 'type' | 'content_locking' | 'structure'>>;

export const NO_UNITS: ReadonlySet<number> = new Set();

const noMeetingSets = new WeakMap<readonly number[], ReadonlySet<number>>();

/**
 * The units the author marked "no live meeting", from the course's structure (P7). Every
 * function here that takes a course reads it by default, so a caller cannot leave it out.
 */
export const courseNoLiveMeeting = (course: CourseKind | null | undefined): ReadonlySet<number> => {
    const list = course?.structure?.no_meeting;
    if (!list?.length) return NO_UNITS;
    let set = noMeetingSets.get(list);
    if (!set) {
        set = new Set(list.map(Number));
        noMeetingSets.set(list, set);
    }
    return set;
};

/**
 * Whether a unit meets live: a session if it does, a lesson (or, in a dripped self-paced
 * course, a release date) if it does not. Rule 3 of the plan, and the only place that decides
 * it:
 *
 * - time slots, or a Zoom meeting: a session;
 * - a date: a session. A self-paced lesson's release date is a field of its own (P10), so a
 *   date never means two things;
 * - nothing: a lesson in a self-paced course, elsewhere a session to be announced, unless the
 *   unit is on the "no live meeting" list. That list cannot hide a meeting: it counts only
 *   while the unit has no date, slot or Zoom meeting.
 *
 * The list is stored with sections (P7) and read from the course unless a caller passes one.
 */
export const unitMeetsLive = (
    unit: UnitSchedule,
    course: CourseKind,
    noLiveMeeting: ReadonlySet<number> = courseNoLiveMeeting(course),
): boolean => {
    if (unit.timeSlots || unit.zoomMeeting || unit.dated) return true;
    if (course.type === 'self-paced') return false;
    return !noLiveMeeting.has(unit.id);
};

/** Rule 3's inputs from a unit of the course read. */
export const syllabusUnitSchedule = (unit: CourseSyllabusItem): UnitSchedule => ({
    id: Number(unit.id),
    timeSlots: (unit.occurrences ?? []).length > 0,
    // The server always names the mode; an older read without one counts a link as a meeting.
    zoomMeeting: unit.zoom_mode
        ? unit.zoom_mode !== 'none'
        : Boolean(unit.zoom_join_url || unit.zoom_meeting_id),
    dated: sessionStartMs(unit) !== null,
});

/** One meeting of a course: a dated session, or one time slot of a session. */
export interface CourseMeeting {
    /** The session (top-level syllabus row) the meeting belongs to. */
    unit: CourseSyllabusItem;
    /** The time slot, when the session is held at several times. */
    slot: CourseSyllabusItem | null;
    startMs: number;
    endMs: number;
    /** The meeting link when the read carries one, else ''. */
    joinUrl: string;
}

type ScheduledCourse = CourseKind & Pick<Course, 'syllabus'>;

/**
 * Every meeting that has not ended, soonest first (a live meeting comes before the next
 * one). A session with time slots meets at its slots; any other session that meets live
 * meets at its own date. Undated sessions ("to be announced") have no meeting yet.
 */
export const upcomingCourseMeetings = (
    course: ScheduledCourse,
    nowMs: number,
    noLiveMeeting: ReadonlySet<number> = courseNoLiveMeeting(course),
): CourseMeeting[] => {
    const meetings: CourseMeeting[] = [];
    for (const unit of course.syllabus ?? []) {
        if (!unitMeetsLive(syllabusUnitSchedule(unit), course, noLiveMeeting)) continue;
        const slots = unit.occurrences ?? [];
        for (const row of slots.length > 0 ? slots : [unit]) {
            const startMs = sessionStartMs(row);
            if (startMs === null) continue;
            const endMs = startMs + normalizeSessionDuration(row) * 60_000;
            if (endMs <= nowMs) continue;
            meetings.push({
                unit,
                slot: slots.length > 0 ? row : null,
                startMs,
                endMs,
                // Joining fields come from the row itself: a slot never borrows its session's.
                joinUrl: resolveSessionZoom(row).url ?? '',
            });
        }
    }
    // A stable sort: meetings that start together keep the order of the outline.
    return meetings.sort((left, right) => left.startMs - right.startMs);
};

export interface NextCourseMeeting {
    meeting: CourseMeeting;
    /** The upcoming meetings of the same session, soonest first: its time slots, or itself. */
    sessionMeetings: CourseMeeting[];
}

/** The soonest meeting that has not ended, with the other times of its session. */
export const nextCourseMeeting = (
    course: ScheduledCourse,
    nowMs: number,
    noLiveMeeting: ReadonlySet<number> = courseNoLiveMeeting(course),
): NextCourseMeeting | null => {
    const meetings = upcomingCourseMeetings(course, nowMs, noLiveMeeting);
    const meeting = meetings[0];
    if (!meeting) return null;
    return {
        meeting,
        sessionMeetings: meetings.filter((candidate) => candidate.unit === meeting.unit),
    };
};

/** A unit's page: a session, or one time slot of a session (`parent` is its session). */
export type PageRow = CourseSyllabusItem & { parent?: CourseSyllabusItem };

export interface PageMeetings {
    /**
     * The page's own meetings that have not ended, soonest first: the session's time slots or
     * the session itself, and on a time slot's page that slot alone. Null when none is left.
     */
    own: NextCourseMeeting | null;
    /**
     * When every meeting of the page has a start and all are over: the first and the last
     * start. Null otherwise, and for a page with a meeting still undated.
     */
    held: { firstMs: number; lastMs: number } | null;
}

/**
 * What a unit's page says about its own time (lessons plan 6.2): its meetings that have not
 * ended, or, once they are all over, when it was held. A unit that does not meet live (rule 3)
 * has neither, and nor has one with no date yet.
 */
export const pageMeetings = (
    course: CourseKind,
    page: PageRow,
    nowMs: number,
    noLiveMeeting: ReadonlySet<number> = courseNoLiveMeeting(course),
): PageMeetings => {
    const unit = page.parent ?? page;
    const slot = page.parent ? page : null;
    if (!unitMeetsLive(syllabusUnitSchedule(unit), course, noLiveMeeting))
        return { own: null, held: null };
    const upcoming = upcomingCourseMeetings({ ...course, syllabus: [unit] }, nowMs, noLiveMeeting)
        // On a time slot's page, that slot's meeting only.
        .filter((meeting) => !slot || Number(meeting.slot?.id) === Number(slot.id));
    if (upcoming.length > 0)
        return { own: { meeting: upcoming[0], sessionMeetings: upcoming }, held: null };
    const slots = unit.occurrences ?? [];
    const rows = slot ? [slot] : slots.length > 0 ? slots : [unit];
    const starts = rows
        .map((row) => sessionStartMs(row))
        .filter((start): start is number => start !== null);
    // A meeting without a date is not over: the page was not held yet.
    if (starts.length === 0 || starts.length < rows.length) return { own: null, held: null };
    return { own: null, held: { firstMs: Math.min(...starts), lastMs: Math.max(...starts) } };
};

/**
 * Separators an author puts between a session's title and a time slot's own name. A hyphen or
 * an en dash counts only with a space before and after it: without them it joins a word or a
 * range ("Self-care", "Week 1-2", "Week 1\u20132").
 */
const SLOT_NAME_SEPARATOR = /^(?:\s*[\u2014:|\u00b7]|\s+[-\u2013](?=\s))\s*/;

/**
 * A time slot's name under its session's title: authors often write the session's title into
 * every slot's ("The Concept of Freedom — First session (BEYOND)"), which the heading above
 * already says. The slot's own words, or its whole title when nothing else is left.
 */
export const slotName = (meeting: Pick<CourseMeeting, 'unit' | 'slot'>): string => {
    const title = (meeting.slot?.title || meeting.unit.title).trim();
    const session = meeting.unit.title.trim();
    if (!meeting.slot || !session || title.length <= session.length) return title;
    if (title.slice(0, session.length).toLocaleLowerCase() !== session.toLocaleLowerCase())
        return title;
    const rest = title.slice(session.length);
    const separator = rest.match(SLOT_NAME_SEPARATOR);
    if (!separator || separator[0].trim() === '') return title;
    const name = rest.slice(separator[0].length).trim();
    return name || title;
};

/** Whether a meeting is one of a page's own meetings. */
export const isPageMeeting = (meeting: CourseMeeting, own: NextCourseMeeting | null): boolean =>
    own?.sessionMeetings.some(
        (candidate) =>
            Number(candidate.unit.id) === Number(meeting.unit.id) &&
            Number(candidate.slot?.id ?? 0) === Number(meeting.slot?.id ?? 0),
    ) ?? false;

export const isMeetingLive = (meeting: Pick<CourseMeeting, 'startMs' | 'endMs'>, nowMs: number) =>
    nowMs >= meeting.startMs - LIVE_LEAD_MS && nowMs < meeting.endMs;

export type JoinDecision =
    /** Signed out, and the course's content is not open to everyone: sign in, then come back. */
    | { kind: 'sign-in' }
    /** The course page: no meeting to go to, or the reader may not view the content. */
    | { kind: 'course' }
    /** Straight to the meeting. */
    | { kind: 'meeting'; url: string }
    /** A session's page, or a time slot's page. */
    | { kind: 'page'; session: CourseSyllabusItem };

/**
 * Where `/courses/{course}/join` goes. For someone who may view the content: the meeting
 * when one is live or starts within the hour, its page when that meeting has no link, and
 * otherwise the page of the session that meets next. Anyone else is never sent to a
 * meeting: a signed-out visitor is asked to sign in, a member who may not view the content
 * goes to the course page, which says how to enrol.
 */
export const decideJoin = ({
    course,
    canViewContent,
    signedIn,
    nowMs,
    noLiveMeeting = courseNoLiveMeeting(course),
}: {
    course: ScheduledCourse;
    canViewContent: boolean;
    signedIn: boolean;
    nowMs: number;
    noLiveMeeting?: ReadonlySet<number>;
}): JoinDecision => {
    if (!canViewContent) return signedIn ? { kind: 'course' } : { kind: 'sign-in' };
    const next = upcomingCourseMeetings(course, nowMs, noLiveMeeting)[0];
    if (!next) return { kind: 'course' };
    if (nowMs >= next.startMs - JOIN_LEAD_MS) {
        return next.joinUrl
            ? { kind: 'meeting', url: next.joinUrl }
            : { kind: 'page', session: next.slot ?? next.unit };
    }
    return { kind: 'page', session: next.unit };
};

/** A time slot as the catalogue's list read describes it (`upcoming_occurrences`). */
export interface CatalogueSlot {
    session_id: number;
    occurrence_id?: number;
    title?: string;
    session_title?: string;
    start_time?: string;
    start_date?: string;
    duration_minutes?: number;
}

export type CatalogueCourse = CourseKind &
    Partial<
        Pick<
            Course,
            | 'upcoming_sessions'
            | 'next_session_id'
            | 'next_session_time'
            | 'next_session_date'
            | 'next_session_title'
            | 'next_session_duration_minutes'
        >
    > & { upcoming_occurrences?: CatalogueSlot[] };

/** One session's soonest meeting that has not ended, from the catalogue's list read. */
export interface CatalogueMeeting {
    sessionId: number;
    /** The time slot, or 0 for a session without slots. */
    occurrenceId: number;
    /** The session's title as the read gives it, or '' when it gives none. */
    title: string;
    startMs: number;
    endMs: number;
}

const catalogueEnd = (startMs: number, minutes?: number) =>
    startMs + normalizeSessionDuration({ duration_minutes: minutes }) * 60_000;

/**
 * The catalogue's meetings of one course, one per session, soonest first. The list read
 * carries no meeting link, ever. Its `upcoming_sessions` start after the read, so a session
 * that has started is taken from `upcoming_occurrences` (catalogue reads only), which keep
 * slots until they end. The read names no Zoom meeting, so rule 3 sees dates and slots only.
 */
export const catalogueSessionMeetings = (
    course: CatalogueCourse,
    nowMs: number,
): CatalogueMeeting[] => {
    const bySession = new Map<number, CatalogueMeeting>();
    const titles = new Map<number, string>();
    const consider = (
        sessionId: number,
        occurrenceId: number,
        title: string,
        startMs: number | null,
        minutes?: number,
    ) => {
        if (startMs === null) return;
        const endMs = catalogueEnd(startMs, minutes);
        if (endMs <= nowMs) return;
        const schedule = { id: sessionId, timeSlots: occurrenceId > 0, zoomMeeting: false };
        if (!unitMeetsLive({ ...schedule, dated: true }, course)) return;
        const known = bySession.get(sessionId);
        if (known && known.startMs <= startMs) return;
        bySession.set(sessionId, { sessionId, occurrenceId, title, startMs, endMs });
    };
    const projected: CourseUpcomingSession[] = course.upcoming_sessions ?? [];
    for (const session of projected) {
        const sessionId = Number(session.session_id || 0);
        const title = String(session.title || '').trim();
        if (title) titles.set(sessionId, title);
        consider(
            sessionId,
            Number(session.occurrence_id || 0),
            title,
            parseCourseSessionInstant(session.start_time) ??
                parseCourseSessionInstant(session.start_date),
            session.duration_minutes,
        );
    }
    if (projected.length === 0 && !course.upcoming_occurrences?.length) {
        consider(
            Number(course.next_session_id || 0),
            0,
            String(course.next_session_title || '').trim(),
            parseCourseSessionInstant(course.next_session_time) ??
                parseCourseSessionInstant(course.next_session_date),
            course.next_session_duration_minutes,
        );
    }
    for (const slot of course.upcoming_occurrences ?? []) {
        const sessionId = Number(slot.session_id || 0);
        consider(
            sessionId,
            Number(slot.occurrence_id || 0),
            titles.get(sessionId) ?? String(slot.session_title || slot.title || '').trim(),
            parseCourseSessionInstant(slot.start_time) ??
                parseCourseSessionInstant(slot.start_date),
            slot.duration_minutes,
        );
    }
    return Array.from(bySession.values()).sort(
        (left, right) => left.startMs - right.startMs || left.sessionId - right.sessionId,
    );
};

/** Whether the catalogue offers Join for a meeting: from thirty minutes before until it ends. */
export const catalogueOffersJoin = (
    meeting: Pick<CatalogueMeeting, 'startMs' | 'endMs'>,
    nowMs: number,
): boolean => nowMs >= meeting.startMs - CATALOGUE_JOIN_LEAD_MS && nowMs < meeting.endMs;

/** The course's meeting a catalogue card offers Join for, if any. */
export const catalogueJoinMeeting = (
    course: CatalogueCourse,
    nowMs: number,
): CatalogueMeeting | null => {
    const first = catalogueSessionMeetings(course, nowMs)[0];
    return first && catalogueOffersJoin(first, nowMs) ? first : null;
};

/** The parts of a meeting's start in the reader's zone. */
const startParts = (
    startMs: number,
    timeZone: string,
    locale: string,
    options: Intl.DateTimeFormatOptions,
): Intl.DateTimeFormatPart[] => {
    try {
        return new Intl.DateTimeFormat(locale, { ...options, timeZone }).formatToParts(startMs);
    } catch {
        // An unknown zone name: the device's own zone still names itself.
        return new Intl.DateTimeFormat(locale, options).formatToParts(startMs);
    }
};

const fullStartOptions = (length: 'short' | 'long'): Intl.DateTimeFormatOptions => ({
    weekday: length,
    day: 'numeric',
    month: length,
    hour: 'numeric',
    minute: '2-digit',
    timeZoneName: 'short',
});

/** A meeting's start in the reader's zone, with the zone named: "Sat 19 Dec, 17:00 CET". */
export const formatMeetingStart = (
    startMs: number,
    timeZone: string,
    locale: string,
    length: 'short' | 'long' = 'short',
): string =>
    startParts(startMs, timeZone, locale, fullStartOptions(length))
        .map((part) => part.value)
        .join('');

/**
 * The short form for a narrow bar, "19 Dec, 17:00": day, month, hour and minute in the reader's
 * zone, without the weekday or the zone's name (the full form stays for assistive technology).
 * The hour is written as the full form writes it (ICU pads it in some patterns and not in
 * others), so the two forms never disagree.
 */
export const formatMeetingStartCompact = (
    startMs: number,
    timeZone: string,
    locale: string,
): string => {
    const hour = startParts(startMs, timeZone, locale, fullStartOptions('short')).find(
        (part) => part.type === 'hour',
    )?.value;
    return startParts(startMs, timeZone, locale, {
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
    })
        .map((part) => (part.type === 'hour' && hour) || part.value)
        .join('');
};

const dayOptions: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'long', year: 'numeric' };

/**
 * The days a page's meetings were held, in the reader's zone: one day, "21 November 2026", or
 * the range when its time slots fell on different days there, "21 – 22 November 2026".
 */
export const formatMeetingDays = (
    firstMs: number,
    lastMs: number,
    timeZone: string,
    locale: string,
): string => {
    try {
        return new Intl.DateTimeFormat(locale, { ...dayOptions, timeZone }).formatRange(
            firstMs,
            lastMs,
        );
    } catch {
        // An unknown zone name: the device's own zone still names itself.
        return new Intl.DateTimeFormat(locale, dayOptions).formatRange(firstMs, lastMs);
    }
};
