import { parseUtcDate } from '../../../shared/utils/calendarDates.ts';

/**
 * A time the server stores in UTC without a zone ('Y-m-d H:i:s'), as the viewer's local date and
 * time. Null when the text is not a time, so the caller can show what it has.
 */
export const formatStoredUtcTime = (
    stored: string,
    locale: string,
    options?: Intl.DateTimeFormatOptions,
): string | null => parseUtcDate(stored)?.toLocaleString(locale, options) ?? null;
