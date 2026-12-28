/**
 * Small helpers the Translations screens share: titles compared, provider addresses kept
 * safe, the sign-in address, and a refusal's code and data. No React.
 */

/** Whether two titles read the same: a title left in English is not shown twice. */
export const sameText = (a: string | null, b: string | null) =>
    (a || '').trim() === (b || '').trim();

/** An address from the provider, kept only when it is a web address (never `javascript:`). */
export function webHref(url: string | null | undefined): string | null {
    if (!url) return null;
    try {
        const parsed = new URL(url, window.location.href);
        return parsed.protocol === 'https:' || parsed.protocol === 'http:' ? parsed.href : null;
    } catch {
        return null;
    }
}

/** The sign-in page with this address to come back to. */
export function signInHref(loginUrl: string, hash = ''): string {
    try {
        const url = new URL(loginUrl, window.location.href);
        const back = new URL(window.location.href);
        back.hash = hash;
        url.searchParams.set('redirect_to', back.href);
        return url.href;
    } catch {
        return loginUrl;
    }
}

/** The error code of a failed request: the provider's code, `offline`, or `unknown`. */
export function codeOf(error: unknown): string {
    if (!error || typeof error !== 'object') return 'unknown';
    const failure = (error as { iarf?: { kind?: string } }).iarf;
    if (failure?.kind === 'offline' || failure?.kind === 'timeout') return 'offline';
    const data = (error as { response?: { data?: unknown } }).response?.data;
    const code = data && typeof data === 'object' ? (data as { code?: unknown }).code : null;
    if (typeof code === 'string' && code) return code;
    const status = (error as { response?: { status?: number } }).response?.status;
    if (status === 401) return 'review_not_signed_in';
    return 'unknown';
}

/** The `data` of a provider refusal, or an empty object. */
export function refusalData(error: unknown): Record<string, unknown> {
    const data = (error as { response?: { data?: { data?: unknown } } } | null)?.response?.data
        ?.data;
    return data && typeof data === 'object' ? (data as Record<string, unknown>) : {};
}
