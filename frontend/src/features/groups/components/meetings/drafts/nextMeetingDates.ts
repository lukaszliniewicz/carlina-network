import {
    dayInEventZone,
    formatForInput,
    inputToUTC,
} from '../../../../../shared/utils/timezone.ts';

export const MEETING_RHYTHMS = ['weekly', 'fortnightly', 'four_weeks', 'monthly'] as const;
export type MeetingRhythm = (typeof MEETING_RHYTHMS)[number];

const DAYS: Record<Exclude<MeetingRhythm, 'monthly'>, number> = {
    weekly: 7,
    fortnightly: 14,
    four_weeks: 28,
};
const DAY = 86_400_000;
/** Far more steps than any meeting on record needs; it ends the search when a date cannot be read. */
const MOST_STEPS = 2000;

const asText = (day: number) => new Date(day).toISOString().slice(0, 10);

/** The same weekday in a later month: the third Sunday follows the third, and a fifth is followed by the last. */
function sameWeekdayLater(year: number, month: number, day: number, months: number): number {
    const weekday = new Date(Date.UTC(year, month, day)).getUTCDay();
    const first = Date.UTC(year, month + months, 1);
    const firstMatch = 1 + ((weekday - new Date(first).getUTCDay() + 7) % 7);
    const length = new Date(Date.UTC(year, month + months + 1, 0)).getUTCDate();
    const wanted = firstMatch + (Math.ceil(day / 7) - 1) * 7;
    return first + ((wanted > length ? wanted - 7 : wanted) - 1) * DAY;
}

/** With the first date a year of monthly meetings. The server refuses more. */
export const MOST_FURTHER_DATES = 11;

/** The date so many steps of a rhythm after the start, at the same hour of the meeting's own clock; null when it cannot be read. */
function dateAfter(
    startAt: string | null,
    zone: string,
    rhythm: MeetingRhythm,
    step: number,
): string | null {
    const [date, clock] = formatForInput(startAt, zone).split('T');
    if (!date || !clock) return null;
    const [year, month, day] = date.split('-').map(Number);
    const next =
        rhythm === 'monthly'
            ? sameWeekdayLater(year, month - 1, day, step)
            : Date.UTC(year, month - 1, day) + step * DAYS[rhythm] * DAY;
    return inputToUTC(`${asText(next)}T${clock}`, zone) || null;
}

/** So many further dates of a meeting in a rhythm. */
export function furtherDates(
    startAt: string | null,
    zone: string,
    rhythm: MeetingRhythm,
    count: number,
): string[] {
    const dates = Array.from({ length: count }, (_, index) =>
        dateAfter(startAt, zone, rhythm, index + 1),
    );
    return dates.filter((date) => date !== null);
}

/**
 * The next date of a meeting in a rhythm, after now. It is counted on the meeting's own clock and calendar,
 * so the hour stays the same when summer time begins or ends. Null when the start cannot be read.
 */
export function nextMeetingDate(
    startAt: string | null,
    zone: string,
    rhythm: MeetingRhythm,
    now: Date = new Date(),
): string | null {
    for (let step = 1; step <= MOST_STEPS; step += 1) {
        const moment = dateAfter(startAt, zone, rhythm, step);
        if (!moment) return null;
        if (new Date(moment) > now) return moment;
    }
    return null;
}

export interface SuggestedDay {
    rhythm: MeetingRhythm;
    /** The calendar day, yyyy-mm-dd, on the meeting's own clock. */
    day: string;
}

/** One suggestion per day: four weeks and a month often end on the same one, and then the longer rhythm names it. */
export function suggestedDays(startAt: string | null, zone: string, now?: Date): SuggestedDay[] {
    const all = MEETING_RHYTHMS.map((rhythm) => ({
        rhythm,
        day: dayInEventZone(nextMeetingDate(startAt, zone, rhythm, now), zone),
    }));
    return all.filter(
        ({ day }, index) => day !== '' && !all.slice(index + 1).some((later) => later.day === day),
    );
}
