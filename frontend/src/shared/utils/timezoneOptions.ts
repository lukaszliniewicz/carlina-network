import { getUserTimezone } from './userTimezone.ts';

/*
 * Time zone choices and labels, built on Intl alone. Kept apart from
 * `timezone.ts` so the time zone picker loads without the date-fns-tz
 * conversion helpers (light views such as the catalogue calendar use it).
 */

export interface TimezoneOption {
    value: string;
    label: string;
    searchText: string;
    isDetected: boolean;
}

const fallbackTimezones = [
    'Africa/Johannesburg',
    'America/Chicago',
    'America/Los_Angeles',
    'America/New_York',
    'America/Sao_Paulo',
    'Asia/Dubai',
    'Asia/Kolkata',
    'Asia/Singapore',
    'Asia/Tokyo',
    'Australia/Sydney',
    'Europe/Berlin',
    'Europe/London',
    'Europe/Warsaw',
    'Pacific/Auckland',
] as const;

const timezoneOptionsCache = new Map<string, readonly TimezoneOption[]>();
const timezoneValidityCache = new Map<string, boolean>();
let supportedTimezonesCache: readonly string[] | null = null;

export const isValidTimezone = (value: string | null | undefined): value is string => {
    if (!value || !value.trim()) return false;
    if (value !== value.trim() || /^[+-]\d{2}(?::?\d{2})?$/.test(value)) return false;
    const cached = timezoneValidityCache.get(value);
    if (cached !== undefined) return cached;
    try {
        new Intl.DateTimeFormat('en', { timeZone: value }).format(0);
        timezoneValidityCache.set(value, true);
        return true;
    } catch {
        timezoneValidityCache.set(value, false);
        return false;
    }
};

export const formatTimezoneLocation = (value: string): string => {
    const parts = value.split('/');
    return (parts[parts.length - 1] || value).replace(/_/g, ' ');
};

export const formatTimezoneOffset = (value: string, referenceDate = new Date()): string => {
    try {
        const offset = new Intl.DateTimeFormat('en', {
            timeZone: value,
            timeZoneName: 'shortOffset',
        })
            .formatToParts(referenceDate)
            .find((part) => part.type === 'timeZoneName')?.value;
        return offset?.replace(/^GMT/, 'UTC') ?? 'UTC';
    } catch {
        return 'UTC';
    }
};

export const formatTimezoneLabel = (value: string, referenceDate = new Date()): string => {
    if (value === 'UTC') return 'UTC';
    return `${formatTimezoneLocation(value)} (${formatTimezoneOffset(value, referenceDate)})`;
};

export const normalizeTimezoneSearch = (value: string): string =>
    value.normalize('NFKD').toLowerCase().replace(/[_/]+/g, ' ').replace(/\s+/g, ' ').trim();

export const buildTimezoneOptions = (
    supportedTimezones: readonly string[],
    detectedTimezone: string,
    currentValue = '',
    referenceDate = new Date(),
): readonly TimezoneOption[] => {
    const orderedValues: string[] = [];
    const seen = new Set<string>();
    const add = (value: string) => {
        if (!value || value !== value.trim()) return;
        const timezone = value;
        if (seen.has(timezone) || !isValidTimezone(timezone)) return;
        seen.add(timezone);
        orderedValues.push(timezone);
    };

    add('UTC');
    add(detectedTimezone);
    add(currentValue);
    [...supportedTimezones]
        .sort((left, right) =>
            formatTimezoneLocation(left).localeCompare(formatTimezoneLocation(right)),
        )
        .forEach(add);

    return orderedValues.map((value) => {
        const label = formatTimezoneLabel(value, referenceDate);
        return {
            value,
            label,
            searchText: normalizeTimezoneSearch(`${label} ${value}`),
            isDetected: value === detectedTimezone,
        };
    });
};

const getSupportedTimezones = (): readonly string[] => {
    if (supportedTimezonesCache) return supportedTimezonesCache;
    const intl = Intl as typeof Intl & { supportedValuesOf?: (key: 'timeZone') => string[] };
    try {
        supportedTimezonesCache = intl.supportedValuesOf?.('timeZone') ?? fallbackTimezones;
    } catch {
        supportedTimezonesCache = fallbackTimezones;
    }
    return supportedTimezonesCache;
};

/**
 * Returns a stable option array containing UTC, the detected browser zone,
 * runtime-supported zones, and a valid persisted value even when the runtime
 * omits that legacy alias from supportedValuesOf().
 */
export const getTimezoneOptions = (currentValue = ''): readonly TimezoneOption[] => {
    const detectedTimezone = getUserTimezone();
    const referenceDate = new Date();
    const offsetHour = referenceDate.toISOString().slice(0, 13);
    const cacheKey = `${detectedTimezone}\u0000${currentValue}\u0000${offsetHour}`;
    const cached = timezoneOptionsCache.get(cacheKey);
    if (cached) return cached;

    const baseKey = `${detectedTimezone}\u0000\u0000${offsetHour}`;
    let base = timezoneOptionsCache.get(baseKey);
    if (!base) {
        base = buildTimezoneOptions(getSupportedTimezones(), detectedTimezone, '', referenceDate);
        timezoneOptionsCache.set(baseKey, base);
    }
    // Changing a selected zone changes ordering, not every zone's label/offset.
    // Preserve valid runtime-omitted aliases without rebuilding the common list.
    let options = base;
    if (currentValue && isValidTimezone(currentValue)) {
        const current =
            base.find((option) => option.value === currentValue) ??
            buildTimezoneOptions([], detectedTimezone, currentValue, referenceDate).find(
                (option) => option.value === currentValue,
            );
        const pinned = base.filter((option) => option.value === 'UTC' || option.isDetected);
        if (current && !pinned.some((option) => option.value === currentValue))
            pinned.push(current);
        const pinnedValues = new Set(pinned.map((option) => option.value));
        options = [...pinned, ...base.filter((option) => !pinnedValues.has(option.value))];
    }
    timezoneOptionsCache.set(cacheKey, options);
    return options;
};

export const filterTimezoneOptions = (
    options: readonly TimezoneOption[],
    query: string,
): readonly TimezoneOption[] => {
    const normalizedQuery = normalizeTimezoneSearch(query);
    if (normalizedQuery === 'utc') {
        return options.filter((option) => option.value === 'UTC' || option.value.endsWith('/UTC'));
    }
    const terms = normalizedQuery.split(' ').filter(Boolean);
    if (terms.length === 0) return options;
    return options.filter((option) => terms.every((term) => option.searchText.includes(term)));
};

// Retained for display-preference selectors that add their own sentinel values.
export const getTimezones = (): string[] => getTimezoneOptions().map((option) => option.value);
