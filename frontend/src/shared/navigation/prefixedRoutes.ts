/**
 * Language-prefixed LMS routes (`/<language>/network/courses/...`).
 *
 * The server serves the catalogue and a course's learner pages under a
 * launched language prefix; the router works on the same paths without it
 * (its basename is the prefix). These helpers are pure so they can be tested
 * without a browser, apart from the small registry of course equivalents.
 *
 * The learner tab list mirrors `iarf_network_prefixed_learner_tabs()` in
 * inc/course-equivalents.php, and the members-only segments mirror
 * `iarf_network_member_course_segments()` and
 * `iarf_network_member_language_segments()`: the server sends members-only
 * paths to the bare path and anything else below a course to a 404.
 */

export const PREFIXED_LEARNER_TABS: readonly string[] = [
    'about',
    'content',
    'resources',
    'contributors',
    'discussion',
    'notifications',
    'progress',
];

/** Members-only segments below a course. */
export const PREFIXED_MEMBER_SEGMENTS: readonly string[] = ['edit', 'manage', 'work', 'students'];

/**
 * A course text's own page below a session, `content/{unit}/text/{id}`: the id is a positive
 * decimal of at most 19 digits, as `iarf_network_prefixed_course_path_kind()` accepts it.
 */
const TEXT_ID = /^[1-9][0-9]{0,18}$/;

/** Members-only segments that a prefixed page of the same course opens with `?lang`. */
export const PREFIXED_MEMBER_LANGUAGE_SEGMENTS: readonly string[] = ['work', 'students'];

export type PrefixedRoute =
    | { kind: 'catalogue' }
    | { kind: 'learner'; course: string }
    | { kind: 'members'; course: string; segment: string }
    | { kind: 'other' };

export type PrefixedNavigation = { kind: 'stay' } | { kind: 'document'; href: string };

export type RoutePrefixSettings = {
    content_language?: string | null;
    public_content_languages?: string[] | null;
    prefixed_catalogue?: boolean | null;
};

export type CourseEquivalentRecord = {
    id?: string | number | null;
    slug?: string | null;
    equivalents?: unknown;
};

const appRootPath = (appRoot?: string | null) =>
    `/${String(appRoot || '/network').replace(/^\/+|\/+$/g, '')}`;

const decodeSegment = (segment: string) => {
    try {
        return decodeURIComponent(segment);
    } catch {
        return segment;
    }
};

const primaryLanguage = (language: string) => language.trim().toLowerCase().split(/[-_]/)[0];

/**
 * One key per course, whatever a path or a record calls it: stored slugs
 * may be percent-encoded in either case (`%e6` or `%E6`), so they are decoded
 * and lowercased.
 */
export const courseRouteKey = (identifier: string | number): string =>
    decodeSegment(String(identifier)).trim().toLowerCase();

/** A path without this page's language prefix (unchanged on a bare page). */
export const stripRoutePrefix = (pathname: string, language: string): string => {
    if (!language) return pathname;
    if (pathname === `/${language}`) return '/';
    return pathname.startsWith(`/${language}/`) ? pathname.slice(language.length + 1) : pathname;
};

/** A path with `lang` set in its query, keeping the rest of the query and the hash. */
const withLanguageQuery = (path: string, language: string): string => {
    const hashAt = path.indexOf('#');
    const hash = hashAt >= 0 ? path.slice(hashAt) : '';
    const beforeHash = hashAt >= 0 ? path.slice(0, hashAt) : path;
    const queryAt = beforeHash.indexOf('?');
    const params = new URLSearchParams(queryAt >= 0 ? beforeHash.slice(queryAt + 1) : '');
    params.set('lang', language);
    return `${queryAt >= 0 ? beforeHash.slice(0, queryAt) : beforeHash}?${params.toString()}${hash}`;
};

/** A query string without `lang`: under a prefix the path carries the language. */
export const searchWithoutLanguage = (search: string): string => {
    const params = new URLSearchParams(search);
    params.delete('lang');
    const query = params.toString();
    return query ? `?${query}` : '';
};

