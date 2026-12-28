import type { To } from 'react-router';

const settings = window.IARF_Settings || {};

const stripTrailingSlash = (value: string) => value.replace(/\/+$/, '') || '/';

const getAppRoot = () => stripTrailingSlash(settings.app_root || '/network');

const escapeRegExp = (value: string) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

export const toHref = (to: To) => {
    if (typeof to === 'string') return to;
    if (!to || typeof to !== 'object') return String(to || '');

    return `${to.pathname || ''}${to.search || ''}${to.hash || ''}`;
};

export const toPathname = (to: To) => {
    const href = toHref(to);

    try {
        return new URL(href, window.location.origin).pathname;
    } catch {
        return href.split(/[?#]/)[0] || '';
    }
};

const isWithinAppRoot = (pathname: string) => {
    const root = getAppRoot();
    const path = stripTrailingSlash(pathname);

    return path === root || path.startsWith(`${root}/`);
};

export const isPandataskOwnedRoute = (to: To) => {
    const root = escapeRegExp(getAppRoot());
    const pathname = stripTrailingSlash(toPathname(to));
    const pattern = new RegExp(
        `^${root}/(?:groups|members)/[^/]+/(?:tasks|bug-tracker|work-logs)(?:/|$)`,
    );

    return pattern.test(pathname);
};

const isAppRelativePath = (href: string) => href.startsWith('/') && !href.startsWith('//');

type PrefixedNavigation = {
    /** The app path of an address: the router's path, or the page's with its prefix. */
    appPath: (pathname: string) => string;
    /** The document href for an app path. */
    href: (path: string) => string;
    /** Whether a move between two app paths routes in the app. */
    staysInApp: (currentPathname: string, targetPathname: string) => boolean;
};

/*
 * A language-prefixed page's navigation rules. routePrefix.ts installs them
 * when the app entry loads on such a page, so the shell and bare pages never
 * load the prefix rules.
 */
let prefixedNavigation: PrefixedNavigation | null = null;

export const installPrefixedNavigation = (rules: PrefixedNavigation | null) => {
    prefixedNavigation = rules;
};

/**
 * The document href for an app path. WordPress owns task documents and
 * canonicalizes their trailing slash; on a language-prefixed page a path that
 * stays under the prefix gets it.
 */
export const toDocumentHref = (to: To) => {
    const href = toHref(to);
    try {
        const url = new URL(href, window.location.href || window.location.origin);
        if (url.origin !== window.location.origin) return href;
        if (!isPandataskOwnedRoute(url.pathname))
            return isAppRelativePath(href) && prefixedNavigation
                ? prefixedNavigation.href(href)
                : href;
        url.pathname = `${stripTrailingSlash(url.pathname)}/`;
        return /^https?:\/\//i.test(href) || href.startsWith('//')
            ? url.href
            : `${url.pathname}${url.search}${url.hash}`;
    } catch {
        return href;
    }
};

/**
 * Whether a link must load a document instead of routing in the app.
 *
 * On a language-prefixed page only moves between one course's learner pages
 * route in the app. Any other link is a plain document link, so the browser
 * leaves at once instead of loading another view first.
 */
export const shouldUseDocumentNavigation = (
    to: To,
    currentPathname = typeof window !== 'undefined' ? window.location.pathname : '/',
    shellMode = typeof window !== 'undefined' ? Boolean(window.IARF_NETWORK_SHELL_MODE) : false,
    prefixed = prefixedNavigation,
) => {
    const targetPathname = toPathname(to);
    const current = prefixed ? prefixed.appPath(currentPathname) : currentPathname;

    return (
        shellMode ||
        isWithinAppRoot(current) !== isWithinAppRoot(targetPathname) ||
        isPandataskOwnedRoute(to) ||
        (prefixed !== null && !prefixed.staysInApp(current, targetPathname))
    );
};

export const isActiveHref = (href: string, currentPathname: string, end: boolean) => {
    const root = getAppRoot();
    const targetPathname = stripTrailingSlash(toPathname(href));
    const current = stripTrailingSlash(currentPathname);

    if (end) return current === targetPathname;

    return (
        current === targetPathname ||
        (targetPathname !== root && current.startsWith(`${targetPathname}/`))
    );
};
