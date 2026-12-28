import type { CourseWorkItem } from '@/api';
import { formatDateTime } from '@/shared/i18n';
import { unitLockSentence } from './unitProgression';

/**
 * Why an activity waits for its unit, in the learner's words; null when its unit is open. The server's own
 * sentence is not used: it is the same for every kind of lock.
 */
export function workLockSentence(item: CourseWorkItem): string | null {
    if (!item.lock) return null;
    return unitLockSentence(
        item.lock.reason === 'date' && item.lock.opens_at
            ? { reason: 'date', opens_at: item.lock.opens_at }
            : { reason: 'order', after_unit_id: item.lock.after_unit_id ?? 0 },
        () => undefined,
        (date) => formatDateTime(date),
    );
}