/**
 * The prefix language of this page, or '' for a bare page.
 *
 * The server sets `content_language` only on a request it accepted under a
 * launched prefix; the address must still carry that prefix for the router's
 * basename to match it.
 */
export const resolveRoutePrefix = (
    settings: RoutePrefixSettings | null | undefined,
    pathname: string,
): string => {
    const language = String(settings?.content_language ?? '').trim();
    if (!/^[a-z]{2,3}$/.test(language)) return '';
    const launched = Array.isArray(settings?.public_content_languages)
        ? settings.public_content_languages
        : [];
    if (!launched.includes(language)) return '';
    return pathname === `/${language}` || pathname.startsWith(`/${language}/`) ? language : '';
};

/** What a basename-relative path names, as far as language prefixes go. */
export const classifyPrefixedRoute = (pathname: string, appRoot: string): PrefixedRoute => {
    const courses = `${appRootPath(appRoot)}/courses`;
    const path = pathname.split(/[?#]/, 1)[0].replace(/\/+$/, '');
    if (path === courses) return { kind: 'catalogue' };
    if (!path.startsWith(`${courses}/`)) return { kind: 'other' };
    const [identifier, tab, session, ...extra] = path.slice(courses.length + 1).split('/');
    if (!identifier || identifier === 'create') return { kind: 'other' };
    const course = courseRouteKey(identifier);
    if (tab !== undefined && PREFIXED_MEMBER_SEGMENTS.includes(tab)) {
        return { kind: 'members', course, segment: tab };
    }
    const learner = { kind: 'learner' as const, course };
    if (extra.length > 0) {
        const [segment, text, ...beyond] = extra;
        return tab === 'content' &&
            session !== '' &&
            segment === 'text' &&
            TEXT_ID.test(text ?? '') &&
            beyond.length === 0
            ? learner
            : { kind: 'other' };
    }
    if (tab === undefined) return learner;
    if (session === undefined)
        return PREFIXED_LEARNER_TABS.includes(tab) ? learner : { kind: 'other' };
    return tab === 'content' && session !== '' ? learner : { kind: 'other' };
};

/**
 * The document href for a basename-relative path under a prefix.
 *
 * The catalogue keeps the prefix when the server says this prefix has one
 * (`prefixedCatalogue`), and a course's learner pages when the course is
 * known to be served there. The current course's work and students
 * pages are bare but keep the language as `?lang`. Everything else is the
 * bare path.
 */
export const prefixedRouteHref = ({
    path,
    language,
    appRoot,
    courseLanguages,
    prefixedCatalogue,
    currentCourse = '',
}: {
    path: string;
    language: string;
    appRoot: string;
    courseLanguages: (course: string) => readonly string[] | undefined;
    prefixedCatalogue: boolean;
    currentCourse?: string;
}): string => {
    if (!language || !path.startsWith('/') || path.startsWith('//')) return path;
    const route = classifyPrefixedRoute(path, appRoot);
    if (route.kind === 'catalogue') return prefixedCatalogue ? `/${language}${path}` : path;
    if (route.kind === 'learner') {
        return courseLanguages(route.course)?.includes(language) ? `/${language}${path}` : path;
    }
    if (
        route.kind === 'members' &&
        route.course === currentCourse &&
        PREFIXED_MEMBER_LANGUAGE_SEGMENTS.includes(route.segment)
    ) {
        return withLanguageQuery(path, language);
    }
    return path;
};

/**
 * Whether a move on a prefixed page routes in the app: only between one
 * course's learner pages. Every other link is a document link, so the
 * browser leaves at once instead of loading another view's code first.
 */
export const staysInPrefixedApp = (
    currentPathname: string,
    targetPathname: string,
    appRoot: string,
): boolean => {
    const target = classifyPrefixedRoute(targetPathname, appRoot);
    if (target.kind !== 'learner') return false;
    const current = classifyPrefixedRoute(currentPathname, appRoot);
    return current.kind === 'learner' && current.course === target.course;
};

/**
 * What a router location change does on a language-prefixed page.
 *
 * Moving within one course's learner pages stays in the app. The catalogue,
 * another course and anything else load their own document, because the
 * server owns each page's language, metadata and language control: the
 * catalogue keeps the prefix when this prefix has one, another course when it
 * is known to have that equivalent, the same course's work and students pages
 * open bare with `?lang`, and everything else opens the bare page without
 * `lang`. A change that keeps the path (a hash or a query) stays.
 */
export const resolvePrefixedNavigation = ({
    previousPathname,
    pathname,
    search,
    hash,
    language,
    appRoot,
    courseLanguages,
    prefixedCatalogue,
}: {
    previousPathname: string;
    pathname: string;
    search: string;
    hash: string;
    language: string;
    appRoot: string;
    courseLanguages: (course: string) => readonly string[] | undefined;
    prefixedCatalogue: boolean;
}): PrefixedNavigation => {
    if (!language || pathname === previousPathname) return { kind: 'stay' };
    if (staysInPrefixedApp(previousPathname, pathname, appRoot)) return { kind: 'stay' };
    const tail = `${searchWithoutLanguage(search)}${hash === '#' ? '' : hash}`;
    if (classifyPrefixedRoute(pathname, appRoot).kind === 'catalogue') {
        const catalogue = `${appRootPath(appRoot)}/courses/${tail}`;
        return {
            kind: 'document',
            href: prefixedCatalogue ? `/${language}${catalogue}` : catalogue,
        };
    }
    const previous = classifyPrefixedRoute(previousPathname, appRoot);
    return {
        kind: 'document',
        href: prefixedRouteHref({
            path: `${pathname}${tail}`,
            language,
            appRoot,
            courseLanguages,
            prefixedCatalogue,
            currentCourse: previous.kind === 'learner' ? previous.course : '',
        }),
    };
};

/** The primary languages of a course's `equivalents` map that have a URL. */
export const equivalentLanguages = (equivalents: unknown): string[] =>
    !equivalents || typeof equivalents !== 'object' || Array.isArray(equivalents)
        ? []
        : Array.from(
              new Set(
                  Object.entries(equivalents)
                      .filter(([, url]) => typeof url === 'string' && url !== '')
                      .map(([code]) => primaryLanguage(code))
                      .filter(Boolean),
              ),
          );

/*
 * Which languages each course has an equivalent in, as course reads and
 * catalogue lists report it. Module state on purpose: it outlives a route and
 * only ever learns what the server said.
 */
const courseEquivalents = new Map<string, readonly string[]>();

/*
 * The course this page was served for under its prefix. The server also serves a course without
 * a translation there, its own text as written, so a later read that names no equivalent does not
 * take the prefix away again.
 */
const servedCourses = new Map<string, readonly string[]>();

/** Remember a course's equivalents from a read or a list item. */
export const recordCourseEquivalents = (course: CourseEquivalentRecord | null | undefined) => {
    if (!course || !course.equivalents || typeof course.equivalents !== 'object') return;
    const languages = equivalentLanguages(course.equivalents);
    for (const key of [course.slug, course.id]) {
        if (key === undefined || key === null || key === '') continue;
        courseEquivalents.set(courseRouteKey(key), languages);
    }
};

/** Remember the course the server served this page for under the prefix. */
export const rememberServedCourse = (course: string, language: string) => {
    servedCourses.set(courseRouteKey(course), [language]);
};

/** The languages a course is known to be served in under a prefix, or undefined when unknown. */
export const courseEquivalentLanguages = (course: string): readonly string[] | undefined => {
    const key = courseRouteKey(course);
    const known = courseEquivalents.get(key);
    const served = servedCourses.get(key);
    return known && served ? [...new Set([...served, ...known])] : (known ?? served);
};

/** Forget every recorded course (tests). */
export const clearCourseEquivalents = () => {
    courseEquivalents.clear();
    servedCourses.clear();
};
