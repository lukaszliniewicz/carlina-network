import type { Course } from '@/types';

type CourseTextSource = Pick<Course, 'resolved_language' | 'source_language'>;

const primaryLanguage = (value: string): string =>
    value.trim().toLowerCase().split(/[-_]/)[0] ?? '';

/**
 * The language a course read served its text in: the resolved content language
 * of the read (the field the prefixed catalogue and `?lang` use), or the
 * course's own source language.
 */
export const courseContentLanguage = (course: CourseTextSource): string => {
    const shown = String(course.resolved_language || course.source_language || '').trim();
    return shown.toLowerCase() === 'und' ? '' : shown;
};

/**
 * The `lang` shown course text needs, or `undefined` when it is already in the
 * reader's interface language.
 */
export const courseTextLanguage = (
    course: CourseTextSource,
    interfaceLanguage: string,
): string | undefined => {
    const shown = courseContentLanguage(course);
    return shown !== '' && primaryLanguage(shown) !== primaryLanguage(interfaceLanguage)
        ? shown
        : undefined;
};

/**
 * The `lang` a unit's or a time slot's own text needs: the language the read resolved for it
 * when it gives one (a session can fall back on its own original), else the course's.
 */
export const unitTextLanguage = (
    unit: { resolved_language?: string },
    course: CourseTextSource,
    interfaceLanguage: string,
): string | undefined =>
    courseTextLanguage(
        unit.resolved_language
            ? { resolved_language: unit.resolved_language, source_language: '' }
            : course,
        interfaceLanguage,
    );
