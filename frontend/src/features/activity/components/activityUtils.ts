import type { MouseEvent } from 'react';
import type { ActivityAttachment } from '@/types';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { htmlToPlainText } from '@/shared/utils/plainText';
import { youtubeVideoId } from '@/shared/utils/activityVideo';

const settings = window.IARF_Settings || { user_id: 0, user_avatar: '' };
const ROOT = settings.app_root || '/network';

export interface ActivityHtmlContentBlock {
    id?: string | number;
    type: 'html';
    content: string;
}

export interface ActivityCollageContentBlock {
    id?: string | number;
    type: 'collage';
    images: ActivityAttachment[];
}

export interface ActivityYoutubeContentBlock {
    id?: string | number;
    type: 'youtube';
    videoId: string;
}

export type ActivityContentBlock =
    ActivityHtmlContentBlock | ActivityCollageContentBlock | ActivityYoutubeContentBlock;

export const getAutoTopicTitle = (htmlContent?: string): string => {
    if (!htmlContent) return __('Update', 'iarf-network');
    const text = htmlToPlainText(htmlContent);
    if (!text) return __('Media Attachment', 'iarf-network');
    const words = text.split(/\s+/);
    return words.slice(0, 8).join(' ') + (words.length > 8 ? '...' : '');
};

/**
 * The Network page for a group or member address on this site, which has BuddyPress's default
 * directory paths. Any other address, including a group on another service, gives ''.
 */
const directoryPageHref = (href: string): string => {
    let url: URL;
    try {
        url = new URL(href, window.location.origin);
    } catch {
        return '';
    }
    if (url.origin !== window.location.origin || url.search || url.hash) return '';
    const match = /^\/(groups|members)\/([^/]+)\/?$/.exec(url.pathname);
    return match ? `${ROOT}/${match[1]}/${match[2]}` : '';
};

export const rewriteLinks = (html: string): string => {
    if (!html) return '';
    return html.replace(/href="([^"]*)"/g, (whole, href: string) => {
        const page = directoryPageHref(href);
        return page ? `href="${page}"` : whole;
    });
};

const getInternalNetworkPath = (href: string) => {
    try {
        const url = new URL(href, window.location.origin);
        const root = ROOT.replace(/\/+$/, '') || '/network';
        const path = url.pathname.replace(/\/+$/, '') || '/';

        if (url.origin !== window.location.origin) return '';
        if (path !== root && !path.startsWith(`${root}/`)) return '';

        return `${url.pathname}${url.search}${url.hash}`;
    } catch {
        return '';
    }
};

export const handleInternalNetworkLinkClick = (
    event: MouseEvent<HTMLElement>,
    navigate: (path: string) => void,
): boolean => {
    const target = event.target as Element | null;
    const anchor = target?.closest?.('a') as HTMLAnchorElement | null;

    // A link that already acted (a router link), and a click that asks for a new tab or window, are left alone.
    if (event.defaultPrevented || event.button !== 0) return false;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (!anchor) return false;
    if (anchor.target && anchor.target !== '_self') return false;
    if (anchor.hasAttribute('download')) return false;

    const path = getInternalNetworkPath(anchor.href || anchor.getAttribute('href') || '');
    if (!path) return false;

    event.preventDefault();
    event.stopPropagation();
    navigate(path);
    return true;
};

/** The widest image, by the width its markup gives, that still counts as a thumbnail. */
const INLINE_THUMBNAIL_MAX_WIDTH = 240;

/** The longest line that still reads as an author line rather than a summary. */
const RECOMMENDATION_BYLINE_MAX_LENGTH = 120;

/**
 * The labels the Recommend dialog writes into a post (PostUpdateModal). The post keeps them in
 * English; each reader sees theirs.
 */
const recommendationLabel = (label: string): string => {
    // The post keeps the short name the organisation had when it was written.
    const library = /^Recommended from the (.+) Library$/.exec(label);
    if (library) {
        return sprintf(
            /* translators: %s: short name of the organisation. */
            __('Recommended from the %s Library', 'iarf-network'),
            library[1],
        );
    }
    switch (label) {
        case 'Recommended book':
            return __('Recommended book', 'iarf-network');
        case 'Recommended article':
            return __('Recommended article', 'iarf-network');
        case 'Recommended video':
            return __('Recommended video', 'iarf-network');
        default:
            return label;
    }
};

/**
 * A recommendation is stored in the post as a cover paragraph and a blockquote: the label, the
 * linked title, then an author line and a summary when there are any (PostUpdateModal). Shown
 * here as one card, so posts already written follow the design. Anything else stays as written.
 */
const shapeRecommendationCards = (body: HTMLElement): void => {
    body.querySelectorAll(':scope > blockquote').forEach((quote) => {
        const paragraphs = Array.from(quote.children);
        if (paragraphs.length < 2 || paragraphs.some((child) => child.tagName !== 'P')) return;
        const [labelParagraph, titleParagraph, ...details] = paragraphs;
        const label = (labelParagraph.textContent || '').trim();
        const strong = labelParagraph.querySelector(':scope > strong');
        if (!/^Recommended\b/.test(label) || (strong?.textContent || '').trim() !== label) return;
        const link = titleParagraph.querySelector('a[href]');
        if (
            !link ||
            (titleParagraph.textContent || '').trim() !== (link.textContent || '').trim()
        ) {
            return;
        }

        const doc = quote.ownerDocument;
        const card = doc.createElement('div');
        card.className = 'iarf-recommendation-card';

        const previous = quote.previousElementSibling;
        const image = previous?.firstElementChild;
        const width = Number(image?.getAttribute('width'));
        if (
            previous?.tagName === 'P' &&
            previous.childElementCount === 1 &&
            image?.tagName === 'IMG' &&
            !(previous.textContent || '').trim() &&
            width > 0 &&
            width <= INLINE_THUMBNAIL_MAX_WIDTH
        ) {
            image.classList.add('iarf-recommendation-cover');
            card.append(image);
            previous.remove();
        }

        const text = doc.createElement('div');
        text.className = 'iarf-recommendation-body';
        labelParagraph.className = 'iarf-recommendation-label';
        labelParagraph.textContent = recommendationLabel(label);
        titleParagraph.className = 'iarf-recommendation-title';
        text.append(labelParagraph, titleParagraph);
        details.forEach((paragraph, index) => {
            // With two lines the first is the author; one line is the author when short and
            // not a sentence, else the summary.
            const line = (paragraph.textContent || '').trim();
            const byline =
                details.length > 1
                    ? index === 0
                    : line.length <= RECOMMENDATION_BYLINE_MAX_LENGTH && !/[.!?…]$/.test(line);
            paragraph.className = byline
                ? 'iarf-recommendation-byline'
                : 'iarf-recommendation-summary';
            text.append(paragraph);
        });
        card.append(text);
        quote.replaceWith(card);
    });
};

