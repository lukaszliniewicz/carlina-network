import { AUDIENCE_ALL, type AudienceSplit, type AudienceVideo } from '@/api/lms/audience';
import { __ } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';

// Counted by the site's calendar, so the parts of the date are shown as they are.
const dateOf = (value: string) => new Date(`${value}T12:00:00Z`);
const format = (value: string, options: Intl.DateTimeFormatOptions) =>
    new Intl.DateTimeFormat(displayLocale(), { ...options, timeZone: 'UTC' }).format(dateOf(value));

/** "December 2026", or what the whole time is called. */
export const periodLabel = (period: string): string =>
    period === AUDIENCE_ALL
        ? __('Since counting began', 'iarf-network')
        : format(`${period}-01`, { month: 'long', year: 'numeric' });

export const dayLabel = (day: string): string => format(day, { dateStyle: 'long' });

/** A row of the trend: a day, or in the view of the whole time a month. */
export const trendLabels = (date: string): { label: string; shortLabel: string } =>
    date.length > 7
        ? { label: dayLabel(date), shortLabel: format(date, { day: 'numeric', month: 'short' }) }
        : {
              label: periodLabel(date),
              shortLabel: format(`${date}-01`, { month: 'short', year: '2-digit' }),
          };

export const countLabel = (count: number): string =>
    new Intl.NumberFormat(displayLocale()).format(count);

export const bothOf = ({ member, visitor }: AudienceSplit): number => member + visitor;

/** The share of plays that got to each point of a recording, from 0 to 1. */
export const retention = (video: AudienceVideo): Array<{ at: number; share: number }> => {
    const plays = bothOf(video.plays);
    const share = (count: number) => (plays > 0 ? Math.min(1, count / plays) : 0);
    return [
        { at: 0, share: plays > 0 ? 1 : 0 },
        { at: 0.25, share: share(video.reached['25']) },
        { at: 0.5, share: share(video.reached['50']) },
        { at: 0.75, share: share(video.reached['75']) },
        { at: 0.9, share: share(video.reached.finished) },
    ];
};
