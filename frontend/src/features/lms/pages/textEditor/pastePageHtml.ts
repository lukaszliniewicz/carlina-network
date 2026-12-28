/**
 * Pasted HTML, made fit for a course text: the page editor's `transformPastedHTML`.
 *
 * Google Docs and Word paste their own idea of a document: a bold `<b>` wrapper that is not
 * bold, spans carrying weight and slant as inline CSS, `<h1>` and `<h5>`, lists with a
 * paragraph inside every item, redirect links, `o:p` and `MsoNormal`. This turns that into the
 * small vocabulary a course text allows (p, h2-h4, lists, strong, em, links, tables, code,
 * quotes, sup and sub), with no styles, classes, ids or event handlers left to travel into the
 * editor. A text's own figures and Mermaid diagrams, copied out of a text, come across whole (an
 * image figure in its stored form only). Its recording times, material links, local times and
 * embeds come across too, each with the attributes the page vocabulary allows and only when it
 * passes the same checks. A picture that is not one of the text's own figures cannot be kept:
 * it is left out and reported.
 *
 * Two notes:
 * - Word's list paragraphs (`<p class="MsoListParagraph...">` with an `mso-list` style) stay
 *   paragraphs. The class and the style are dropped, so the marker Word drew (a "·" or a
 *   number typed into the paragraph, sometimes with a tab) survives as text rather than as a
 *   list. Re-ticking a list is quicker than unpicking a broken one.
 * - `<b>` that the style itself unbolds (Google Docs' `docs-internal-guid` wrapper and the
 *   like) is unwrapped rather than made strong.
 *
 * Runs on `DOMParser`, so it works in the browser and in Node once a DOM is installed.
 */

/** Elements thrown away with their contents: never script, never styling, never Word's void tag. */
const DROPPED = new Set([
    'script',
    'style',
    'link',
    'meta',
    'title',
    'base',
    'noscript',
    'template',
    'o:p',
]);

/** Elements kept as they are. Anything else is unwrapped: its text and children stay. */
const KEPT = new Set([
    'p',
    'br',
    'h2',
    'h3',
    'h4',
    'ul',
    'ol',
    'li',
    'strong',
    'em',
    'blockquote',
    'code',
    'pre',
    'table',
    'thead',
    'tbody',
    'tfoot',
    'tr',
    'th',
    'td',
    'a',
    'sup',
    'sub',
    'hr',
    's',
]);

/** Tags renamed to the nearest thing the text vocabulary allows. */
const RENAMED: Record<string, string> = {
    h1: 'h2',
    h5: 'h4',
    h6: 'h4',
    b: 'strong',
    i: 'em',
};

/**
 * The only attributes kept, by final tag. Everything else goes, which also means every
 * `on*` handler and every `javascript:` URL property disappears with the attribute sweep.
 */
const KEPT_ATTRIBUTES: Record<string, string[]> = {
    a: ['href'],
    ol: ['start'],
    th: ['colspan', 'rowspan', 'colwidth'],
    td: ['colspan', 'rowspan', 'colwidth'],
};

const GOOGLE_REDIRECT_HOSTS = new Set(['www.google.com', 'google.com']);
const SAFE_URL_SCHEMES = new Set(['http', 'https', 'mailto']);

// The page vocabulary's patterns (config/lms-page-vocabulary.json), so that a pasted construct
// passes the editor's parse and the server's normaliser exactly when a written one would.
const RECORDING_SECONDS = /^[0-9]{1,6}$/;
const RECORDING_SLOT = /^[1-9][0-9]{0,19}$/;
const RESOURCE_ID = /^[1-9][0-9]{0,19}$/;
const PAGE_NUMBER = /^[1-9][0-9]{0,5}$/;
const LOCAL_INSTANT = /^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3}Z$/;
const LOCAL_SOURCE_TIME = /^[0-9]{2}-[0-9]{2}-[0-9]{4} [0-9]{2}:[0-9]{2}$/;
const LOCAL_SOURCE_ZONE = /^[A-Za-z][A-Za-z0-9_+/-]{0,63}$/;

