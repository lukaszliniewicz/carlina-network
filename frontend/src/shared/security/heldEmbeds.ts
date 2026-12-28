import { __, sprintf } from '@/shared/i18n/wordpress';
import { playableVideoSrc, videoEmbedUrl } from '@/shared/utils/activityVideo';

/**
 * A frame from another site inside a text waits for a press: until then the reader's browser asks nothing of
 * that site. `holdEmbeds` writes a button in the frame's place, and one listener for the whole page puts the
 * frame back. Run it on HTML that has passed its policy, just before the HTML is shown.
 */
const HELD = 'data-iarf-held-embed';
const ATTRIBUTES = [
    'title',
    'allow',
    'allowfullscreen',
    'class',
    'sandbox',
    'referrerpolicy',
    'width',
    'height',
];

/** An https address of another site. Which sites a text may embed is the policy's decision, made before. */
const isOtherSite = (source: string): boolean => {
    try {
        const url = new URL(source);
        return url.protocol === 'https:' && url.origin !== window.location.origin;
    } catch {
        return false;
    }
};

const siteName = (source: string): string => {
    const host = new URL(source).hostname.toLowerCase();
    if (/(^|\.)youtube(-nocookie)?\.com$/.test(host)) return 'YouTube';
    if (/(^|\.)vimeo\.com$/.test(host)) return 'Vimeo';
    if (/(^|\.)google\.com$/.test(host)) return 'Google';
    return host;
};

/** The frame a button stands for, as the text had it, still without its address. */
const frameOf = (button: Element, doc: Document): HTMLIFrameElement => {
    const frame = doc.createElement('iframe');
    for (const name of ATTRIBUTES) {
        const value = button.getAttribute(`data-frame-${name}`);
        if (value !== null) frame.setAttribute(name, value);
    }
    return frame;
};

const startHeldEmbed = (event: MouseEvent) => {
    const button =
        event.target instanceof Element
            ? event.target.closest<HTMLButtonElement>(`button[${HELD}]`)
            : null;
    const source = button?.getAttribute(HELD) ?? '';
    if (!button || !isOtherSite(source)) return;
    event.preventDefault();
    const frame = frameOf(button, document);
    if (videoEmbedUrl(source)) {
        frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        frame.classList.add('iarf-started-video');
        frame.src = playableVideoSrc(source);
    } else {
        frame.src = source;
    }
    frame.tabIndex = -1;
    button.replaceWith(frame);
    frame.focus();
};

let listening = false;
const listen = () => {
    if (listening) return;
    listening = true;
    document.addEventListener('click', startHeldEmbed);
};

/**
 * The other way round, for a piece of a shown text that somebody quotes or copies: each button is the frame of
 * the text again. The result is what a member could have written, so it passes the policy of the place it goes to.
 */
export const releaseEmbeds = (html: string): string => {
    if (typeof document === 'undefined' || !html.includes(HELD)) return html;
    const template = document.createElement('template');
    template.innerHTML = html;
    template.content.querySelectorAll(`button[${HELD}]`).forEach((button) => {
        const frame = frameOf(button, template.content.ownerDocument);
        frame.setAttribute('src', button.getAttribute(HELD) ?? '');
        button.replaceWith(frame);
    });
    return template.innerHTML;
};

export const holdEmbeds = (html: string): string => {
    if (typeof document === 'undefined' || !/<iframe\b/i.test(html)) return html;
    const template = document.createElement('template');
    template.innerHTML = html;
    let held = false;
    template.content.querySelectorAll('iframe').forEach((frame) => {
        const source = frame.getAttribute('src') ?? '';
        if (!isOtherSite(source)) return;
        const site = siteName(source);
        const video = videoEmbedUrl(source) !== null;
        const title = frame.getAttribute('title')?.trim() ?? '';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'iarf-held-embed';
        button.setAttribute(HELD, source);
        for (const name of ATTRIBUTES) {
            const value = frame.getAttribute(name);
            if (value !== null) button.setAttribute(`data-frame-${name}`, value);
        }
        const mark = document.createElement('span');
        mark.className = 'iarf-held-embed-mark';
        mark.setAttribute('aria-hidden', 'true');
        const action = document.createElement('span');
        action.className = 'iarf-held-embed-action';
        action.textContent = video
            ? __('Play video', 'iarf-network')
            : __('Show content', 'iarf-network');
        const note = document.createElement('span');
        note.className = 'iarf-held-embed-note';
        note.textContent = sprintf(
            /* translators: %s: the name of the site a video or document in a text comes from, e.g. YouTube. */
            __('Loads from %s when you press', 'iarf-network'),
            site,
        );
        button.append(mark, action);
        if (title && title !== 'Video') {
            const name = document.createElement('span');
            name.className = 'iarf-held-embed-title';
            name.textContent = title;
            button.append(name);
        }
        button.append(note);
        frame.replaceWith(button);
        held = true;
    });
    if (!held) return html;
    listen();
    return template.innerHTML;
};
