// Preview-specific URL helper for the link post composer.
// Keeps scheme-less input ("example.com/x") usable while rejecting
// non-http(s) schemes. Returns a normalized absolute URL, or null.
export function normalizeLinkUrlForPreview(raw: unknown): string | null {
    if (typeof raw !== 'string') return null;
    const trimmed = raw.trim();
    if (!trimmed) return null;
    const withScheme = /^[a-zA-Z][a-zA-Z0-9+.-]*:/.test(trimmed) ? trimmed : `https://${trimmed}`;
    try {
        const parsed = new URL(withScheme);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
        return parsed.toString();
    } catch {
        return null;
    }
}

const EMAIL_ADDRESS = /^[^\s@/]+@[^\s@/]+\.[^\s@/]+$/;

/**
 * The address a link in the post points to. A web address is completed with https://, an e-mail address
 * becomes mailto:, and anything else (or a scheme other than http, https or mailto) is refused with null.
 */
export function normalizeEditorLinkUrl(raw: unknown): string | null {
    if (typeof raw !== 'string') return null;
    const trimmed = raw.trim();
    if (EMAIL_ADDRESS.test(trimmed)) return `mailto:${trimmed}`;
    if (/^mailto:/i.test(trimmed)) {
        return EMAIL_ADDRESS.test(trimmed.slice('mailto:'.length)) ? trimmed : null;
    }
    return normalizeLinkUrlForPreview(trimmed);
}
