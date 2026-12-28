import { displayLocale } from '@/shared/i18n/locale';
import { __ } from '@/shared/i18n/wordpress';

const DAY = 86_400_000;

/**
 * When something happened, in words the reader knows at a glance: "5 minutes ago" and "yesterday" within
 * a week, then the day with its month as a word, and the year only when it is another one.
 */
export function momentLabel(value: string | number | Date, now = Date.now()): string {
    const time = new Date(value).getTime();
    if (Number.isNaN(time)) return __('Recently', 'iarf-network');
    const past = now - time;
    if (past >= 0 && past < 7 * DAY) {
        const relative = new Intl.RelativeTimeFormat(displayLocale(), { numeric: 'auto' });
        if (past < 60_000) return relative.format(0, 'second');
        if (past < 3_600_000) return relative.format(-Math.floor(past / 60_000), 'minute');
        if (past < DAY) return relative.format(-Math.floor(past / 3_600_000), 'hour');
        return relative.format(-Math.floor(past / DAY), 'day');
    }
    const sameYear = new Date(time).getFullYear() === new Date(now).getFullYear();
    return new Date(time).toLocaleDateString(displayLocale(), {
        day: 'numeric',
        month: 'long',
        ...(sameYear ? {} : { year: 'numeric' }),
    });
}

/** The full date and time, for a title beside momentLabel(). */
export function fullMoment(value: string | number | Date): string {
    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? ''
        : date.toLocaleString(displayLocale(), { dateStyle: 'long', timeStyle: 'short' });
}
