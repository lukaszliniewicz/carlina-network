import type { CourseSyllabusItem } from '@/types';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { slotName } from '../../utils/liveMeetings';

/**
 * A time slot's name where only the name is shown (the contents, the recording's switch): its
 * own words, or "Time 2" when it has none, so two times without names can be told apart. Where
 * the time is shown beside it, `slotName` is enough.
 */
export function timeLabel(unit: CourseSyllabusItem, slot: CourseSyllabusItem): string {
    const name = slotName({ unit, slot });
    if (name.toLocaleLowerCase() !== unit.title.trim().toLocaleLowerCase()) return name;
    const at = (unit.occurrences ?? []).findIndex((row) => String(row.id) === String(slot.id));
    return at < 0
        ? name
        : sprintf(
              /* translators: %d: the number of one of the times a session is held, from 1. */
              __('Time %d', 'iarf-network'),
              at + 1,
          );
}
