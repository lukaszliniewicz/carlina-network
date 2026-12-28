/**
 * The viewer's IANA time zone as the browser reports it, or UTC.
 *
 * Kept apart from `timezone.ts` so light views can format in the viewer's zone
 * without loading the date-fns-tz conversion helpers.
 */
export const getUserTimezone = (): string => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
};