const declarations = (style: string | null): Map<string, string> => {
    const found = new Map<string, string>();
    for (const part of (style ?? '').split(';')) {
        const separator = part.indexOf(':');
        if (separator < 1) continue;
        const name = part.slice(0, separator).trim().toLowerCase();
        const value = part
            .slice(separator + 1)
            .trim()
            .toLowerCase();
        if (name && value) found.set(name, value);
    }
    return found;
};

const isBold = (value: string | undefined): boolean => {
    if (!value) return false;
    if (value === 'bold' || value === 'bolder') return true;
    return /^\d+$/.test(value) && Number(value) >= 600;
};

const isItalic = (value: string | undefined): boolean => value === 'italic' || value === 'oblique';

const unwrap = (element: Element): void => {
    const parent = element.parentNode;
    if (!parent) return;
    while (element.firstChild) parent.insertBefore(element.firstChild, element);
    element.remove();
};

const rename = (element: Element, tag: string, doc: Document): Element => {
    const replacement = doc.createElement(tag);
    while (element.firstChild) replacement.appendChild(element.firstChild);
    element.replaceWith(replacement);
    return replacement;
};

/** The target of a Google Docs redirect (`https://www.google.com/url?q=...`), or null. */
const redirectTarget = (href: string): string | null => {
    let url: URL;
    try {
        url = new URL(href);
    } catch {
        return null;
    }
    if (!GOOGLE_REDIRECT_HOSTS.has(url.hostname.toLowerCase())) return null;
    if (url.pathname !== '/url') return null;
    const target = url.searchParams.get('q');
    return target ? target : null;
};

/** A link we are willing to keep, or null (relative and fragment links stay as written). */
const safeHref = (value: string): string | null => {
    const href = value.trim();
    if (!href) return null;
    const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(href)?.[1]?.toLowerCase();
    if (!scheme) return href;
    return SAFE_URL_SCHEMES.has(scheme) ? href : null;
};

/** The address a pasted link leads to, past Google's redirect, or null when it is not safe to keep. */
const linkTarget = (href: string | null): string | null => {
    const target = href ? (redirectTarget(href) ?? href) : null;
    return target ? safeHref(target) : null;
};

const stripAttributes = (element: Element): void => {
    const allowed = KEPT_ATTRIBUTES[element.tagName.toLowerCase()] ?? [];
    for (const attribute of [...element.attributes]) {
        if (!allowed.includes(attribute.name.toLowerCase())) {
            element.removeAttribute(attribute.name);
        }
    }
};

/** The value when it matches the pattern, else null. */
const matching = (value: string | null, pattern: RegExp): string | null =>
    value !== null && pattern.test(value) ? value : null;

/** Replaces every attribute of the element with these, and no others. */
const setOnlyAttributes = (element: Element, attributes: Record<string, string>): void => {
    for (const attribute of [...element.attributes]) element.removeAttribute(attribute.name);
    for (const [name, value] of Object.entries(attributes)) element.setAttribute(name, value);
};

/**
 * A recording time (`a.iarf-lms-seek`) or a material link (`a.iarf-lms-material`), kept with the
 * attributes the editor reads. False when it does not pass the checks, and the caller unwraps it.
 */
const keepPageLink = (element: Element): boolean => {
    if (element.classList.contains('iarf-lms-seek')) {
        const seek = matching(element.getAttribute('data-iarf-seek'), RECORDING_SECONDS);
        if (!seek) return false;
        const slot = matching(element.getAttribute('data-iarf-slot'), RECORDING_SLOT);
        setOnlyAttributes(element, {
            class: 'iarf-lms-seek',
            'data-iarf-seek': seek,
            ...(slot ? { 'data-iarf-slot': slot } : {}),
            href: '#recording',
        });
        return true;
    }
    const resource = matching(element.getAttribute('data-iarf-resource-id'), RESOURCE_ID);
    const href = linkTarget(element.getAttribute('href'));
    if (!resource || !href) return false;
    const page = matching(element.getAttribute('data-iarf-page'), PAGE_NUMBER);
    setOnlyAttributes(element, {
        class: 'iarf-lms-material',
        'data-iarf-resource-id': resource,
        ...(page ? { 'data-iarf-page': page } : {}),
        href,
    });
    return true;
};

