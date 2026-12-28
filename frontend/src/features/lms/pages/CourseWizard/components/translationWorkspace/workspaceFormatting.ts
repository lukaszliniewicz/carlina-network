import { displayLocale } from '@/shared/i18n/locale';
import { __ } from '@/shared/i18n/wordpress';
import type { CourseContributor } from '@/types';

export const contributorName = (contributor: CourseContributor) =>
    contributor.name || contributor.display_name || '';
export const formatSchedule = (value?: string, timezone?: string) => {
    if (!value) return '';
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) return value;
    try {
        return new Intl.DateTimeFormat(displayLocale(), {
            dateStyle: 'medium',
            timeStyle: 'short',
            ...(timezone ? { timeZone: timezone } : {}),
        }).format(parsed);
    } catch {
        return parsed.toLocaleString(displayLocale());
    }
};

/** Server datetimes are UTC without a zone; read them as UTC, not browser-local. */
export const formatLocalizationDate = (value?: string | null) => {
    if (!value) return '';
    return formatSchedule(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
};

export const deliveryLabel = (level?: string) =>
    level === 'dubbed'
        ? __('Dubbed', 'iarf-network')
        : level === 'subtitled'
          ? __('Subtitled', 'iarf-network')
          : __('Text', 'iarf-network');

/** What a learner of this language receives, as a column header says it. */
export const deliveryDescription = (level?: string) =>
    level === 'dubbed'
        ? __('Translated text + dubbed audio', 'iarf-network')
        : level === 'subtitled'
          ? __('Translated text + subtitles', 'iarf-network')
          : level === 'text'
            ? __('Translated text', 'iarf-network')
            : '';
