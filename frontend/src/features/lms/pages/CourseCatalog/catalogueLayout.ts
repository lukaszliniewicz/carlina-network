import type { Course } from '@/types';

export const isPartnerLearningFragment = (hash: string): boolean =>
    hash === '#partner-learning-heading' || hash === '#partner-learning';

export type CatalogueGroup = 'current' | 'self_paced' | 'past';

/**
 * Placement is independent of completion, access and enrolment. Honour editor overrides.
 * Self-paced courses have their own shelf (P9): open to start now, never "past" by date.
 */
export const courseCatalogueGroup = (course: Course): CatalogueGroup => {
    if (
        course.catalogue_group_override === 'current' ||
        course.catalogue_group_override === 'past'
    ) {
        return course.catalogue_group_override;
    }
    if (course.type === 'self-paced') return 'self_paced';
    return course.catalogue_group === 'current' || course.catalogue_group === 'past'
        ? course.catalogue_group
        : course.is_completed == 1
          ? 'past'
          : 'current';
};

/** Prefer canonical ISO instants; legacy database datetimes are UTC, not browser-local. */
export const sessionTimestamp = (value?: string | null): number | null => {
    if (!value) return null;
    const parts =
        /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?)?$/.exec(
            value,
        );
    if (!parts) return null;
    const calendar = new Date(`${parts[1]}-${parts[2]}-${parts[3]}T00:00:00Z`);
    if (
        calendar.getUTCFullYear() !== Number(parts[1]) ||
        calendar.getUTCMonth() + 1 !== Number(parts[2]) ||
        calendar.getUTCDate() !== Number(parts[3]) ||
        Number(parts[4] || 0) > 23 ||
        Number(parts[5] || 0) > 59 ||
        Number(parts[6] || 0) > 59
    )
        return null;
    const normalized = value.replace(' ', 'T');
    const timestamp = Date.parse(
        parts[4] && !/(?:Z|[+-]\d{2}:\d{2})$/.test(normalized) ? `${normalized}Z` : normalized,
    );
    return Number.isFinite(timestamp) ? timestamp : null;
};

const nextSessionTimestamp = (course: Course, now: number): number => {
    const next =
        sessionTimestamp(course.next_session_time) ?? sessionTimestamp(course.next_session_date);
    if (next !== null && next >= now) return next;
    const first =
        sessionTimestamp(course.first_session_time) ?? sessionTimestamp(course.first_session_date);
    return first !== null && first >= now ? first : Number.POSITIVE_INFINITY;
};

/** Dated offerings first, earliest upcoming session first; ties retain the server's order. */
export const sortRunningCourses = (courses: Course[], now: number): Course[] =>
    courses.slice().sort((a, b) => {
        const first = nextSessionTimestamp(a, now);
        const second = nextSessionTimestamp(b, now);
        return first === second ? 0 : first < second ? -1 : 1;
    });
