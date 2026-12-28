import type { Course, CourseTextEntry } from '../../../../../types/index.ts';

/**
 * The few facts about course texts the course page itself needs: which texts a unit has, which
 * unit a text belongs to and the time a page was opened at. Kept apart from `courseTexts.ts` so
 * the course page's own chunk carries only these; everything else loads with the texts.
 */

type StructureCourse = Pick<Course, 'structure'> | null | undefined;

const pagesOf = (course: StructureCourse): CourseTextEntry[] =>
    Array.isArray(course?.structure?.pages) ? course.structure.pages : [];

/** The unit's texts, in the order the read gives them (the unit's own order). */
export const unitTexts = (
    course: StructureCourse,
    unitId: number | string | null | undefined,
): CourseTextEntry[] => {
    if (unitId === null || unitId === undefined || unitId === '') return [];
    return pagesOf(course).filter((page) => Number(page.syllabus_id) === Number(unitId));
};

/** The text's entry in the course read, or null when the read has no such text. */
export const findTextEntry = (
    course: StructureCourse,
    textId: number | string | null | undefined,
): CourseTextEntry | null =>
    pagesOf(course).find((page) => String(page.id) === String(textId ?? '')) ?? null;

/** A recording time's seconds, as the vocabulary allows them (1 to 6 digits). */
export const parseSeekSeconds = (value: string | null | undefined): number | null =>
    /^[0-9]{1,6}$/.test(String(value ?? '')) ? Number(value) : null;

/** The time a unit's page was opened at (`?t=582`), or null. */
export const seekStartFromSearch = (search: string): number | null =>
    parseSeekSeconds(new URLSearchParams(search).get('t'));
