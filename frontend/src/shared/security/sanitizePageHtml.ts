/**
 * HTML policy for LMS texts (course pages), kept out of `sanitizeHtml.ts` so the page
 * vocabulary loads only with the reading page and the page editor, not on every page.
 */
import DOMPurify from 'dompurify';
import {
    pageEmbedHosts,
    pageVocabulary,
    pageVocabularyAttributes,
    pageVocabularyPlainAttributes,
    pageVocabularyTags,
} from './pageVocabulary';

const escapeRegExp = (value: string) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// DOMPurify's default URI test with the vocabulary's schemes: a listed scheme,
// or no scheme at all (relative paths and fragments).
const PAGE_URI_PATTERN = new RegExp(
    `^(?:(?:${pageVocabulary.url_protocols.map(escapeRegExp).join('|')}):|[^a-z]|[a-z+.\\-]+(?:[^a-z+.\\-:]|$))`,
    'i',
);

const PAGE_EMBED_HOSTS = pageEmbedHosts;

// Whitespace (everything `\s` matches), C0 and C1 controls and the backslash: the
// PHP normaliser refuses exactly this set in an embed address.
const hasForbiddenEmbedCharacter = (value: string): boolean =>
    /[\s\\]/u.test(value) ||
    [...value].some((character) => {
        const code = character.codePointAt(0) ?? 0;
        return code <= 0x20 || (code >= 0x7f && code <= 0x9f);
    });

/**
 * An embed source, by the rule the PHP normaliser applies: lower-cased, it starts
 * with `https://<listed host>/` and holds no backslash, whitespace or control
 * character; and the URL parser must agree on the scheme and host. Both checks
 * must pass (`tests/fixtures/lms-page/embed-cases.json` holds the shared cases).
 */
export const isPageEmbedUrl = (value: string): boolean => {
    if (hasForbiddenEmbedCharacter(value)) return false;
    const lower = value.toLowerCase();
    if (![...PAGE_EMBED_HOSTS].some((host) => lower.startsWith(`https://${host}/`))) return false;
    try {
        const url = new URL(value);
        return url.protocol === 'https:' && PAGE_EMBED_HOSTS.has(url.hostname.toLowerCase());
    } catch {
        return false;
    }
};

/**
 * What the server adds to a figure's image when a text is read (lessons plan P6): the address
 * signed for this reader, its size, and its kind. Never stored, so the vocabulary does not list
 * them; they are allowed here on a figure's image only, and the addresses only to this site's
 * media route.
 */
const FIGURE_READ_ATTRIBUTES = [
    'src',
    'width',
    'height',
    'loading',
    'decoding',
    'data-iarf-full-src',
    'data-iarf-media-kind',
    'data-iarf-missing',
];
const FIGURE_ONLY_ATTRIBUTES = FIGURE_READ_ATTRIBUTES.filter(
    (name) => !pageVocabularyAttributes.includes(name),
);

/** A figure image address: this site's signed media route and nothing else. */
export const isFigureAssetUrl = (value: string): boolean => {
    if (typeof window === 'undefined' || !value) return false;
    try {
        const url = new URL(value, window.location.origin);
        if (url.origin !== window.location.origin) return false;
        return (
            url.pathname.includes('/wp-json/iarf/v1/assets/') ||
            (url.searchParams.get('rest_route') ?? '').startsWith('/iarf/v1/assets/')
        );
    } catch {
        return false;
    }
};

/**
 * A figure's image keeps its read attributes only in their expected forms. Nothing is added:
 * a stored text passes through unchanged, and the reader decides what a missing address means.
 */
const settleFigureImage = (image: HTMLImageElement) => {
    for (const name of ['src', 'data-iarf-full-src']) {
        const value = image.getAttribute(name);
        if (value !== null && !isFigureAssetUrl(value)) image.removeAttribute(name);
    }
    if (!image.hasAttribute('src')) image.removeAttribute('data-iarf-full-src');
    if (image.getAttribute('loading') !== null && image.getAttribute('loading') !== 'lazy')
        image.removeAttribute('loading');
    if (image.getAttribute('decoding') !== null && image.getAttribute('decoding') !== 'async')
        image.removeAttribute('decoding');
    if (image.getAttribute('data-iarf-missing') !== null)
        image.setAttribute('data-iarf-missing', '1');
    for (const name of ['width', 'height']) {
        const value = image.getAttribute(name);
        if (value !== null && !/^[1-9][0-9]{0,4}$/.test(value)) image.removeAttribute(name);
    }
    const kind = image.getAttribute('data-iarf-media-kind');
    if (kind !== null && kind !== 'image' && kind !== 'diagram')
        image.removeAttribute('data-iarf-media-kind');
};

const needsFigurePass = (html: string) =>
    /<img\b|data-iarf-(?:full-src|media-kind|missing)|\s(?:loading|decoding)=/i.test(html);

/**
 * Tags and attribute names from the page vocabulary, embeds only from its hosts.
 * Unlike the 'rich' policy it adds nothing (no sandbox, wrapper or rel), so a stored
 * text passes through unchanged; the PHP normaliser has already enforced classes,
 * styles and structure.
 */
export const sanitizePageHtml = (value: unknown): string => {
    const sanitized = String(
        DOMPurify.sanitize(String(value ?? ''), {
            ALLOWED_TAGS: pageVocabularyTags,
            ALLOWED_ATTR: [...pageVocabularyAttributes, ...FIGURE_ONLY_ATTRIBUTES],
            ADD_URI_SAFE_ATTR: pageVocabularyPlainAttributes,
            ALLOWED_URI_REGEXP: PAGE_URI_PATTERN,
            ALLOW_DATA_ATTR: false,
            ALLOW_ARIA_ATTR: false,
        }),
    );
    const frames = /<iframe\b/i.test(sanitized);
    const figures = needsFigurePass(sanitized);
    if (typeof document === 'undefined' || (!frames && !figures)) return sanitized;

    const template = document.createElement('template');
    template.innerHTML = sanitized;
    let changed = false;
    template.content.querySelectorAll('iframe').forEach((frame) => {
        if (!isPageEmbedUrl(frame.getAttribute('src') || '')) {
            frame.remove();
            changed = true;
        }
    });
    if (figures) {
        const before = template.innerHTML;
        // An image stands only as a figure's own; the read attributes nowhere else.
        template.content.querySelectorAll('img').forEach((image) => {
            const figure = image.parentElement;
            if (figure?.tagName !== 'FIGURE' || !figure.classList.contains('iarf-figure'))
                image.remove();
            else settleFigureImage(image);
        });
        template.content.querySelectorAll('*').forEach((element) => {
            if (element.tagName === 'IMG') return;
            for (const name of FIGURE_ONLY_ATTRIBUTES) element.removeAttribute(name);
        });
        if (template.innerHTML !== before) changed = true;
    }
    return changed ? template.innerHTML : sanitized;
};
