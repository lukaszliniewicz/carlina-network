/**
 * The language of REST answers.
 *
 * WordPress answers a JSON request in the signed-in member's account language when the query
 * carries `_locale=user`; without it, WordPress, BuddyPress and other plugins answer in the site's
 * language. On a page whose language differs from the site's, requests also carry
 * `_iarf_locale=<page locale>` (for example `pl_PL`): Site Platform answers in that language when no
 * account language applies, so signed-out visitors on `/pl/` get Polish answers (TR-69; the shape is
 * fixed in `rest-page-locale-spec.md`). Network drops both flags before a route reads its
 * parameters, so routes that refuse unknown parameters still accept them.
 *
 * Only requests to the site's own REST API carry them: provider upload URLs are signed and must be
 * sent exactly as issued.
 */
export const REST_LOCALE_PARAM = '_locale';
export const REST_LOCALE_VALUE = 'user';
export const PAGE_LOCALE_PARAM = '_iarf_locale';

const ABSOLUTE_URL = /^([a-z][a-z\d+\-.]*:)?\/\//i;
const WP_LOCALE = /^[A-Za-z0-9_]+$/;

type LocaleSettings = { localeContext?: { wpLocale?: unknown } | null; site_locale?: unknown };

/** Whether a request goes to the site's REST API: a path below the root, or a URL under it. */
export function isRestApiRequest(url: string | undefined, root: string | undefined): boolean {
    const target = String(url || '');
    if (!ABSOLUTE_URL.test(target)) return true;
    return !!root && target.startsWith(root);
}

/**
 * The page's WordPress locale when it differs from the site's language, otherwise null.
 *
 * Reads the page's settings: the app's `IARF_Settings`, or the search bridge's, which carry the same
 * two fields.
 */
export function pageLocale(settings?: LocaleSettings | null): string | null {
    const globals =
        typeof window === 'undefined'
            ? undefined
            : (window as unknown as Record<string, LocaleSettings | undefined>);
    const source = settings ?? globals?.IARF_Settings ?? globals?.IARF_Search_Settings;
    const page = source?.localeContext?.wpLocale;
    const site = source?.site_locale;
    if (typeof page !== 'string' || typeof site !== 'string' || !WP_LOCALE.test(page)) return null;
    return page === site ? null : page;
}

/** Request parameters with the language flags added. */
export function withRestLocale(params: unknown): Record<string, unknown> | URLSearchParams {
    const page = pageLocale();
    if (params instanceof URLSearchParams) {
        const copy = new URLSearchParams(params);
        copy.set(REST_LOCALE_PARAM, REST_LOCALE_VALUE);
        if (page) copy.set(PAGE_LOCALE_PARAM, page);
        return copy;
    }
    const own = params && typeof params === 'object' ? (params as Record<string, unknown>) : {};
    return {
        ...own,
        [REST_LOCALE_PARAM]: REST_LOCALE_VALUE,
        ...(page ? { [PAGE_LOCALE_PARAM]: page } : {}),
    };
}

/** A REST URL with the language flags added. */
export function addRestLocale(url: URL): URL {
    url.searchParams.set(REST_LOCALE_PARAM, REST_LOCALE_VALUE);
    const page = pageLocale();
    if (page) url.searchParams.set(PAGE_LOCALE_PARAM, page);
    return url;
}
