import { displayLocale, pageTextDirection } from './locale';

export {
    displayLocale,
    firstDayOfWeek,
    formatDuration,
    formatFileSize,
    formatList,
    formatMinutes,
    formatPercent,
    languageName,
} from './locale';

const settings = (typeof window === 'undefined' ? undefined : window.IARF_Settings) || {};
const documentLanguage = typeof document === 'undefined' ? '' : document.documentElement.lang;

/** The interface language as WordPress reports it. Format with `displayLocale()` instead. */
export const interfaceLocale = String(
    settings.localeContext?.htmlLang ||
        settings.interface_language ||
        settings.locale ||
        documentLanguage ||
        'en',
).replace(/_/g, '-');

export const contentLocale = String(
    settings.content_language || settings.locale || documentLanguage || 'en',
).replace(/_/g, '-');

/** Shown in the reader's time zone unless `timeZone` names another, such as the site's. */
export const formatDateTime = (
    value: Date | string | number,
    options: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' },
): string => {
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(displayLocale(), options).format(date);
};

export const formatNumber = (value: number, options?: Intl.NumberFormatOptions): string =>
    new Intl.NumberFormat(displayLocale(), options).format(value);

export const textDirection = pageTextDirection();
