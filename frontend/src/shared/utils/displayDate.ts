/**
 * Moments written out for reading, with the browser's own date formats.
 *
 * Kept apart from `timezone.ts` so that a feed, which shows a decided date or a poll's dates,
 * loads without the date-fns-tz conversion helpers.
 */
import { parseUtcDate } from './calendarDates.ts';
import { __ } from '../i18n/wordpress.ts';
import { displayLocale } from '../i18n/locale.ts';
import { getUserTimezone } from './userTimezone.ts';

export interface DisplayDate {
    full: string;
    time: string;
    zone: string;
}

/**
 * Get displayable date object
 */
export const formatDisplayDate = (
    utcDateString: string | null | undefined,
    targetTimezone: string = getUserTimezone(),
): DisplayDate | null => {
    if (!utcDateString) return null;
    try {
        const date = parseUtcDate(utcDateString);
        if (!date) return null;
        const locale = displayLocale();
        return {
            full: new Intl.DateTimeFormat(locale, {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                timeZone: targetTimezone,
            }).format(date),
            time: new Intl.DateTimeFormat(locale, {
                hour: 'numeric',
                minute: '2-digit',
                timeZone: targetTimezone,
            }).format(date),
            zone: targetTimezone,
        };
    } catch {
        return null;
    }
};

export interface EventDateText {
    day: string;
    month: string;
    time: string;
    dateString: string;
    full: string;
    zone: string;
    label: string;
}

/** A moment in words, in the reader's zone, the event's own, UTC or a chosen one. */
export const eventDateText = (
    utcDateString: string | null | undefined,
    displayPreference: string = 'local',
    eventTimezone: string = 'UTC',
): EventDateText | null => {
    if (!utcDateString) return null;

    let targetZone = getUserTimezone();
    let label = __('Local Time', 'iarf-network');

    if (displayPreference === 'event') {
        targetZone = eventTimezone || 'UTC';
        label = eventTimezone ? eventTimezone.replace(/_/g, ' ') : __('Event Time', 'iarf-network');
    } else if (displayPreference === 'UTC') {
        targetZone = 'UTC';
        label = 'UTC';
    } else if (displayPreference !== 'local') {
        // It's a specific IANA string from the dropdown
        targetZone = displayPreference;
        label = displayPreference.replace(/_/g, ' ');
    }

    try {
        const utcDate = parseUtcDate(utcDateString);
        if (!utcDate) return null;
        const locale = displayLocale();
        const text = (options: Intl.DateTimeFormatOptions) =>
            new Intl.DateTimeFormat(locale, { ...options, timeZone: targetZone }).format(utcDate);
        return {
            day: text({ day: 'numeric' }),
            month: text({ month: 'short' }),
            time: text({ hour: 'numeric', minute: '2-digit' }),
            dateString: text({ day: 'numeric', month: 'long', year: 'numeric' }),
            full: text({
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            }),
            zone: targetZone,
            label: label,
        };
    } catch {
        return null;
    }
};
