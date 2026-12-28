import type { Course, CourseSyllabusItem, CourseTextEntry } from '../../../../types/index.ts';
import { syllabusUnitSchedule, unitMeetsLive } from '../../utils/liveMeetings.ts';
import { recordingSectionShown } from '../../utils/recordingPlan.ts';
import { unitTexts } from './texts/textIndex.ts';

/** The open unit, or a time slot with its session as `parent`. */
export type UnitPageSession = CourseSyllabusItem & { parent?: CourseSyllabusItem };

/** The sections' anchors. `recording` is older than the others: "Watch the recording" uses it. */
export const UNIT_SECTION_ID = {
    meeting: 'session-meeting',
    recording: 'recording',
    readings: 'session-readings',
    resources: 'session-resources',
    activities: 'session-activities',
    about: 'session-about',
    times: 'session-times',
} as const;

export type UnitSectionKey = keyof typeof UNIT_SECTION_ID;

export interface UnitPageModel {
    /** The session: the unit itself, or a time slot's parent. */
    unit: CourseSyllabusItem;
    /** The time slot whose page this is. */
    slot: CourseSyllabusItem | null;
    /** The session's time slots. More than one makes "Held at n times". */
    slots: CourseSyllabusItem[];
    /** Whether the unit meets live (rule 3): a session, not a lesson worked through alone. */
    live: boolean;
    /** Meeting: the time and Join while a meeting is ahead; a time slot's page always leads with it. */
    meeting: boolean;
    recording: boolean;
    texts: CourseTextEntry[];
    /** Files and links shown: the page's own, and on a time slot's page its session's too. */
    resources: number;
    about: boolean;
    /** On a session held at several times, once they are all over: the times, each with its page. */
    times: boolean;
    /** A time slot's own note, when it says something its session's description does not. */
    note: string;
}

export const hasText = (html: string | null | undefined) =>
    Boolean(
        (html ?? '')
            .replace(/<[^>]*>/g, ' ')
            .replace(/&nbsp;/g, ' ')
            .trim(),
    );

/**
 * Which sections a unit's page has, in the order it shows them (P11): Meeting, Recording,
 * Readings, Resources, About, and on a session held at several times that are all over, Time
 * slots. Activities load on their own and are not listed.
 */
export function unitPageModel({
    course,
    session,
    isSessionPast,
    isSessionUpcoming,
    hasPeople,
}: {
    course: Course;
    session: UnitPageSession;
    isSessionPast: (row: CourseSyllabusItem) => boolean;
    isSessionUpcoming: (row: CourseSyllabusItem) => boolean;
    hasPeople: boolean;
}): UnitPageModel {
    const parent = session.parent;
    const unit = parent ?? session;
    const slot = parent ? session : null;
    const slots = unit.occurrences ?? [];
    const past = isSessionPast(session);
    // A session with one time slot keeps the single meeting's form, as the schedule always has.
    const dated = slots.length === 1 && !slot ? slots[0] : session;
    const meeting = slot
        ? true
        : slots.length > 1
          ? !past
          : !isSessionPast(dated) && Boolean(dated.start_date || dated.zoom_join_url);
    const note =
        slot && hasText(slot.description) && slot.description !== unit.description
            ? (slot.description ?? '')
            : '';
    return {
        unit,
        slot,
        slots,
        live: unitMeetsLive(syllabusUnitSchedule(unit), course),
        meeting,
        recording: recordingSectionShown({
            course,
            session,
            isPast: past,
            isUpcoming: isSessionUpcoming(session),
            parent,
            parentIsPast: Boolean(parent && isSessionPast(parent)),
            parentIsUpcoming: Boolean(parent && isSessionUpcoming(parent)),
        }),
        texts: unitTexts(course, unit.id),
        resources:
            (session.attachments?.length ?? 0) + (slot ? (unit.attachments?.length ?? 0) : 0),
        about: hasText(unit.description) || hasPeople,
        times: !slot && slots.length > 1 && past,
        note,
    };
}

/**
 * Brings the start of a unit's page to just under the sticky row when it has been scrolled past;
 * otherwise leaves the page where it is.
 */
export function showUnitStart() {
    const header = document.querySelector('.iarf-course-view-shell .course-page-header');
    if (!header) return;
    const covered = parseFloat(
        document.documentElement.style.getPropertyValue('--course-covered-top'),
    );
    const start = header.getBoundingClientRect().bottom - (Number.isFinite(covered) ? covered : 0);
    if (start < 0) window.scrollBy({ top: Math.floor(start), behavior: 'instant' });
}

/** Scrolls a section of the unit's page into view below the sticky row and moves focus to it. */
export function goToUnitSection(key: UnitSectionKey) {
    // Two frames: a sheet that was just closed gives the page its scroll back first.
    window.requestAnimationFrame(() =>
        window.requestAnimationFrame(() => {
            const section = document.getElementById(UNIT_SECTION_ID[key]);
            if (!section) return;
            const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            section.scrollIntoView({ block: 'start', behavior: reduce ? 'auto' : 'smooth' });
            section.focus({ preventScroll: true });
        }),
    );
}
