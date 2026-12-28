/** UTC transport parsing and timezone-independent date-only arithmetic for both calendar clients. */
export const normalizeUtcDateString = (value: string | null | undefined): string => {
    if (!value) return '';
    const trimmed = value.trim();
    if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) return `${trimmed}T00:00:00Z`;
    const isoLike = trimmed.includes('T') ? trimmed : trimmed.replace(' ', 'T');
    return /(?:z|[+-]\d{2}:?\d{2})$/i.test(isoLike) ? isoLike : `${isoLike}Z`;
};

export const parseUtcDate = (value: string | null | undefined): Date | null => {
    const normalized = normalizeUtcDateString(value);
    if (!normalized) return null;
    const date = new Date(normalized);
    return Number.isNaN(date.getTime()) ? null : date;
};

/** The calendar date of a moment in the reader's own time zone, as YYYY-MM-DD. */
export const localCalendarDate = (date: Date): string =>
    `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

/** Date-only values are calendar dates, so browser timezone and DST must not change the result. */
export const addCalendarDays = (value: string, days: number): string => {
    const date = new Date(`${value}T00:00:00Z`);
    if (Number.isNaN(date.getTime())) return '';
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
};
