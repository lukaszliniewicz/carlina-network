import { __, sprintf } from '@/shared/i18n/wordpress';
import type { SeekPlan } from './courseTexts';

/**
 * Display work on a text that `sanitizePageHtml` has already cleaned. It only edits that DOM:
 * nothing from outside the text enters it except the addresses and controls made here.
 */
export interface TextLinkResolvers {
    /** What a recording time does (decided by `planSeek`). */
    seek: (seconds: string | null, slot: string | null) => SeekPlan;
    /** The app path a recording time opens when it is not played in place. */
    seekHref: (plan: Extract<SeekPlan, { kind: 'open' }>) => string;
    /** The document address of an app path (under a language prefix, the prefixed one). */
    documentHref: (path: string) => string;
    /** Where a material reference leads, or null to keep the address stored with it. */
    material: (
        resourceId: string | null,
        page: string | null,
    ) => { url: string; newTab: boolean } | null;
}

const SVG_NS = 'http://www.w3.org/2000/svg';

/** The link icon of the shared icon set (Lucide `Link`), drawn here because the text is HTML. */
const linkIcon = (): SVGSVGElement => {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    for (const d of [
        'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71',
        'M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71',
    ]) {
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', d);
        svg.append(path);
    }
    return svg;
};

/** The enlarge icon of the shared icon set (Lucide `Maximize2`). */
const enlargeIcon = (): SVGSVGElement => {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    for (const d of ['M15 3h6v6', 'M9 21H3v-6', 'M21 3l-7 7', 'M3 21l7-7']) {
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', d);
        svg.append(path);
    }
    return svg;
};

const keepRel = (link: HTMLAnchorElement) => {
    const rel = new Set((link.getAttribute('rel') || '').split(/\s+/).filter(Boolean));
    rel.add('noopener');
    rel.add('noreferrer');
    link.setAttribute('rel', [...rel].join(' '));
};

export function prepareTextHtml(
    sanitized: string,
    resolvers: TextLinkResolvers,
    /** Levels the body's headings sit below the page's outline, read in place under a title. */
    headingOffset = 0,
): string {
    if (typeof document === 'undefined' || sanitized === '') return sanitized;
    const template = document.createElement('template');
    template.innerHTML = sanitized;
    const root = template.content;

    // Read in place, the text's title is a section heading of the session's page: its own
    // headings follow it in the outline assistive technology reads (lessons plan, P1b).
    if (headingOffset > 0)
        root.querySelectorAll<HTMLHeadingElement>('h1, h2, h3, h4, h5, h6').forEach((heading) => {
            const level = Number(heading.tagName.slice(1));
            heading.setAttribute('aria-level', String(Math.min(6, level + headingOffset)));
        });

    root.querySelectorAll<HTMLAnchorElement>('a.iarf-lms-seek').forEach((link) => {
        const plan = resolvers.seek(
            link.getAttribute('data-iarf-seek'),
            link.getAttribute('data-iarf-slot'),
        );
        if (plan.kind === 'plain') {
            // Without a recording the time is plain text.
            const span = document.createElement('span');
            span.className = 'iarf-lms-seek-plain';
            span.append(...Array.from(link.childNodes));
            link.replaceWith(span);
            return;
        }
        const label = (link.textContent || '').replace(/\s+/g, ' ').trim();
        link.removeAttribute('target');
        link.setAttribute('data-iarf-seek-plan', plan.kind);
        // The href is the document address; the app moves by the path it was made from.
        if (plan.kind === 'open') {
            const path = resolvers.seekHref(plan);
            link.setAttribute('data-iarf-seek-to', path);
            link.setAttribute('href', resolvers.documentHref(path));
        } else {
            link.removeAttribute('data-iarf-seek-to');
            link.setAttribute('href', '#recording');
        }
        link.setAttribute(
            'aria-label',
            sprintf(
                /* translators: %s: a time in the recording, as the text gives it, e.g. 09:42. */
                __('Play the recording from %s', 'iarf-network'),
                label,
            ),
        );
    });

    root.querySelectorAll<HTMLAnchorElement>('a.iarf-lms-material').forEach((link) => {
        const target = resolvers.material(
            link.getAttribute('data-iarf-resource-id'),
            link.getAttribute('data-iarf-page'),
        );
        if (target) link.setAttribute('href', target.url);
        if (!target || target.newTab) {
            link.setAttribute('target', '_blank');
            keepRel(link);
        } else {
            link.removeAttribute('target');
        }
    });

    root.querySelectorAll<HTMLAnchorElement>('a[target="_blank"]').forEach(keepRel);

    // The same display hardening as embeds in posts; the vocabulary already limits their hosts.
    root.querySelectorAll<HTMLIFrameElement>('iframe').forEach((frame) => {
        frame.setAttribute(
            'sandbox',
            'allow-downloads allow-forms allow-popups allow-presentation allow-same-origin allow-scripts',
        );
        frame.setAttribute('loading', 'lazy');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
    });

    // Figures (P6): one the reader may see gets a visible way to open it larger, which a phone
    // needs; one they may not (removed, or not theirs to see) says so where it stood.
    root.querySelectorAll<HTMLElement>('figure.iarf-figure').forEach((figure) => {
        const image = figure.querySelector('img');
        if (!image) return;
        const alt = (image.getAttribute('alt') || '').trim();
        if (image.hasAttribute('data-iarf-missing') || !image.getAttribute('src')) {
            const missing = document.createElement('div');
            missing.className = 'iarf-figure-missing';
            missing.setAttribute('role', 'img');
            missing.setAttribute(
                'aria-label',
                alt
                    ? sprintf(
                          /* translators: %s: the image's description (its alternative text). */
                          __('Image not available: %s', 'iarf-network'),
                          alt,
                      )
                    : __('Image not available', 'iarf-network'),
            );
            missing.textContent = __('This image is not available.', 'iarf-network');
            image.replaceWith(missing);
            return;
        }
        image.setAttribute('loading', 'lazy');
        image.setAttribute('decoding', 'async');
        const open = document.createElement('button');
        open.type = 'button';
        open.className = 'iarf-figure-open';
        open.setAttribute('data-iarf-figure-open', '');
        open.setAttribute(
            'aria-label',
            alt
                ? sprintf(
                      /* translators: %s: the image's description (its alternative text). */
                      __('Enlarge the image: %s', 'iarf-network'),
                      alt,
                  )
                : __('Enlarge the image', 'iarf-network'),
        );
        open.append(enlargeIcon());
        figure.append(open);
    });

    // "Copy a link" sits beside the heading, not in it, so the heading's name stays its title.
    // The id stays on the heading: the outline and addresses lead to it.
    root.querySelectorAll<HTMLHeadingElement>('h2[id], h3[id], h4[id]').forEach((heading) => {
        if (!heading.id.trim()) return;
        const row = document.createElement('div');
        row.className = `course-text-heading course-text-heading-${heading.tagName.slice(1)}`;
        heading.replaceWith(row);
        row.append(heading);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'course-text-anchor';
        button.setAttribute('data-copy-heading', heading.id);
        button.setAttribute(
            'aria-label',
            sprintf(
                /* translators: %s: a heading in the text. */
                __('Copy a link to “%s”', 'iarf-network'),
                (heading.textContent || '').replace(/\s+/g, ' ').trim(),
            ),
        );
        button.append(linkIcon());
        row.append(button);
    });

    return template.innerHTML;
}
