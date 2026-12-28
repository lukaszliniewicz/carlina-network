import { __, sprintf } from '../i18n/wordpress.ts';

// Stands for the member's name inside the translated sentence. The sentence is split there, so the
// name goes in as text and is never read as markup.
const NAME_MARK = '\uE000';

const memberName = (authorName: string | null | undefined): string =>
    authorName?.trim() ? authorName : __('Member', 'iarf-network');

const textElement = (doc: Document, tag: 'span' | 'strong', text: string): HTMLElement => {
    const element = doc.createElement(tag);
    element.textContent = text;
    return element;
};

// The whole sentence is translated at once; the name is the only part a translator cannot move.
const nameSentence = (): { before: string; after: string } => {
    const sentence = sprintf(
        /* translators: %s: the name of the member whose message is quoted. */
        __('%s wrote:', 'iarf-network'),
        NAME_MARK,
    );
    const parts = sentence.split(NAME_MARK);
    return { before: parts[0] ?? '', after: parts.slice(1).join('') };
};

/** The heading of a quoted post or reply in the editor: the name in bold, the sentence around it. */
export const quoteBlockHeader = (
    doc: Document,
    authorName: string | null | undefined,
): HTMLElement => {
    const { before, after } = nameSentence();
    const header = doc.createElement('div');
    header.className = 'iarf-quote-header';
    header.setAttribute('contenteditable', 'false');
    if (before) header.append(textElement(doc, 'span', before));
    header.append(textElement(doc, 'strong', memberName(authorName)));
    if (after) header.append(textElement(doc, 'span', after));
    return header;
};

/** The heading of a quoted reply in a chat message: the whole sentence in bold, as it has always shown. */
export const chatQuoteHeading = (
    doc: Document,
    authorName: string | null | undefined,
): HTMLElement => {
    const { before, after } = nameSentence();
    return textElement(doc, 'strong', `${before}${memberName(authorName)}${after}`);
};

/**
 * Stored quotes carry the author's name and not the words of their heading, so the heading is written
 * when the text is shown, in the reader's language. A quote stored with its heading already keeps it.
 */
export const addQuoteHeadings = (html: string): string => {
    if (!/data-activity-id|iarf-chat-quote/.test(html) || typeof DOMParser === 'undefined') {
        return html;
    }
    const doc = new DOMParser().parseFromString(html, 'text/html');
    doc.body.querySelectorAll<HTMLElement>('blockquote[data-activity-id]').forEach((quote) => {
        if (quote.querySelector(':scope > .iarf-quote-header')) return;
        quote.prepend(quoteBlockHeader(doc, quote.getAttribute('data-author')));
    });
    doc.body.querySelectorAll<HTMLElement>('.iarf-chat-quote[data-author]').forEach((quote) => {
        quote.prepend(
            chatQuoteHeading(doc, quote.getAttribute('data-author')),
            doc.createElement('br'),
        );
    });
    return doc.body.innerHTML;
};
