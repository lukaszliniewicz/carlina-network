export function resolveSafeNavigationUrl(input: unknown, baseUrl: string): URL | null {
    if (typeof input !== 'string' || input.trim() === '') return null;

    try {
        const url = new URL(input.trim(), baseUrl);
        return url.protocol === 'http:' || url.protocol === 'https:' ? url : null;
    } catch {
        return null;
    }
}

export function getSafeNavigationHref(input: unknown, fallback: string, baseUrl: string): string {
    return (
        (resolveSafeNavigationUrl(input, baseUrl) || resolveSafeNavigationUrl(fallback, baseUrl))
            ?.href || '/'
    );
}

export function getInternalNetworkPath(url: URL, appRoot: string, origin: string): string | null {
    const normalizedRoot = `/${appRoot.replace(/^\/+|\/+$/g, '')}`;
    if (
        url.origin !== origin ||
        (url.pathname !== normalizedRoot && !url.pathname.startsWith(`${normalizedRoot}/`))
    ) {
        return null;
    }
    return `${url.pathname}${url.search}${url.hash}`;
}
