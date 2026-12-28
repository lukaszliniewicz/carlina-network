import type { Course, CourseSyllabusItem } from '@/types';
import { sameSlug } from './permalinks';

export type CourseUnit = CourseSyllabusItem & {
    /** The session a time slot belongs to. */
    parent?: CourseSyllabusItem;
};

/** A session, or a time slot with its session, by the id or slug in an address. */
export const findCourseUnit = (
    course: Pick<Course, 'syllabus'> | null | undefined,
    target: string | number,
): CourseUnit | null => {
    const matches = (item: CourseSyllabusItem) =>
        String(item.id) === String(target) || sameSlug(item.slug, target);
    for (const item of course?.syllabus ?? []) {
        if (matches(item)) return item;
        const slot = item.occurrences?.find(matches);
        if (slot) return { ...slot, parent: item };
    }
    return null;
};