export const processContent = (htmlContent: string): ActivityContentBlock[] => {
    if (!htmlContent) return [];

    const parser = new DOMParser();
    const doc = parser.parseFromString(htmlContent, 'text/html');
    shapeRecommendationCards(doc.body);
    const nodes = Array.from(doc.body.childNodes);

    const blocks: ActivityContentBlock[] = [];
    let currentHtml = '';
    let imageBatch: ActivityAttachment[] = [];

    const flushHtml = () => {
        if (currentHtml) {
            blocks.push({ type: 'html', content: currentHtml });
            currentHtml = '';
        }
    };

    const flushImages = () => {
        if (imageBatch.length > 0) {
            blocks.push({ type: 'collage', images: [...imageBatch] });
            imageBatch = [];
        }
    };

    const serializeImage = (image: HTMLImageElement): ActivityAttachment => {
        const mediaKind: ActivityAttachment['media_kind'] =
            image.dataset.iarfMediaKind === 'diagram' || /\.svg(?:$|[?#])/i.test(image.src)
                ? 'diagram'
                : 'photo';

        return {
            url: image.src,
            original_url: image.dataset.iarfViewerUrl || image.src,
            viewer_url: image.dataset.iarfViewerUrl || image.src,
            download_url: image.dataset.iarfDownloadUrl || image.dataset.iarfViewerUrl || image.src,
            attachment_id: Number(image.dataset.iarfAttachmentId) || 0,
            media_kind: mediaKind,
            type: mediaKind === 'diagram' ? 'image/svg+xml' : 'image/*',
            name: image.alt || (mediaKind === 'diagram' ? __('Diagram', 'iarf-network') : ''),
            alt_text: image.alt || '',
            caption: image.title || '',
            width: Number(image.getAttribute('width')) || undefined,
            height: Number(image.getAttribute('height')) || undefined,
        };
    };

    // A small width in the markup marks a thumbnail the author placed in the text. It stays in
    // the text at that size; a photograph is enlarged. (A recommendation's cover is in its card.)
    const keepThumbnails = (images: HTMLImageElement[]): boolean => {
        const declared = images.every((image) => {
            const width = Number(image.getAttribute('width'));
            return width > 0 && width <= INLINE_THUMBNAIL_MAX_WIDTH;
        });
        if (declared) images.forEach((image) => image.classList.add('iarf-inline-thumbnail'));
        return declared;
    };

    const getImageData = (node: ChildNode): ActivityAttachment[] | null => {
        if (!(node instanceof Element)) return null;
        if (node.tagName === 'IMG') {
            if (keepThumbnails([node as HTMLImageElement])) return null;
            return [serializeImage(node as HTMLImageElement)];
        }

        if (['P', 'DIV', 'FIGURE'].includes(node.tagName)) {
            const clone = node.cloneNode(true) as Element;
            const imgs = clone.querySelectorAll<HTMLImageElement>('img');

            clone.querySelectorAll('img').forEach((i) => i.remove());
            const remainingText = clone.textContent.trim();

            if (imgs.length > 0 && remainingText.length === 0) {
                if (keepThumbnails(Array.from(node.querySelectorAll<HTMLImageElement>('img')))) {
                    return null;
                }
                return Array.from(imgs).map((img) => serializeImage(img));
            }
        }
        return null;
    };

    const getYoutubeId = (node: ChildNode): string | null => {
        if (!(node instanceof Element)) return null;
        if (node.tagName === 'IFRAME') {
            return youtubeVideoId((node as HTMLIFrameElement).src);
        }
        if (['P', 'DIV', 'FIGURE'].includes(node.tagName)) {
            const iframes = node.querySelectorAll('iframe');
            if (iframes.length === 1 && (node.textContent || '').trim() === '') {
                return youtubeVideoId(iframes[0].src);
            }
        }
        return null;
    };

    nodes.forEach((node) => {
        if (node.nodeType === Node.TEXT_NODE && !(node.textContent || '').trim()) {
            if (imageBatch.length > 0) return;
            currentHtml += node.textContent || '';
            return;
        }

        const ytId = getYoutubeId(node);
        if (ytId) {
            flushHtml();
            flushImages();
            blocks.push({ type: 'youtube', videoId: ytId });
            return;
        }

        const imgs = getImageData(node);

        if (imgs) {
            flushHtml();
            imageBatch.push(...imgs);
        } else {
            flushImages();
            if (node.nodeType === Node.TEXT_NODE) {
                currentHtml += node.textContent || '';
            } else {
                currentHtml += (node as Element).outerHTML;
            }
        }
    });

    flushHtml();
    flushImages();

    return blocks;
};
