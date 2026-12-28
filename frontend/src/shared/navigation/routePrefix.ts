import {
    classifyPrefixedRoute,
    courseEquivalentLanguages,
    equivalentLanguages,
    prefixedRouteHref,
    rememberServedCourse,
    resolveRoutePrefix,
    staysInPrefixedApp,
    stripRoutePrefix,
    type CourseEquivalentRecord,
} from './prefixedRoutes.ts';
import { installPrefixedNavigation } from './networkNavPolicy.ts';

/**
 * This page's language prefix, read once: the router basename, every prefixed
 * href and the navigation guard depend on it. '' on a bare page.
 */
const settings = typeof window === 'undefined' ? undefined : window.IARF_Settings;
const appRoot = String(settings?.app_root || '/network');

export const ROUTE_PREFIX =
    typeof window === 'undefined' ? '' : resolveRoutePrefix(settings, window.location.pathname);

/**
 * Whether this prefix has a catalogue to link to. While only per-course
 * canaries have public localized reads, a prefixed course page links the bare
 * catalogue.
 */
export const PREFIXED_CATALOGUE = Boolean(ROUTE_PREFIX) && settings?.prefixed_catalogue === true;

if (ROUTE_PREFIX) {
    // The server accepted this course page under the prefix, translated or not,
    // so its other pages stay there too.
    const initial = classifyPrefixedRoute(
        stripRoutePrefix(window.location.pathname, ROUTE_PREFIX),
        appRoot,
    );
    if (initial.kind === 'learner') rememberServedCourse(initial.course, ROUTE_PREFIX);
}

/** The course whose learner page this is, or ''. */
const currentCourse = (): string => {
    if (!ROUTE_PREFIX) return '';
    const route = classifyPrefixedRoute(
        stripRoutePrefix(window.location.pathname, ROUTE_PREFIX),
        appRoot,
    );
    return route.kind === 'learner' ? route.course : '';
};

const courseLanguagesWith =
    (course?: CourseEquivalentRecord | null) =>
    (key: string): readonly string[] | undefined =>
        equivalentLanguages(course?.equivalents).includes(ROUTE_PREFIX)
            ? [ROUTE_PREFIX]
            : courseEquivalentLanguages(key);

/**
 * The document href for a basename-relative app path.
 *
 * Under a prefix, the catalogue (when this prefix has one) and the learner
 * pages of a course known to have that equivalent keep the prefix, and this
 * course's work and students pages carry `?lang`; everything else is the bare
 * path. `course` lets a caller vouch for the course the path belongs to. On a
 * bare page the path is returned unchanged. Router `<Link to>` and
 * `navigate()` take the basename-relative path, never this.
 */
export const withRoutePrefix = (path: string, course?: CourseEquivalentRecord | null): string =>
    prefixedRouteHref({
        path,
        language: ROUTE_PREFIX,
        appRoot,
        courseLanguages: courseLanguagesWith(course),
        prefixedCatalogue: PREFIXED_CATALOGUE,
        currentCourse: currentCourse(),
    });

/**
 * The address of a course opened from a list. Under a prefix that has a catalogue every course
 * stays in the reader's language: one that is not translated is shown there as written, and one
 * that is not open to everyone is sent on to its bare address by the server.
 */
export const courseListHref = (path: string, course: CourseEquivalentRecord): string =>
    ROUTE_PREFIX && PREFIXED_CATALOGUE && classifyPrefixedRoute(path, appRoot).kind === 'learner'
        ? `/${ROUTE_PREFIX}${path}`
        : withRoutePrefix(path, course);

// Navigation links and document hrefs follow the same rules (networkNavPolicy.ts).
if (ROUTE_PREFIX) {
    installPrefixedNavigation({
        appPath: (pathname) => stripRoutePrefix(pathname, ROUTE_PREFIX),
        href: (path) => withRoutePrefix(path),
        staysInApp: (currentPathname, targetPathname) =>
            staysInPrefixedApp(currentPathname, targetPathname, appRoot),
    });
}
