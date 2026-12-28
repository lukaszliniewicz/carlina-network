import type { Course } from '../../../../types/index.ts';

/**
 * Date logic for the catalogue calendar: time slots bucketed into days of the
 * display time zone, month grids and month stepping. Plain Intl only, no
 * FullCalendar or date-fns-tz, and nothing here reads the DOM or settings, so
 * unit tests import it directly.
 */

/** One time slot of a published course, as `GET iarf-lms/v1/courses` lists it. */
export interface CourseUpcomingOccurrence {
    session_id: number;
    occurrence_id: number;
    title: string;
    session_title: string;
    start_time: string;
    duration_minutes: number;
    permalink: string;
}

/** A catalogue course with its calendar list (scope=all reads only). */
export type CalendarCourse = Course & { upcoming_occurrences?: CourseUpcomingOccurrence[] };

export interface CalendarSlot {
    /** The leaf syllabus ID: the occurrence, or the session itself. */
    leafId: number;
    title: string;
    startMs: number;
    endMs: number;
    permalink: string;
}

/** Every slot of one session on one day of the display zone. */
export interface CalendarSessionDay {
    key: string;
    course: CalendarCourse;
    sessionId: number;
    sessionTitle: string;
    /** YYYY-MM-DD in the display zone. */
    day: string;
    slots: CalendarSlot[];
}

export const DEFAULT_SLOT_MINUTES = 60;

const dayFormatters = new Map<string, Intl.DateTimeFormat>();

const dayFormatter = (timeZone: string): Intl.DateTimeFormat => {
    let formatter = dayFormatters.get(timeZone);
    if (!formatter) {
        formatter = new Intl.DateTimeFormat('en-US', {
            timeZone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        });
        dayFormatters.set(timeZone, formatter);
    }
    return formatter;
};

/** A usable IANA zone, or UTC. */
export const safeTimeZone = (timeZone: string | null | undefined): string => {
    if (!timeZone) return 'UTC';
    try {
        dayFormatter(timeZone);
        return timeZone;
    } catch {
        return 'UTC';
    }
};

/** The calendar day (YYYY-MM-DD) an instant falls on in a time zone. */
export const zonedDay = (instantMs: number, timeZone: string): string => {
    const parts = dayFormatter(safeTimeZone(timeZone)).formatToParts(new Date(instantMs));
    const value = (type: Intl.DateTimeFormatPartTypes) =>
        parts.find((part) => part.type === type)?.value ?? '';
    return `${value('year')}-${value('month')}-${value('day')}`;
};

/** YYYY-MM of a day or month key. */
export const monthOf = (day: string): string => day.slice(0, 7);

const civil = (key: string): { year: number; month: number; day: number } => {
    const [year = 1970, month = 1, day = 1] = key.split('-').map(Number);
    return { year, month, day };
};

const pad = (value: number): string => String(value).padStart(2, '0');

/** A month key moved by a number of months. */
export const addMonths = (month: string, count: number): string => {
    const { year, month: index } = civil(month);
    const date = new Date(Date.UTC(year, index - 1 + count, 1));
    return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}`;
};

/** Noon UTC on a civil day: a Date that names that day in every zone's formatter set to UTC. */
export const civilDate = (key: string): Date => {
    const { year, month, day } = civil(key.length === 7 ? `${key}-01` : key);
    return new Date(Date.UTC(year, month - 1, day, 12));
};

export interface MonthCell {
    /** Stable key: the day, or the padding position outside the month. */
    key: string;
    /** YYYY-MM-DD, or null outside the month. */
    day: string | null;
}

/**
 * The weeks of a month as rows of cells. `firstDay` is the first weekday of
 * the reader's week: 0 Sunday, 1 Monday.
 */
export const monthWeeks = (month: string, firstDay: number): MonthCell[][] => {
    const { year, month: index } = civil(month);
    const first = new Date(Date.UTC(year, index - 1, 1));
    const length = new Date(Date.UTC(year, index, 0)).getUTCDate();
    const lead = (first.getUTCDay() - firstDay + 7) % 7;
    const cells: MonthCell[] = [];
    for (let pad = 0; pad < lead; pad += 1) cells.push({ key: `before-${pad}`, day: null });
    for (let day = 1; day <= length; day += 1) {
        const key = `${month}-${String(day).padStart(2, '0')}`;
        cells.push({ key, day: key });
    }
    for (let pad = 0; cells.length % 7; pad += 1) cells.push({ key: `after-${pad}`, day: null });
    const weeks: MonthCell[][] = [];
    for (let start = 0; start < cells.length; start += 7) weeks.push(cells.slice(start, start + 7));
    return weeks;
};

/**
 * Group published slots into one entry per session per day of the display
 * zone, from slots still running at `nowMs`. Entries are ordered by their
 * first slot, then by course title; slots within an entry by start.
 */
export const calendarSessionDays = (
    courses: readonly CalendarCourse[],
    timeZone: string,
    nowMs: number,
): CalendarSessionDay[] => {
    const zone = safeTimeZone(timeZone);
    const groups = new Map<string, CalendarSessionDay>();
    for (const course of courses) {
        for (const occurrence of course.upcoming_occurrences ?? []) {
            const startMs = Date.parse(occurrence.start_time);
            if (!Number.isFinite(startMs)) continue;
            const minutes =
                occurrence.duration_minutes > 0
                    ? occurrence.duration_minutes
                    : DEFAULT_SLOT_MINUTES;
            const endMs = startMs + minutes * 60_000;
            if (endMs <= nowMs) continue;
            const day = zonedDay(startMs, zone);
            const sessionId = Number(occurrence.session_id) || 0;
            const key = `${course.id}:${sessionId}:${day}`;
            let group = groups.get(key);
            if (!group) {
                group = {
                    key,
                    course,
                    sessionId,
                    sessionTitle: occurrence.session_title || occurrence.title,
                    day,
                    slots: [],
                };
                groups.set(key, group);
            }
            group.slots.push({
                leafId: Number(occurrence.occurrence_id) || sessionId,
                title: occurrence.title,
                startMs,
                endMs,
                permalink: occurrence.permalink,
            });
        }
    }
    const entries = [...groups.values()];
    for (const entry of entries) {
        entry.slots.sort(
            (left, right) => left.startMs - right.startMs || left.leafId - right.leafId,
        );
    }
    return entries.sort(
        (left, right) =>
            left.slots[0].startMs - right.slots[0].startMs ||
            String(left.course.title).localeCompare(String(right.course.title)) ||
            left.sessionId - right.sessionId,
    );
};

/** Entries keyed by day, in entry order. */
export const entriesByDay = (
    entries: readonly CalendarSessionDay[],
): Map<string, CalendarSessionDay[]> => {
    const days = new Map<string, CalendarSessionDay[]>();
    for (const entry of entries) {
        const list = days.get(entry.day);
        if (list) list.push(entry);
        else days.set(entry.day, [entry]);
    }
    return days;
};

/** The first month after `month`, up to `lastMonth`, that has an entry; or null. */
export const nextMonthWithEntries = (
    entries: readonly CalendarSessionDay[],
    month: string,
    lastMonth: string,
): string | null => {
    let found: string | null = null;
    for (const entry of entries) {
        const candidate = monthOf(entry.day);
        if (candidate > month && candidate <= lastMonth && (!found || candidate < found)) {
            found = candidate;
        }
    }
    return found;
};
