import { displayLocale } from '../../../shared/i18n/locale.ts';
import { parseUtcDate } from '../../../shared/utils/calendarDates.ts';

const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const MONTH_ONLY = /^\d{4}-\d{2}$/;

const pad = (value: number) => String(value).padStart(2, '0');

/** Today as a calendar date in the reader's own timezone: the day a follow-up falls due. */
export function todayIso(now: Date = new Date()): string {
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

export type FollowUpState = 'none' | 'due' | 'upcoming';

/** A follow-up is due on its day and every day after it. */
export function classifyFollowUp(date: string | null | undefined, today: string): FollowUpState {
    if (!date || !DATE_ONLY.test(date)) return 'none';
    return date <= today ? 'due' : 'upcoming';
}

/** Calendar dates never move with the reader's timezone, so they are formatted as UTC days. */
export function formatCalendarDate(
    value: string | null | undefined,
    style: 'long' | 'medium' | 'short' = 'medium',
): string {
    if (!value) return '';
    const day = value.slice(0, 10);
    if (DATE_ONLY.test(value)) {
        const date = new Date(`${day}T00:00:00Z`);
        if (Number.isNaN(date.getTime())) return value;
        const options: Intl.DateTimeFormatOptions =
            style === 'short'
                ? { day: 'numeric', month: 'short', timeZone: 'UTC' }
                : { dateStyle: style, timeZone: 'UTC' };
        return new Intl.DateTimeFormat(displayLocale(), options).format(date);
    }
    const moment = parseUtcDate(value);
    if (!moment) return value;
    const options: Intl.DateTimeFormatOptions =
        style === 'short' ? { day: 'numeric', month: 'short' } : { dateStyle: style };
    return new Intl.DateTimeFormat(displayLocale(), options).format(moment);
}

/** "November 2026" from a stored "2026-11". */
export function formatMonth(value: string | null | undefined): string {
    if (!value || !MONTH_ONLY.test(value)) return value || '';
    const date = new Date(`${value}-01T00:00:00Z`);
    if (Number.isNaN(date.getTime())) return value;
    return new Intl.DateTimeFormat(displayLocale(), {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(date);
}

/** A moment (stored in UTC) as a date and time in the reader's own timezone. */
export function formatLocalDateTime(value: string | null | undefined): string {
    if (!value) return '';
    const moment = parseUtcDate(value);
    if (!moment) return value;
    return new Intl.DateTimeFormat(displayLocale(), {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(moment);
}

/** Whether a moment (stored in UTC) has passed. */
export function isPast(value: string | null | undefined, now: Date = new Date()): boolean {
    const moment = parseUtcDate(value);
    return !!moment && moment.getTime() <= now.getTime();
}
