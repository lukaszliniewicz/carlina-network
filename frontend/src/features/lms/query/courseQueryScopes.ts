import type { QueryFilters } from '@tanstack/query-core';

type QueryScope = Pick<QueryFilters, 'predicate'> & {
    predicate: NonNullable<QueryFilters['predicate']>;
};

function isValidCourseId(courseId: number): boolean {
    return Number.isFinite(courseId) && Number.isInteger(courseId) && courseId > 0;
}

function isIdentifier(value: unknown): value is string | number {
    return typeof value === 'string' || typeof value === 'number';
}

function matchesCourseId(value: unknown, courseId: number): boolean {
    return isIdentifier(value) && String(value) === String(courseId);
}

function dataMatchesCourseId(data: unknown, courseId: number): boolean {
    if (typeof data !== 'object' || data === null || Array.isArray(data)) {
        return false;
    }

    const record = data as Record<string, unknown>;
    return matchesCourseId(record.id, courseId);
}

function noMatches(): QueryScope {
    return { predicate: () => false };
}

export function courseDetailQueryScope(courseId: number, slug?: string): QueryScope {
    if (!isValidCourseId(courseId)) {
        return noMatches();
    }

    const exactSlug = typeof slug === 'string' && slug.length > 0 ? slug : undefined;

    return {
        predicate: (query) => {
            if (query.queryKey[0] !== 'lms-course') {
                return false;
            }

            const keyId = query.queryKey[1];
            const matchesKey =
                matchesCourseId(keyId, courseId) ||
                (exactSlug !== undefined && keyId === exactSlug);

            return matchesKey || dataMatchesCourseId(query.state.data, courseId);
        },
    };
}

export function courseLanguagesQueryScope(courseId: number): QueryScope {
    if (!isValidCourseId(courseId)) {
        return noMatches();
    }

    return {
        predicate: (query) =>
            query.queryKey[0] === 'lms-course-languages' &&
            matchesCourseId(query.queryKey[1], courseId),
    };
}

export function courseTranslationWorkspaceQueryScope(
    courseId: number,
    language?: string,
): QueryScope {
    if (!isValidCourseId(courseId)) {
        return noMatches();
    }

    return {
        predicate: (query) =>
            query.queryKey[0] === 'lms-course-translation-workspace' &&
            matchesCourseId(query.queryKey[1], courseId) &&
            (language === undefined || query.queryKey[2] === language),
    };
}

export function courseLocalizationQueryScope(courseId: number, language?: string): QueryScope {
    if (!isValidCourseId(courseId)) {
        return noMatches();
    }

    return {
        predicate: (query) =>
            query.queryKey[0] === 'lms-course-localizations' &&
            matchesCourseId(query.queryKey[1], courseId) &&
            (language === undefined || query.queryKey[2] === language),
    };
}
