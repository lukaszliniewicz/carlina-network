import type { Course, CourseSyllabusItem } from '@/types';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { syllabusUnitSchedule, unitMeetsLive } from '../../utils/liveMeetings';

/** How many of the course's units meet live (rule 3), and how many it has. */
export const courseLiveUnits = (course: Course) => {
    const units = course.syllabus ?? [];
    return {
        live: units.filter((unit) => unitMeetsLive(syllabusUnitSchedule(unit), course)).length,
        total: units.length,
    };
};

/**
 * "Session 2 of 4" when every unit of the course meets live, "Lesson 2 of 4" when none does,
 * and "Part 2 of 4" when it has both (rule 3); nothing for a course of one unit.
 */
export function unitPosition(course: Course, unit: CourseSyllabusItem): string {
    const units = course.syllabus ?? [];
    const index = units.findIndex((candidate) => Number(candidate.id) === Number(unit.id));
    if (index < 0 || units.length < 2) return '';
    const { live } = courseLiveUnits(course);
    if (live === units.length)
        return sprintf(
            /* translators: 1: the session's number in the course, 2: how many sessions the course has. */
            __('Session %1$d of %2$d', 'iarf-network'),
            index + 1,
            units.length,
        );
    if (live === 0)
        return sprintf(
            /* translators: 1: the lesson's number in the course, 2: how many lessons the course has. */
            __('Lesson %1$d of %2$d', 'iarf-network'),
            index + 1,
            units.length,
        );
    return sprintf(
        /* translators: 1: the unit's number in a course that has both live sessions and lessons to work through alone, 2: how many units the course has. */
        __('Part %1$d of %2$d', 'iarf-network'),
        index + 1,
        units.length,
    );
}
