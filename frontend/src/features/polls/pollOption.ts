import type { SchedulerPollOption } from '@/api';
import { eventDateText } from '@/shared/utils/displayDate';

export const optionValue = (option: SchedulerPollOption): string =>
    typeof option === 'string' ? option : option.value;

/** A proposed date in words, in the reader's time zone when it has a time. */
export function optionLabel(
    option: SchedulerPollOption,
    displayTimezone: string,
    pollTimezone: string,
): string {
    if (typeof option === 'string') return option;
    if (option.start_at) {
        const display = eventDateText(option.start_at, displayTimezone, pollTimezone);
        if (display) return `${display.dateString} ${display.time}`;
    }
    return option.label || option.value;
}
