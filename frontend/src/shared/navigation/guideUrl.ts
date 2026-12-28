import { resolveSafeNavigationUrl } from './safeNavigation.ts';

/**
 * The site's guide to the Network in the reader's language, or '' when the site has none.
 *
 * PHP supplies `guide_url` (iarf_network_guide_url()); anything that is not an http(s) address
 * gives no link rather than a fallback.
 */
export function getGuideUrl(
    input: unknown = window.IARF_Settings?.guide_url,
    origin: string = window.location.origin,
): string {
    return resolveSafeNavigationUrl(input, origin)?.href ?? '';
}
