import { formatInTimeZone, fromZonedTime } from 'date-fns-tz';
import { getBrowserTimezone, validTimezone, type LocalTimeContent } from './localTimeElement.ts';
import { __, sprintf } from '../i18n/wordpress.ts';

export {
    getBrowserTimezone,
    localTimeFromElement,
    type LocalTimeContent,
} from './localTimeElement.ts';

export type LocalTimeParseResult =
    { ok: true; content: LocalTimeContent } | { ok: false; error: string };

const LOCAL_TIME_PATTERN =
    /^(?:\/time\s+)?(\d{2})-(\d{2})-(\d{4})\s+(\d{2}):(\d{2})(?:\s+(UTC))?$/i;
const LOCAL_TIME_COMMAND_PATTERN =
    /(^|[\s(])\/time\s+(\d{2}-\d{2}-\d{4})\s+(\d{2}:\d{2})(?:\s+(UTC))?(?=$|[\s.,;:!?)])/gi;

const validCalendarDate = (day: number, month: number, year: number): boolean => {
    const candidate = new Date(Date.UTC(year, month - 1, day));
    return (
        candidate.getUTCFullYear() === year &&
        candidate.getUTCMonth() === month - 1 &&
        candidate.getUTCDate() === day
    );
};

export const parseLocalTimeInput = (
    input: string,
    defaultTimezone: string = getBrowserTimezone(),
): LocalTimeParseResult => {
    const match = String(input || '')
        .trim()
        .match(LOCAL_TIME_PATTERN);
    if (!match) {
        return {
            ok: false,
            error: __('Use dd-mm-yyyy hh:mm, with optional UTC at the end.', 'iarf-network'),
        };
    }

    const [, dayValue, monthValue, yearValue, hourValue, minuteValue, utcOverride] = match;
    const day = Number(dayValue);
    const month = Number(monthValue);
    const year = Number(yearValue);
    const hour = Number(hourValue);
    const minute = Number(minuteValue);

    if (year < 1900 || year > 9999 || !validCalendarDate(day, month, year)) {
        return {
            ok: false,
            error: __('Enter a real calendar date between 1900 and 9999.', 'iarf-network'),
        };
    }
    if (hour < 0 || hour > 23 || minute < 0 || minute > 59) {
        return { ok: false, error: __('Enter a time from 00:00 through 23:59.', 'iarf-network') };
    }

    const sourceTimezone = utcOverride ? 'UTC' : defaultTimezone;
    if (!validTimezone(sourceTimezone)) {
        return {
            ok: false,
            error: __(
                'Your browser did not provide a valid time zone. Add UTC to the value.',
                'iarf-network',
            ),
        };
    }

    const sourceLocal = `${dayValue}-${monthValue}-${yearValue} ${hourValue}:${minuteValue}`;
    const localIso = `${yearValue}-${monthValue}-${dayValue}T${hourValue}:${minuteValue}:00`;

    try {
        const instantDate = fromZonedTime(localIso, sourceTimezone);
        if (Number.isNaN(instantDate.getTime())) {
            return {
                ok: false,
                error: __('That date and time could not be interpreted.', 'iarf-network'),
            };
        }

        const roundTrip = formatInTimeZone(instantDate, sourceTimezone, 'dd-MM-yyyy HH:mm');
        if (roundTrip !== sourceLocal) {
            return {
                ok: false,
                error: sprintf(
                    /* translators: %s: an IANA time zone name. */
                    __(
                        'That local time does not exist in %s, usually because the clocks change then.',
                        'iarf-network',
                    ),
                    sourceTimezone,
                ),
            };
        }

        if (sourceTimezone !== 'UTC') {
            const instantMs = instantDate.getTime();
            const occursTwice = Array.from({ length: 361 }, (_, index) => index - 180).some(
                (minuteDelta) =>
                    minuteDelta !== 0 &&
                    formatInTimeZone(
                        new Date(instantMs + minuteDelta * 60_000),
                        sourceTimezone,
                        'dd-MM-yyyy HH:mm',
                    ) === sourceLocal,
            );
            if (occursTwice) {
                return {
                    ok: false,
                    error: sprintf(
                        /* translators: %s: an IANA time zone name. */
                        __(
                            'That local time occurs twice in %s because the clocks change. Convert the intended moment to UTC and add UTC.',
                            'iarf-network',
                        ),
                        sourceTimezone,
                    ),
                };
            }
        }

        return {
            ok: true,
            content: {
                instant: instantDate.toISOString(),
                sourceLocal,
                sourceTimezone,
            },
        };
    } catch {
        return {
            ok: false,
            error: __('That date and time could not be interpreted.', 'iarf-network'),
        };
    }
};

const escapeHtml = (value: string): string =>
    String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');

export const localTimeFallbackLabel = (content: LocalTimeContent): string =>
    `${content.sourceLocal} ${content.sourceTimezone}`;

export const localTimeToHtml = (content: LocalTimeContent): string => {
    const fallback = localTimeFallbackLabel(content);
    return `<time class="iarf-local-time" datetime="${escapeHtml(content.instant)}" data-iarf-source-local="${escapeHtml(content.sourceLocal)}" data-iarf-source-timezone="${escapeHtml(content.sourceTimezone)}" data-iarf-time-version="1" contenteditable="false">${escapeHtml(fallback)}</time>`;
};

export const localTimeToCommand = (
    content: LocalTimeContent,
    currentTimezone: string = getBrowserTimezone(),
): string => {
    if (content.sourceTimezone === 'UTC') {
        return `/time ${content.sourceLocal} UTC`;
    }
    if (content.sourceTimezone === currentTimezone) {
        return `/time ${content.sourceLocal}`;
    }

    try {
        const instant = new Date(content.instant);
        return `/time ${formatInTimeZone(instant, 'UTC', 'dd-MM-yyyy HH:mm')} UTC`;
    } catch {
        return `/time ${content.sourceLocal} UTC`;
    }
};

export const convertLocalTimeCommandsToHtml = (
    input: string,
    defaultTimezone: string = getBrowserTimezone(),
): string =>
    String(input || '').replace(
        LOCAL_TIME_COMMAND_PATTERN,
        (fullMatch, prefix: string, date: string, time: string, utcOverride?: string) => {
            const parsed = parseLocalTimeInput(
                `${date} ${time}${utcOverride ? ' UTC' : ''}`,
                defaultTimezone,
            );
            return parsed.ok ? `${prefix}${localTimeToHtml(parsed.content)}` : fullMatch;
        },
    );
