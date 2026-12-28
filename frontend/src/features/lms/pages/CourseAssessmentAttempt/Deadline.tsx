import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { formatDuration } from '@/shared/i18n/locale';

/** The time left in the attempt, counted on the server's clock by the page. Nothing is shown without a limit. */
export function Deadline({ remainingMs }: { remainingMs: number | null }) {
    if (remainingMs === null) return null;
    const remaining = Math.max(0, remainingMs);
    const hours = Math.floor(remaining / 3_600_000);
    const minutes = Math.floor((remaining % 3_600_000) / 60_000);
    const seconds = Math.floor((remaining % 60_000) / 1000);
    return (
        <span
            className={`inline-flex items-center gap-1 rounded-full px-3 py-1 text-xs font-bold ${remaining ? 'bg-amber-50 text-amber-900' : 'bg-red-50 text-red-700'}`}
        >
            <Icon name="clock" />{' '}
            {remaining
                ? sprintf(
                      /* translators: %s: the time left, for example "1h 5m 30s". */
                      __('%s remaining', 'iarf-network'),
                      formatDuration({ hours, minutes, seconds }),
                  )
                : __('Time ended', 'iarf-network')}
        </span>
    );
}
