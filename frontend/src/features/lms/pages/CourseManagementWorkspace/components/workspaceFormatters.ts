import { displayLocale } from '@/shared/i18n';
import { __, sprintf } from '@/shared/i18n/wordpress';

export const formatDuration = (seconds: number) => {
    const safe = Math.max(0, Number(seconds || 0));
    const hours = Math.floor(safe / 3600);
    const minutes = Math.round((safe % 3600) / 60);
    return hours
        ? sprintf(
              /* translators: 1: hours, 2: minutes. */
              __('%1$dh %2$dm', 'iarf-network'),
              hours,
              minutes,
          )
        : sprintf(
              /* translators: %d: minutes. */
              __('%dm', 'iarf-network'),
              minutes,
          );
};

// displayLocale(), not the raw page language: WordPress reports en-US,
// which formats dates the American way for every English reader.
export const formatDateTime = (value?: string | null) => {
    if (!value) return '—';
    const date = new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
    return Number.isNaN(date.getTime())
        ? String(value)
        : new Intl.DateTimeFormat(displayLocale(), {
              dateStyle: 'medium',
              timeStyle: 'short',
          }).format(date);
};
