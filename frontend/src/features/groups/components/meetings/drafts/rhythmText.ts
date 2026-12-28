import { _x } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import type { MeetingRhythm } from './nextMeetingDates';

export const rhythmLabels = (): Record<MeetingRhythm, string> => ({
    weekly: _x('weekly', 'how often a meeting repeats', 'iarf-network'),
    fortnightly: _x('every two weeks', 'how often a meeting repeats', 'iarf-network'),
    four_weeks: _x('every four weeks', 'how often a meeting repeats', 'iarf-network'),
    monthly: _x('monthly, same weekday', 'how often a meeting repeats', 'iarf-network'),
});

/** A calendar day has no zone of its own, so it is written out in UTC, where its noon is. */
export const dayText = (day: string, options: Intl.DateTimeFormatOptions) =>
    new Intl.DateTimeFormat(displayLocale(), { ...options, timeZone: 'UTC' }).format(
        new Date(`${day}T12:00:00Z`),
    );
