import {
    convertLocalTimeCommandsToHtml,
    localTimeFromElement,
    localTimeToCommand,
} from '../../shared/time/localTime.ts';
import { __ } from '../../shared/i18n/wordpress.ts';
import { htmlToPlainText } from '../../shared/utils/plainText.ts';
import type { MessageAttachment } from '@/types';
import type { ChatAttachment } from './useChatAttachmentUpload';

export const attachmentUrl = (attachment: MessageAttachment) =>
    attachment.url || attachment.original_url || attachment.download_url || '';
import type { ChatReplyContext } from './chatDraftStore';
export const toOptimisticMessageAttachment = (attachment: ChatAttachment): MessageAttachment => ({
    attachment_id: attachment.attachmentId || 0,
    name: attachment.name,
    mime_type: attachment.type,
    media_type:
        attachment.type.startsWith('image/') || attachment.type === 'image'
            ? 'image'
            : attachment.type.startsWith('video/')
              ? 'video'
              : 'file',
    status: 'ready',
    url: attachment.url,
    original_url: attachment.url,
});

// Typed text and names are plain text: they are escaped before they become
// markup, so `<anna@example.org>` and `a<b` reach the thread as typed. Stored
// replies are already markup and are not escaped again.
const escapeText = (value: string) =>
    value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

const escapeAttribute = (value: string) =>
    escapeText(value).replace(/"/g, '&quot;').replace(/'/g, '&#39;');

export const constructMessageHtml = (
    text: string,
    replyData: ChatReplyContext | null,
    attachData: ChatAttachment | null,
) => {
    let finalMessage = convertLocalTimeCommandsToHtml(escapeText(text || ''));

    if (replyData) {
        const cleanContent = replyData.content
            .replace(/<div style="border-left:.*?<\/div>/s, '')
            .trim();
        // The heading is written when the reply is shown, from the author's name, so it reads in the reader's language.
        const quoteHtml = `<div style="border-left: 4px solid #e5e7eb; padding-left: 10px; margin-bottom: 10px; font-style: italic; font-size: 0.9em;" class="iarf-chat-quote" data-author="${escapeAttribute(replyData.name)}">${cleanContent}</div>`;
        finalMessage = quoteHtml + (finalMessage || '');
    }

    if (attachData?.legacy) {
        if (attachData.type === 'image') {
            finalMessage += `<br><br><img loading="lazy" decoding="async" src="${escapeAttribute(attachData.url)}" alt="${escapeAttribute(attachData.name)}" width="300" class="rounded-lg border border-gray-200 cursor-pointer" />`;
        } else {
            finalMessage += `<br><br><a href="${escapeAttribute(attachData.url)}" target="_blank" class="underline font-medium">📎 ${escapeText(attachData.name)}</a>`;
        }
    }
    return finalMessage;
};

export type MessageForEdit = {
    text: string;
    replyingTo: ChatReplyContext | null;
    legacyAttachment: ChatAttachment | null;
};

/**
 * Reads a stored message back into the composer. The markup is read as the browser reads it, so the
 * text is what the member typed: emoji, paragraph breaks, apostrophes and links come back unchanged,
 * and constructMessageHtml stores the same markup again. Rendered HTML is not read here, because the
 * display filters have already changed it. A structured attachment is passed in by the caller, so its
 * legacy markup is kept in the text only in that case.
 */
export const readMessageForEdit = (
    markup: string,
    hasStructuredAttachment: boolean,
): MessageForEdit => {
    const doc = new DOMParser().parseFromString(markup, 'text/html');
    const body = doc.body;

    let replyingTo: ChatReplyContext | null = null;
    const quote = body.querySelector<HTMLElement>('div[style*="border-left"]');
    if (quote) {
        // A reply stored with its author has no heading in its markup. One stored before has its
        // heading in English, and that heading is read back as it was written.
        const content = quote.cloneNode(true) as HTMLElement;
        let name: string;
        if (quote.hasAttribute('data-author')) {
            name = quote.getAttribute('data-author') ?? '';
        } else {
            const heading = content.querySelector('strong');
            const nameMatch = heading?.textContent?.match(/^(.*?) wrote:$/);
            name = nameMatch ? nameMatch[1] : __('Unknown', 'iarf-network');
            heading?.remove();
            content.querySelector('br')?.remove();
        }
        replyingTo = { name, content: content.innerHTML.trim() };
        quote.remove();
    }

    body.querySelectorAll('time.iarf-local-time').forEach((element) => {
        const localTime = localTimeFromElement(element);
        if (localTime) element.replaceWith(doc.createTextNode(localTimeToCommand(localTime)));
    });

    let legacyAttachment: ChatAttachment | null = null;
    if (!hasStructuredAttachment) {
        const img = body.querySelector<HTMLImageElement>('img:not(.wp-smiley)');
        const fileLink = Array.from(body.querySelectorAll('a')).find((a) =>
            (a.textContent ?? '').includes('📎'),
        );
        if (img) {
            legacyAttachment = { type: 'image', url: img.src, name: img.alt, legacy: true };
            img.remove();
        } else if (fileLink) {
            legacyAttachment = {
                type: 'file',
                url: fileLink.href,
                name: (fileLink.textContent ?? '').replace('📎 ', ''),
                legacy: true,
            };
            fileLink.remove();
        }
    }

    return {
        text: (body.textContent ?? '').trim(),
        replyingTo,
        legacyAttachment,
    };
};

/**
 * The markup an edit starts from: the stored markup of the member's own message, which the server
 * sends as `raw`, or else the rendered text of the message.
 */
export const editSourceOf = (message: {
    message?: string | { rendered?: string; raw?: string };
}): string => {
    const value = message.message;
    if (typeof value === 'string') return value;
    if (typeof value?.raw === 'string') return value.raw;
    return value?.rendered ?? '';
};

/**
 * A quoted message as the reply banner shows it. The rendered text has its entities, such as the
 * typographic apostrophe, and its emoji as images; the banner shows the decoded text and the emoji
 * as the characters they stand for.
 */
export const quotedPlainText = (html: string): string => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    doc.body.querySelectorAll('img').forEach((img) => {
        img.replaceWith(doc.createTextNode(img.getAttribute('alt') ?? ''));
    });
    return htmlToPlainText(doc.body.innerHTML);
};
