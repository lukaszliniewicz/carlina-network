/**
 * Administrator-written form copy with one formatting feature: [link text](target), where the
 * target is a site path (/our-vision/) or an https address with a plain host. Links open in a
 * new tab. Anything else stays plain text, so copy can never inject markup. The server applies
 * the same grammar (IARF_Registration_Presentation) and rejects malformed links before saving.
 */
// The u flag makes the length limits count characters, as PHP's /u patterns do.
const LINK = /\[([^[\]\r\n]{1,120})\]\(([^()\s]{1,2000})\)/gu;
const SITE_PATH = /^\/(?!\/)[^\s()[\]<>"'\\]{0,500}$/u;
const HTTPS =
    /^https:\/\/[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?(?:\/[^\s()[\]<>"'\\]{0,1900})?$/u;
const MARKUP = /<\/?[A-Za-z][^>]*>|<!--[\s\S]*?-->/u;

/** Text the server reads as HTML: a tag such as <b> or <your name>, or a comment. */
export const containsMarkup = (text: string) => MARKUP.test(text);

/** Length as the server counts it: characters (code points), not UTF-16 units. */
export const characterCount = (text: string) => [...text].length;

/** The address a link token may use, resolved against this site for paths; null if invalid. */
export function linkTarget(target: string, origin = globalThis.location?.origin): string | null {
    if (SITE_PATH.test(target)) return origin ? new URL(target, origin).href : target;
    return HTTPS.test(target) ? target : null;
}

/** True when every link token is valid and no broken link syntax remains. */
export function copyLinksAreValid(text: string): boolean {
    let rest = text;
    for (const match of text.matchAll(LINK)) {
        if (!linkTarget(match[2], 'https://site.invalid')) return false;
        rest = rest.replace(match[0], '');
    }
    return !rest.includes('](');
}

export type CopyPart = { text: string; href?: string };

export function copyParts(text: string): CopyPart[] {
    const parts: CopyPart[] = [];
    let last = 0;
    for (const match of text.matchAll(LINK)) {
        const [whole, label, target] = match;
        const href = linkTarget(target);
        if (!href) continue;
        if (match.index > last) parts.push({ text: text.slice(last, match.index) });
        parts.push({ text: label, href });
        last = match.index + whole.length;
    }
    if (last < text.length) parts.push({ text: text.slice(last) });
    return parts;
}