/** A local time (`time.iarf-local-time`), kept with the attributes the editor reads it by. */
const keepLocalTime = (element: Element): boolean => {
    const instant = matching(element.getAttribute('datetime'), LOCAL_INSTANT);
    if (!instant) return false;
    const sourceLocal = matching(element.getAttribute('data-iarf-source-local'), LOCAL_SOURCE_TIME);
    const sourceZone = matching(
        element.getAttribute('data-iarf-source-timezone'),
        LOCAL_SOURCE_ZONE,
    );
    setOnlyAttributes(element, {
        class: 'iarf-local-time',
        datetime: instant,
        ...(sourceLocal ? { 'data-iarf-source-local': sourceLocal } : {}),
        ...(sourceZone ? { 'data-iarf-source-timezone': sourceZone } : {}),
    });
    return true;
};

/** `<li><p>text</p></li>` becomes `<li>text</li>`; several paragraphs become lines. */
const flattenListItem = (item: Element, doc: Document): void => {
    const meaningful = [...item.childNodes].filter(
        (node) => node.nodeType !== 3 || Boolean(node.textContent?.trim()),
    );
    if (!meaningful.length) return;
    const paragraphs = meaningful.filter(
        (node): node is Element =>
            node.nodeType === 1 && (node as Element).tagName.toLowerCase() === 'p',
    );
    if (paragraphs.length !== meaningful.length) return;
    const fragment = doc.createDocumentFragment();
    paragraphs.forEach((paragraph, index) => {
        if (index > 0) fragment.appendChild(doc.createElement('br'));
        while (paragraph.firstChild) fragment.appendChild(paragraph.firstChild);
        paragraph.remove();
    });
    item.appendChild(fragment);
};

/** Google Docs wraps the whole fragment in a `<b>` that is not bold. */
const isDocsWrapper = (element: Element): boolean =>
    (element.getAttribute('id') ?? '').startsWith('docs-internal-guid');

/** What one paste carries while it is cleaned. */
type PasteState = {
    doc: Document;
    isEmbedUrl: (src: string) => boolean;
    /** The alt text of each picture left out, empty when it has none. */
    pictures: string[];
};

const cleanElement = (element: Element, paste: PasteState): void => {
    const { doc } = paste;
    const tag = element.tagName.toLowerCase();

    if (DROPPED.has(tag)) {
        element.remove();
        return;
    }

    if (tag === 'img') {
        paste.pictures.push(element.getAttribute('alt')?.trim() ?? '');
        element.remove();
        return;
    }

    if (tag === 'iframe') {
        const src = element.getAttribute('src');
        if (src && paste.isEmbedUrl(src)) setOnlyAttributes(element, { src });
        else element.remove();
        return;
    }

    if (tag === 'time' && element.classList.contains('iarf-local-time')) {
        if (!keepLocalTime(element)) unwrap(element);
        return;
    }

    if (
        tag === 'a' &&
        (element.classList.contains('iarf-lms-seek') ||
            element.classList.contains('iarf-lms-material'))
    ) {
        if (!keepPageLink(element)) unwrap(element);
        return;
    }

    if (tag === 'span') {
        const style = declarations(element.getAttribute('style'));
        const bold = isBold(style.get('font-weight'));
        const italic = isItalic(style.get('font-style'));
        if (!bold && !italic) {
            unwrap(element);
            return;
        }
        if (!element.textContent?.trim()) {
            // An empty span (Google Docs leaves a few) is not a bold nothing.
            unwrap(element);
            return;
        }
        if (bold) {
            const strong = rename(element, 'strong', doc);
            if (italic) {
                const em = doc.createElement('em');
                while (strong.firstChild) em.appendChild(strong.firstChild);
                strong.appendChild(em);
            }
            return;
        }
        rename(element, 'em', doc);
        return;
    }

    const unbolded =
        (tag === 'b' || tag === 'strong') &&
        (isDocsWrapper(element) ||
            declarations(element.getAttribute('style')).get('font-weight') === 'normal');
    if (unbolded) {
        unwrap(element);
        return;
    }

    const replacement = RENAMED[tag];
    if (replacement) {
        rename(element, replacement, doc);
        return;
    }

    if (!KEPT.has(tag)) {
        unwrap(element);
        return;
    }

    if (tag === 'li') flattenListItem(element, doc);

    if (tag === 'a') {
        const kept = linkTarget(element.getAttribute('href'));
        if (!kept) {
            unwrap(element);
            return;
        }
        element.setAttribute('href', kept);
    }

    stripAttributes(element);
};

