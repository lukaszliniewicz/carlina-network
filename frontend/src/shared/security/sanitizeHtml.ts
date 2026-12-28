import DOMPurify from 'dompurify';
import { __ } from '@/shared/i18n/wordpress';
import { EMBED_FRAME_SANDBOX, TRUSTED_EMBED_HOSTS } from '@/shared/security/trustedEmbeds';

export type HtmlPolicy = 'inline' | 'rich' | 'svg';

const isTrustedEmbedUrl = (value: string): boolean => {
    if (!value || typeof window === 'undefined') return false;

    try {
        const url = new URL(value, window.location.origin);
        if (url.origin === window.location.origin) return true;
        return url.protocol === 'https:' && TRUSTED_EMBED_HOSTS.has(url.hostname.toLowerCase());
    } catch {
        return false;
    }
};

const hardenRichHtml = (html: string): string => {
    if (typeof document === 'undefined') return html;

    const template = document.createElement('template');
    template.innerHTML = html;

    template.content.querySelectorAll('a[target="_blank"]').forEach((anchor) => {
        anchor.setAttribute('rel', 'noopener noreferrer');
    });

    // Keep semantic tables intact inside a keyboard-scrollable viewport, including
    // older posts and imported HTML that do not carry the editor's wrapper.
    template.content.querySelectorAll('table').forEach((table) => {
        let wrapper = table.parentElement;
        if (!wrapper?.classList.contains('tableWrapper')) {
            wrapper = document.createElement('div');
            wrapper.className = 'tableWrapper';
            table.replaceWith(wrapper);
            wrapper.append(table);
        }
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute(
            'aria-label',
            __('Table; scroll horizontally to see more columns', 'iarf-network'),
        );
        wrapper.setAttribute('tabindex', '0');
    });

    template.content.querySelectorAll('img').forEach((image) => {
        image.setAttribute('loading', 'lazy');
        image.setAttribute('decoding', 'async');
    });

    template.content.querySelectorAll('iframe').forEach((frame) => {
        const source = frame.getAttribute('src') || '';
        if (!isTrustedEmbedUrl(source)) {
            frame.remove();
            return;
        }

        frame.setAttribute('sandbox', EMBED_FRAME_SANDBOX);
        frame.setAttribute('loading', 'lazy');
        frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
    });

    return template.innerHTML;
};

export const sanitizeHtml = (value: unknown, policy: HtmlPolicy = 'rich'): string => {
    const html = String(value ?? '');

    if (policy === 'svg') {
        return String(
            DOMPurify.sanitize(html, {
                USE_PROFILES: { svg: true, svgFilters: true },
                FORBID_TAGS: ['foreignObject', 'script'],
            }),
        );
    }

    if (policy === 'inline') {
        return String(
            DOMPurify.sanitize(html, {
                ALLOWED_TAGS: ['a', 'b', 'br', 'em', 'i', 'span', 'strong', 'u'],
                ALLOWED_ATTR: ['aria-label', 'class', 'href', 'rel', 'target', 'title'],
            }),
        );
    }

    const sanitized = String(
        DOMPurify.sanitize(html, {
            ADD_TAGS: ['iframe'],
            ADD_ATTR: [
                'allow',
                'allowfullscreen',
                'data-iarf-attachment-id',
                'data-iarf-media-kind',
                'data-iarf-viewer-url',
                'frameborder',
                'loading',
                'referrerpolicy',
                'sandbox',
            ],
            FORBID_TAGS: [
                'base',
                'button',
                'embed',
                'form',
                'input',
                'link',
                'meta',
                'object',
                'option',
                'script',
                'select',
                'textarea',
            ],
        }),
    );

    return hardenRichHtml(sanitized);
};
