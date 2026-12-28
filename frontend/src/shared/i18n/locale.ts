/**
 * Locale for dates, numbers, lists and language names.
 *
 * The interface language decides the language. The browser decides the region when it uses the
 * same language, so an English interface shows British or American conventions to match the
 * reader. WordPress reports en-US when no site language is set, so English without a matching
 * browser region uses en-GB.
 *
 * Nothing here reads `window` at import time, so modules that unit tests import can use it.
 */

const tag = (value: unknown): string =>
    String(value || '')
        .trim()
        .replace(/_/g, '-');

function canonical(value: string): string | null {
    if (!value) return null;
    try {
        return Intl.getCanonicalLocales(value)[0] ?? null;
    } catch {
        return null;
    }
}

function interfaceTag(): string {
    const settings = typeof window === 'undefined' ? undefined : window.IARF_Settings;
    const documentLanguage = typeof document === 'undefined' ? '' : document.documentElement.lang;
    return tag(
        settings?.localeContext?.htmlLang ||
            settings?.interface_language ||
            settings?.locale ||
            documentLanguage,
    );
}

function browserTags(): string[] {
    if (typeof navigator === 'undefined') return [];
    const languages = navigator.languages?.length ? navigator.languages : [navigator.language];
    return languages.map(tag).filter(Boolean);
}

/** Same language in the same script: pt-PT can stand in for pt-BR, zh-TW cannot for zh-CN. */
function sameLanguageAndScript(a: string, b: string): boolean {
    try {
        const first = new Intl.Locale(a).maximize();
        const second = new Intl.Locale(b).maximize();
        return first.language === second.language && first.script === second.script;
    } catch {
        return false;
    }
}

/** The BCP 47 tag to format dates, numbers, lists and language names with. */
export function displayLocale(): string {
    const ui = canonical(interfaceTag()) ?? 'en';
    const regional = browserTags()
        .map(canonical)
        .find(
            (value): value is string =>
                value !== null && value.includes('-') && sameLanguageAndScript(value, ui),
        );
    if (regional) return regional;
    if (ui === 'en' || ui === 'en-US') return 'en-GB';
    return ui;
}

/** "A, B and C" in the display language. */
export function formatList(
    items: string[],
    type: 'conjunction' | 'disjunction' = 'conjunction',
): string {
    try {
        return new Intl.ListFormat(displayLocale(), { style: 'long', type }).format(items);
    } catch {
        return items.join(', ');
    }
}

const KIB = 1024;
const MIB = KIB * 1024;
const GIB = MIB * 1024;

/**
 * A file size with binary thresholds: "512 bytes", "12 kB", "1.5 MB", "2.1 GB". Bytes are
 * spelt out because the short form is "512 byte" in English.
 */
export function formatFileSize(bytes: number): string {
    const locale = displayLocale();
    const unit = (value: number, name: string, fractionDigits: number) =>
        new Intl.NumberFormat(locale, {
            style: 'unit',
            unit: name,
            unitDisplay: name === 'byte' ? 'long' : 'short',
            minimumFractionDigits: fractionDigits,
            maximumFractionDigits: fractionDigits,
        }).format(value);
    if (bytes < KIB) return unit(bytes, 'byte', 0);
    if (bytes < MIB) return unit(Math.round(bytes / KIB), 'kilobyte', 0);
    if (bytes < GIB) return unit(bytes / MIB, 'megabyte', 1);
    return unit(bytes / GIB, 'gigabyte', 1);
}

/**
 * A compact duration such as "1h 20m". Zero parts are left out, as Intl.DurationFormat does;
 * when every part is zero the smallest one is shown ("0m").
 */
export function formatDuration(parts: { hours?: number; minutes?: number; seconds?: number }) {
    const locale = displayLocale();
    const given = (
        [
            [parts.hours, 'hour'],
            [parts.minutes, 'minute'],
            [parts.seconds, 'second'],
        ] as Array<[number | undefined, string]>
    ).filter((entry): entry is [number, string] => entry[0] !== undefined);
    const nonZero = given.filter(([value]) => value !== 0);
    const shown = nonZero.length ? nonZero : given.slice(-1);
    const formatted = shown.map(([value, unit]) =>
        new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'narrow' }).format(value),
    );
    try {
        return new Intl.ListFormat(locale, { style: 'narrow', type: 'unit' }).format(formatted);
    } catch {
        return formatted.join(' ');
    }
}

/** A number of minutes as hours and minutes: 90 becomes "1h 30m", 0 becomes "0m". */
export function formatMinutes(totalMinutes: number): string {
    const minutes = Math.max(0, Math.round(Number(totalMinutes) || 0));
    return formatDuration({ hours: Math.floor(minutes / 60), minutes: minutes % 60 });
}

/** The name of a language in the display language, or the fallback (the code by default). */
export function languageName(code: string, fallback = code): string {
    try {
        return new Intl.DisplayNames([displayLocale()], { type: 'language' }).of(code) || fallback;
    } catch {
        return fallback;
    }
}

/** A language's writing direction, for text in a language other than the interface's. */
export function languageDirection(code: string): 'rtl' | 'ltr' {
    try {
        const locale = new Intl.Locale(code) as Intl.Locale & {
            getTextInfo?: () => { direction?: string };
            textInfo?: { direction?: string };
        };
        const direction = (locale.getTextInfo?.() ?? locale.textInfo)?.direction;
        if (direction) return direction === 'rtl' ? 'rtl' : 'ltr';
    } catch {
        // An unknown tag: fall through to the short list.
    }
    return ['ar', 'he', 'fa', 'ur', 'yi', 'ps', 'sd', 'ug', 'dv', 'ckb'].includes(
        code.toLowerCase().split('-')[0],
    )
        ? 'rtl'
        : 'ltr';
}

/** A percentage from a value between 0 and 100: "45%" in English, "45 %" in French. */
export function formatPercent(percent: number, maximumFractionDigits = 0): string {
    return new Intl.NumberFormat(displayLocale(), {
        style: 'percent',
        maximumFractionDigits,
    }).format(percent / 100);
}

type WeekInfo = { firstDay: number };
type LocaleWithWeekInfo = Intl.Locale & { getWeekInfo?: () => WeekInfo; weekInfo?: WeekInfo };

/** Regions that start the week on Sunday, for browsers without Intl week data. */
const SUNDAY_REGIONS = new Set(['US', 'CA', 'MX', 'BR', 'JP', 'KR', 'TW', 'PH', 'IL']);

/** The first day of the week for the display locale: 0 for Sunday, 1 for Monday. */
export function firstDayOfWeek(): number {
    try {
        const locale = new Intl.Locale(displayLocale()) as LocaleWithWeekInfo;
        const info = locale.getWeekInfo?.() ?? locale.weekInfo;
        if (info && Number.isInteger(info.firstDay)) return info.firstDay % 7;
        return SUNDAY_REGIONS.has(locale.maximize().region ?? '') ? 0 : 1;
    } catch {
        return 1;
    }
}

/** The page's text direction, from the settings the app reads; left to right when none is set. */
export function pageTextDirection(): 'rtl' | 'ltr' {
    const settings = typeof window === 'undefined' ? undefined : window.IARF_Settings;
    return String(settings?.text_direction || 'ltr') === 'rtl' ? 'rtl' : 'ltr';
}
