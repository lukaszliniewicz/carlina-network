import type { ActivityAttachment } from '@/types';

/** How long a post waits for a picture that is still being copied before it goes out without one. */
export const LINK_PICTURE_WAIT_MS = 5000;

/** A picture of a link preview, copied into the author's uploads. */
export interface LinkPreviewPicture {
    /** The address the preview gave for the picture. The copy was made from it. */
    sourceUrl: string;
    attachment: ActivityAttachment;
}

export type LinkPictureCopier = (sourceUrl: string) => Promise<ActivityAttachment>;

/** The address a picture is shown from, or null when there is no copy to show. */
export function pictureUrlOf(attachment: ActivityAttachment | null | undefined): string | null {
    const url = attachment?.url;
    return typeof url === 'string' && url !== '' ? url : null;
}

/** The attachment id of a picture, or null when the picture has none. */
export function pictureIdOf(attachment: ActivityAttachment | null | undefined): number | null {
    const id = Number(attachment?.attachment_id ?? attachment?.id);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/**
 * Asks the server for the copy in the background. The promise never rejects: a copy that
 * fails is simply no picture, and nobody sees an error for it.
 */
export function requestLinkPictureCopy(
    sourceUrl: string,
    copy: LinkPictureCopier,
): Promise<ActivityAttachment | null> {
    return Promise.resolve()
        .then(() => copy(sourceUrl))
        .then((attachment) => (pictureUrlOf(attachment) ? attachment : null))
        .catch(() => null);
}

/**
 * Waits for a copy for at most `waitMs`. A copy still under way after that is not used, so
 * the post goes out without a picture.
 */
export function waitForLinkPictureCopy(
    copy: Promise<ActivityAttachment | null>,
    waitMs: number = LINK_PICTURE_WAIT_MS,
): Promise<ActivityAttachment | null> {
    return new Promise((resolve) => {
        const timer = setTimeout(() => resolve(null), waitMs);
        void copy.then((attachment) => {
            clearTimeout(timer);
            resolve(attachment);
        });
    });
}

/**
 * A picture restored with a draft is kept only while its copy still exists. A copy cleaned up
 * since the draft was kept means no picture.
 */
export async function keepRestoredLinkPicture(
    picture: LinkPreviewPicture,
    isAvailable: (url: string) => Promise<boolean>,
): Promise<LinkPreviewPicture | null> {
    const url = pictureUrlOf(picture.attachment);
    if (!url) return null;
    return (await isAvailable(url)) ? picture : null;
}

/** Loads a picture from this site to see whether it is still there. */
export function isPictureAvailable(url: string, timeoutMs = 5000): Promise<boolean> {
    return new Promise((resolve) => {
        const image = new Image();
        const finish = (available: boolean) => {
            clearTimeout(timer);
            image.onload = null;
            image.onerror = null;
            resolve(available);
        };
        const timer = setTimeout(() => finish(false), timeoutMs);
        image.onload = () => finish(true);
        image.onerror = () => finish(false);
        image.src = url;
    });
}

export interface LinkCard {
    url: string;
    domain: string;
    title: string;
    description: string;
    /**
     * The copy's address, or null for a card without a picture. The preview's own picture
     * address is never put in a post, so readers of the post do not fetch it from the other site.
     */
    pictureUrl: string | null;
    /**
     * The copy's attachment id. The picture carries it as the editor's own pictures do, so the
     * server ties the picture to the post.
     */
    pictureId?: number | null;
}

const escapeAttribute = (value: string) =>
    value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

function pictureAttribute(card: LinkCard): string {
    const id = card.pictureId;
    return card.pictureUrl && typeof id === 'number' && Number.isSafeInteger(id) && id > 0
        ? ` data-iarf-attachment-id="${id}"`
        : '';
}

export function linkCardHtml(card: LinkCard): string {
    const picture = card.pictureUrl
        ? `
                        <div class="aspect-video w-full bg-gray-100 overflow-hidden relative">
                            <img src="${escapeAttribute(card.pictureUrl)}"${pictureAttribute(card)} class="absolute inset-0 w-full h-full object-cover transition-transform duration-500 group-hover/link:scale-105" alt="" />
                        </div>`
        : '';
    return `
                <div class="my-3 border border-gray-200 rounded-xl overflow-hidden hover:shadow-md transition-shadow group/link block no-underline bg-white w-full md:max-w-lg">
                    <a href="${card.url}" target="_blank" rel="noopener noreferrer" class="no-underline block text-inherit">
                        ${picture}
                        <div class="p-4 bg-white">
                            <div class="text-[10px] text-gray-500 uppercase font-bold mb-1 truncate tracking-wider">${card.domain}</div>
                            <div class="font-bold text-gray-900 leading-snug mb-2 group-hover/link:text-primary transition-colors">${card.title}</div>
                            ${card.description ? `<div class="text-xs text-gray-600 line-clamp-2 leading-relaxed">${card.description}</div>` : ''}
                        </div>
                    </a>
                </div>`;
}

/**
 * The content and attachments of a link post. The card's picture is written into the content
 * only. The attachments show below the text, so a picture listed there as well would show twice.
 */
export function linkPostPayload(
    text: string,
    card: LinkCard | null,
    attachments: ActivityAttachment[],
): { content: string; attachments: ActivityAttachment[] } {
    return {
        content: card ? text + linkCardHtml(card) : text,
        attachments: [...attachments],
    };
}
