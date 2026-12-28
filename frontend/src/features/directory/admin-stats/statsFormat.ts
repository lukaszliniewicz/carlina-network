import { displayLocale } from '@/shared/i18n/locale';

export const numberLabel = (value: number | undefined): string =>
    new Intl.NumberFormat(displayLocale()).format(value ?? 0);

/** The server writes the site's own time, so it is shown as it stands. */
const siteTime = (value: string) => new Date(value.replace(' ', 'T'));

export const dayLabel = (day: string, options?: Intl.DateTimeFormatOptions): string =>
    new Intl.DateTimeFormat(displayLocale(), options ?? { dateStyle: 'medium' }).format(
        siteTime(day.length > 10 ? day : `${day}T12:00:00`),
    );

export const timeLabel = (value: string): string =>
    new Intl.DateTimeFormat(displayLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(
        siteTime(value),
    );
