import type { Course } from '@/types';

type CourseReference = Pick<Course, 'id'> & Partial<Pick<Course, 'slug'>>;
type SessionReference = string | number | { id?: string | number; slug?: string };

const root = () => window.IARF_Settings?.app_root || '/network';
/**
 * Encode a stored slug as one path segment. WordPress stores non-Latin slugs
 * already percent-encoded, so decode first to avoid `%25e6...` URLs. ASCII
 * slugs are unchanged.
 */
export const pathSegment = (value: string | number): string => {
    const text = String(value);
    try {
        return encodeURIComponent(decodeURIComponent(text));
    } catch {
        return encodeURIComponent(text);
    }
};
const segment = pathSegment;

const slugKey = (value: string | number): string => {
    const text = String(value);
    try {
        return decodeURIComponent(text).toLowerCase();
    } catch {
        return text.toLowerCase();
    }
};

/**
 * Compare a stored slug with a route parameter. The router decodes path
 * segments (`自由宗教`) while WordPress may store the same slug percent-encoded
 * (`%e8%87%aa...`), so compare decoded forms. Empty values never match.
 */
export const sameSlug = (
    stored: string | number | null | undefined,
    candidate: string | number | null | undefined,
): boolean => {
    if (stored === null || stored === undefined || stored === '') return false;
    if (candidate === null || candidate === undefined || candidate === '') return false;
    return slugKey(stored) === slugKey(candidate);
};

export const courseKey = (course: CourseReference | string | number): string | number => {
    if (typeof course === 'object') return course.slug || course.id;
    return course;
};

export const coursePath = (
    course: CourseReference | string | number,
    tab: string = '',
    session?: SessionReference,
): string => {
    let path = `${root()}/courses/${segment(courseKey(course))}`;
    const normalizedTab = tab === 'about' ? '' : tab;
    if (normalizedTab) path += `/${segment(normalizedTab)}`;

    if (session !== undefined && session !== null && session !== '') {
        let sessionKey: string | number = session as string | number;
        if (typeof session === 'object') sessionKey = session.slug || session.id || '';
        if (sessionKey === 'globals') sessionKey = 'materials';
        if (sessionKey !== '') path += `/${segment(sessionKey)}`;
    }

    return `${path}/`;
};

export const courseSessionPath = (
    course: CourseReference | string | number,
    session: SessionReference,
): string => coursePath(course, 'content', session);

/** A text's permanent address: `/courses/{course}/content/{unit}/text/{id}/` (lessons plan 6.3). */
export const courseTextPath = (
    course: CourseReference | string | number,
    unit: SessionReference,
    textId: string | number,
): string => `${courseSessionPath(course, unit)}text/${segment(textId)}/`;

/** Every course. */
export const coursesPath = (): string => `${root().replace(/\/+$/, '')}/courses`;

export const courseManagementPath = (
    course: CourseReference | string | number,
    module: string = 'overview',
): string => coursePath(course, 'manage', module);
