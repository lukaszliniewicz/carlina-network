import type { CalendarEvent } from '@/api';
import { __ } from '@/shared/i18n/wordpress';
import { formatEventDate, type EventDate } from '@/shared/utils/timezone';

/** When an event starts, in the zone the reader chose. An all-day event keeps its own day and has no time. */
export const eventDate = (
    event: Pick<CalendarEvent, 'start_date' | 'event_timezone' | 'all_day'>,
    displayTimezone: string,
): EventDate | null => {
    if (!event.all_day) {
        return formatEventDate(event.start_date, displayTimezone, event.event_timezone);
    }
    const date = formatEventDate(event.start_date, 'event', event.event_timezone);
    return (
        date && { ...date, time: __('All day', 'iarf-network'), label: '', full: date.dateString }
    );
};