const FIGURE_ATTACHMENT = /^[1-9][0-9]{0,18}$/;
const FIGURE_WIDTHS = new Set(['wide', 'small']);

/**
 * A text's figure, as copying one out of a text puts it on the clipboard: rebuilt in its stored
 * form (attachment, description, caption, width) and nothing else. One that names no attachment
 * is dropped. A figure from another course's text is refused when the text is saved.
 */
const keepFigure = (figure: Element, doc: Document): void => {
    const image = figure.querySelector('img');
    const attachment = image?.getAttribute('data-iarf-attachment-id') ?? '';
    if (!image || !FIGURE_ATTACHMENT.test(attachment)) {
        figure.remove();
        return;
    }
    const kept = doc.createElement('figure');
    kept.className = 'iarf-figure';
    const width = figure.getAttribute('data-iarf-width') ?? '';
    if (FIGURE_WIDTHS.has(width)) kept.setAttribute('data-iarf-width', width);
    const keptImage = doc.createElement('img');
    keptImage.setAttribute('data-iarf-attachment-id', attachment);
    keptImage.setAttribute('alt', image.getAttribute('alt') ?? '');
    kept.append(keptImage);
    const caption = figure.querySelector('figcaption')?.textContent?.trim();
    if (caption) {
        const keptCaption = doc.createElement('figcaption');
        keptCaption.textContent = caption;
        kept.append(keptCaption);
    }
    figure.replaceWith(kept);
};

const walk = (parent: Element, paste: PasteState): void => {
    for (const node of [...parent.childNodes]) {
        if (node.nodeType === 8) {
            node.remove();
            continue;
        }
        if (node.nodeType !== 1) continue;
        const element = node as Element;
        if (element.tagName.toLowerCase() === 'figure') {
            if (element.classList.contains('iarf-figure')) {
                keepFigure(element, paste.doc);
                continue;
            }
            // A Mermaid diagram moved within a text: its node reads only the source and its
            // texts, so the figure passes as it is rather than being taken apart.
            if (element.classList.contains('iarf-mermaid')) continue;
        }
        walk(element, paste);
        cleanElement(element, paste);
    }
};

/**
 * Clean a pasted fragment. `isEmbedUrl` is the page's embed rule: an iframe it refuses is left
 * out. `pictures` names each picture that was left out (its alt text, empty when it has none).
 * Returns the input unchanged when there is no DOM to parse with, so a host without `DOMParser`
 * degrades to the editor's own filtering.
 */
export function cleanPastedHtml(
    html: string,
    isEmbedUrl: (src: string) => boolean,
): { html: string; pictures: string[] } {
    if (typeof html !== 'string' || html.trim() === '') return { html: '', pictures: [] };
    if (typeof DOMParser === 'undefined') return { html, pictures: [] };
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const paste: PasteState = { doc, isEmbedUrl, pictures: [] };
    walk(doc.body, paste);
    return { html: doc.body.innerHTML.trim(), pictures: paste.pictures };
}
