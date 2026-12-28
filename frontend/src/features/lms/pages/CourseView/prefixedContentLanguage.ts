import { courseContentLanguageMatches } from './contentLanguagePreference.ts';

/**
 * Pure helpers for course content languages and their language-prefixed
 * equivalents: forwarding a saved preference, what the course read asks for
 * and what choosing a language does. Router-level prefix handling lives in
 * shared/navigation/prefixedRoutes.ts.
 */

const languageValue = (value?: string | null) => String(value ?? '').trim();

export type SavedEquivalentRedirectInput = {
    origin: string;
    requestedLanguage?: string | null;
    sourceLanguage?: string | null;
    equivalents?: Record<string, string> | null;
    isOverviewRoute: boolean;
    /** Signed-in readers keep the in-place chain and are never forwarded. */
    signedIn?: boolean;
    /** Current query string; its arguments other than `lang` travel along. */
    search?: string;
    /** Current fragment, kept on the forward. */
    hash?: string;
};

/** Add the current query arguments (except `lang`) and hash to a target URL. */
const withLocationParts = (target: string, search = '', hash = ''): string => {
    let url: URL;
    try {
        url = new URL(target);
    } catch {
        return target;
    }
    const current = new URLSearchParams(search);
    current.delete('lang');
    current.forEach((value, key) => {
        if (!url.searchParams.has(key)) url.searchParams.append(key, value);
    });
    if (hash && hash !== '#') url.hash = hash;
    return url.toString();
};

/**
 * The prefixed URL to forward a saved language preference to, if any.
 *
 * Only a saved preference (never an explicit, automatic or site-default one)
 * forwards, only on the overview, only away from the source language and only
 * when the course has that equivalent.
 */
export const resolveCourseEquivalentRedirect = ({
    origin,
    requestedLanguage,
    sourceLanguage,
    equivalents,
    isOverviewRoute,
    signedIn = false,
    search = '',
    hash = '',
}: SavedEquivalentRedirectInput): string | undefined => {
    if (origin !== 'saved' || !isOverviewRoute || signedIn) return undefined;
    const requested = languageValue(requestedLanguage);
    const source = languageValue(sourceLanguage);
    if (!requested || !source || courseContentLanguageMatches(requested, source)) {
        return undefined;
    }
    if (!equivalents) return undefined;
    const exact = equivalents[requested];
    const match = exact
        ? requested
        : Object.keys(equivalents).find((code) => courseContentLanguageMatches(code, requested));
    const target = match ? equivalents[match] : undefined;
    return target ? withLocationParts(target, search, hash) : undefined;
};

/**
 * The path below a course's overview in a bare application path, with a
 * trailing slash (`content/session-one/`), or '' on the overview itself and
 * outside a course.
 */
export const courseSubPath = (pathname: string, appRoot: string): string => {
    const root = `/${String(appRoot || '/network').replace(/^\/+|\/+$/g, '')}`;
    const prefix = `${root}/courses/`;
    if (!pathname.startsWith(prefix)) return '';
    const segments = pathname.slice(prefix.length).split('/').filter(Boolean);
    return segments.length > 1 ? `${segments.slice(1).join('/')}/` : '';
};

/** Whether a bare application path is the course overview, not a sub-route. */
export const isCourseOverviewPath = (pathname: string, appRoot: string): boolean => {
    const root = `/${String(appRoot || '/network').replace(/^\/+|\/+$/g, '')}`;
    const prefix = `${root}/courses/`;
    if (!pathname.startsWith(prefix)) return false;
    const rest = pathname.slice(prefix.length).replace(/\/$/, '');
    return rest !== '' && !rest.includes('/');
};

/**
 * Whether the course read should use the stated preference or what the URL
 * names. An anonymous visitor's saved or browser language never changes what
 * a public URL returns; it can only forward to an existing equivalent.
 */
export const courseReadLanguage = ({
    origin,
    requestedLanguage,
    signedIn,
}: {
    origin: 'explicit' | 'saved' | 'automatic' | 'site-default';
    requestedLanguage?: string | undefined;
    signedIn: boolean;
}): string | undefined =>
    !signedIn && (origin === 'saved' || origin === 'automatic') ? undefined : requestedLanguage;

export type CourseLanguageChoice = { kind: 'navigate'; url: string } | { kind: 'in-place' };

/** A course URL (ending in `/`) followed by a path below it. */
const courseUrlWith = (url: string, subPath: string) =>
    subPath ? `${url.replace(/\/+$/, '')}/${subPath.replace(/^\/+/, '')}` : url;

/**
 * What choosing a course language does.
 *
 * On the overview a language with a public equivalent opens it, so the
 * address names the language shown. A prefixed page (overview or learner
 * sub-route) always leaves for the same page in the chosen language: its
 * equivalent, or the bare page (with ?lang unless it is the source). Bare
 * sub-routes and bare pages without an equivalent keep the in-place ?lang
 * switch.
 */
export const resolveCourseLanguageChoice = ({
    language,
    sourceLanguage,
    equivalents,
    bareUrl,
    contentLanguage,
    isOverviewRoute,
    subPath = '',
}: {
    language: string;
    sourceLanguage?: string | null;
    equivalents?: Record<string, string> | null;
    bareUrl?: string | null;
    contentLanguage?: string | null;
    isOverviewRoute: boolean;
    /** The path below the overview on a sub-route (`content/session-one/`). */
    subPath?: string;
}): CourseLanguageChoice => {
    const prefixed = Boolean(languageValue(contentLanguage));
    if (!isOverviewRoute && !prefixed) return { kind: 'in-place' };
    const route = isOverviewRoute ? '' : subPath;
    const equivalent = equivalents?.[language];
    if (equivalent) return { kind: 'navigate', url: courseUrlWith(equivalent, route) };
    const bare = languageValue(bareUrl);
    if (prefixed && bare) {
        const isSource = courseContentLanguageMatches(language, languageValue(sourceLanguage));
        const url = courseUrlWith(bare, route);
        return {
            kind: 'navigate',
            url: isSource ? url : `${url}?lang=${encodeURIComponent(language)}`,
        };
    }
    return { kind: 'in-place' };
};
