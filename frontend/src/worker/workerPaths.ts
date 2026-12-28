/**
 * Where the worker finds its files and the site's Network. The build writes the addresses of a site at the root
 * of its domain with the plugin in its default place; the server passes its own addresses in before the worker runs.
 */

export const BUILD_DIST_PREFIX = '/wp-content/plugins/iarf-network/frontend/dist/';

export interface WorkerConfig {
    /** The path of the site's root, with a trailing slash: `/`, or `/blog/` below a subdirectory. */
    siteBase?: unknown;
    /** The path of the plugin's built files, with a trailing slash. */
    distBase?: unknown;
    /** The icon a push message shows when it names none, where the site names its own. */
    appIcon?: unknown;
    /** The badge a push message shows when it names none, where the site names its own. */
    appBadge?: unknown;
}

export interface WorkerPaths {
    siteBase: string;
    distBase: string;
    /** The icon a push message shows when it names none. */
    appIcon: string;
    /** The badge a push message shows when it names none. */
    appBadge: string;
}

const pathOr = (value: unknown, fallback: string): string =>
    typeof value === 'string' && value.startsWith('/') && value.endsWith('/') ? value : fallback;

/** A picture's address, checked as the server checks it: a path on the site, or an http or https address. */
const addressOr = (value: unknown, fallback: string): string =>
    typeof value === 'string' && /^(https?:\/\/\S+|\/(?!\/)\S*)$/.test(value) ? value : fallback;

export function workerPaths(config: WorkerConfig | undefined): WorkerPaths {
    const distBase = pathOr(config?.distBase, BUILD_DIST_PREFIX);
    return {
        siteBase: pathOr(config?.siteBase, '/'),
        distBase,
        appIcon: addressOr(config?.appIcon, `${distBase}pwa-192.png`),
        appBadge: addressOr(config?.appBadge, `${distBase}badge.png`),
    };
}

/** A built file's address, moved to where the server put the built files. */
export function rebaseDistUrl(url: string, distBase: string): string {
    return url.startsWith(BUILD_DIST_PREFIX) ? distBase + url.slice(BUILD_DIST_PREFIX.length) : url;
}
