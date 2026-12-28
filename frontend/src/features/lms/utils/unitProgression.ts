import type { Course, CourseSyllabusItem, CourseTextEntry } from '../../../types/index.ts';
import { __, sprintf } from '../../../shared/i18n/wordpress.ts';

/**
 * Self-paced progression (lessons plan P10). The server decides every lock, for learners only,
 * and strips a locked unit's content; the client only words what it is told.
 */
export type UnitsOpen = 'all' | 'in_order' | 'dated';

export type UnitLock =
    { reason: 'date'; opens_at: string } | { reason: 'order'; after_unit_id: number };

export interface CourseProgression {
    /** The mode in effect: always "all" outside self-paced courses. */
    units_open: UnitsOpen;
    /** The first open unit not yet complete; null when every unit is complete. */
    next_unit_id: number | null;
    completed_units: number;
    total_units: number;
}

export const UNITS_OPEN_VALUES: readonly UnitsOpen[] = ['all', 'in_order', 'dated'];

export const normalizeUnitsOpen = (value: unknown): UnitsOpen =>
    value === 'in_order' || value === 'dated' ? value : 'all';

/** A time slot follows its unit, so a slot without a lock of its own reads its parent's. */
export const unitLock = (
    unit: Pick<CourseSyllabusItem, 'lock'> | undefined,
    parent?: Pick<CourseSyllabusItem, 'lock'>,
): UnitLock | null => unit?.lock ?? parent?.lock ?? null;

/** Reading minutes of each unit's texts, summed. */
export const readingMinutesByUnit = (
    pages: readonly Pick<CourseTextEntry, 'syllabus_id' | 'reading_minutes'>[] | undefined,
): Map<number, number> => {
    const minutes = new Map<number, number>();
    for (const page of pages ?? []) {
        const id = Number(page.syllabus_id);
        const value = Number(page.reading_minutes) || 0;
        if (value > 0) minutes.set(id, (minutes.get(id) ?? 0) + value);
    }
    return minutes;
};

/** The few words beside a locked unit in the outline. */
export const unitLockShort = (lock: UnitLock, formatDate: (date: string) => string): string =>
    lock.reason === 'date'
        ? sprintf(
              /* translators: %s: the date a lesson opens, e.g. "12 Jan". */
              __('Opens %s', 'iarf-network'),
              formatDate(lock.opens_at),
          )
        : __('Opens after the one before', 'iarf-network');

/** The sentence on a locked unit's own page. */
export const unitLockSentence = (
    lock: UnitLock,
    titleOf: (unitId: number) => string | undefined,
    formatDate: (date: string) => string,
): string => {
    if (lock.reason === 'date')
        return sprintf(
            /* translators: %s: the date and time a lesson opens. */
            __('This lesson opens on %s.', 'iarf-network'),
            formatDate(lock.opens_at),
        );
    const title = titleOf(lock.after_unit_id);
    return title
        ? sprintf(
              /* translators: %s: the title of the lesson to finish first. */
              __('This lesson opens when you finish “%s”.', 'iarf-network'),
              title,
          )
        : __('This lesson opens when you finish the lessons before it.', 'iarf-network');
};

export type ProgressStep = 'start' | 'continue' | 'again';

/**
 * What the learner's main button says: Start before anything is complete, Continue with the
 * next unit, and "Go through it again" once all of them are. Nothing while every unit still to
 * do is closed (a dated course between releases).
 */
export const progressStep = (progression: CourseProgression | undefined): ProgressStep | null => {
    if (!progression || progression.total_units < 1) return null;
    if (progression.completed_units >= progression.total_units) return 'again';
    if (progression.next_unit_id === null) return null;
    return progression.completed_units > 0 ? 'continue' : 'start';
};

/**
 * The unit the main button opens: the next one, or the first when all are complete. While every
 * unit still to do is closed, the first closed one, whose page says when it opens.
 */
export const progressTarget = (
    course: Pick<Course, 'syllabus' | 'progression'>,
): CourseSyllabusItem | undefined => {
    const units = (course.syllabus ?? []).filter((unit) => !Number(unit.parent_id));
    const progression = course.progression;
    const next = progression?.next_unit_id;
    if (next) return units.find((unit) => Number(unit.id) === Number(next));
    if (progression && progression.completed_units < progression.total_units)
        return units.find((unit) => unit.lock) ?? units[0];
    return units[0];
};
