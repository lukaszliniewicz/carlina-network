import { parseUtcDate } from './calendarDates.ts';
import { format } from 'date-fns';
import { toZonedTime, fromZonedTime } from 'date-fns-tz';
import { eventDateText, type EventDateText } from './displayDate.ts';
import { getUserTimezone } from './userTimezone.ts';

export * from './displayDate.ts';
export * from './timezoneOptions.ts';

// Get user's browser timezone
export { getUserTimezone };

/**
 * Prepares a UTC date string (YYYY-MM-DD HH:mm:ss) from the API
 * for use in <input type="datetime-local" />.
 *
 * Logic: Convert UTC -> Target Timezone -> Strip Offset for Input
 */
export const formatForInput = (
    utcDateString: string | null | undefined,
    targetTimezone: string = getUserTimezone(),
): string => {
    if (!utcDateString) return '';

    try {
        const utcDate = parseUtcDate(utcDateString);
        if (!utcDate) return '';
        const date = toZonedTime(utcDate, targetTimezone);
        return format(date, "yyyy-MM-dd'T'HH:mm");
    } catch {
        return '';
    }
};

/** The day (yyyy-mm-dd) a moment falls on in the event's own zone, which is what an all-day event means. */
export const dayInEventZone = (
    utcDateString: string | null | undefined,
    eventTimezone?: string,
): string => formatForInput(utcDateString, eventTimezone || 'UTC').slice(0, 10);

export interface EventDate extends EventDateText {
    /** The same moment as a date whose own fields read as the clock of the chosen zone. */
    dateObj: Date;
}

/** What `eventDateText()` gives, with the date itself for screens that group or compare by day. */
export const formatEventDate = (...moment: Parameters<typeof eventDateText>): EventDate | null => {
    const text = eventDateText(...moment);
    const date = text && parseUtcDate(moment[0]);
    return text && date ? { ...text, dateObj: toZonedTime(date, text.zone) } : null;
};

/**
 * Converts an input string (YYYY-MM-DDTHH:mm) from a specific timezone to UTC ISO string
 */
export const inputToUTC = (
    dateString: string | null | undefined,
    timezone: string = getUserTimezone(),
): string => {
    if (!dateString) return '';
    try {
        const date = fromZonedTime(dateString, timezone);
        return date.toISOString();
    } catch {
        return '';
    }
};

/** Whether a date and time typed for the given zone lies in the past. An empty field does not. */
export const inputIsPast = (dateString: string | null | undefined, timezone?: string): boolean => {
    const moment = inputToUTC(dateString, timezone);
    return moment !== '' && new Date(moment) < new Date();
};
