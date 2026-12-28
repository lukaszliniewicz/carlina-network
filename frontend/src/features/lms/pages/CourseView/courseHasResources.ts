import type { Course } from '@/types';

/** Whether the course, a session or a time slot has files or links to list. */
export const courseHasResources = (
    course: Pick<Course, 'course_materials' | 'syllabus'> | null | undefined,
): boolean =>
    Boolean(
        course &&
        ((course.course_materials ?? []).length > 0 ||
            (course.syllabus ?? []).some(
                (session) =>
                    (session.attachments ?? []).length > 0 ||
                    (session.occurrences ?? []).some(
                        (occurrence) => (occurrence.attachments ?? []).length > 0,
                    ),
            )),
    );
