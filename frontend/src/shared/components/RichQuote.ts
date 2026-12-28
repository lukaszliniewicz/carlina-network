import { Node, mergeAttributes } from '@tiptap/core';
import { quoteBlockHeader } from './quoteHeading.ts';

const escapeAttribute = (value: unknown) =>
    String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');

/**
 * The markup a quoted post is inserted as. The author is stored and the heading is not: it is written
 * from the author's name when the quote is shown, so it reads in the reader's language.
 */
export const richQuoteMarkup = (
    htmlContent: string,
    authorName: string | null | undefined,
    activityId: string | number,
): string => {
    const author = authorName ? ` data-author="${escapeAttribute(authorName)}"` : '';
    return `<blockquote data-activity-id="${escapeAttribute(activityId)}"${author}>${htmlContent}</blockquote>`;
};

export const RichQuote = Node.create({
    name: 'richQuote',

    priority: 1000,

    group: 'block',
    content: 'block+',
    defining: true,

    addAttributes() {
        return {
            activityId: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-activity-id'),
                renderHTML: (attributes) => {
                    return { 'data-activity-id': attributes.activityId };
                },
            },
            authorName: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-author'),
                renderHTML: (attributes) => {
                    return { 'data-author': attributes.authorName };
                },
            },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'blockquote[data-activity-id].iarf-rich-quote',
                contentElement: '.iarf-quote-content',
            },
            {
                tag: 'blockquote[data-activity-id]',
            },
        ];
    },

    renderHTML({ HTMLAttributes }) {
        return [
            'blockquote',
            mergeAttributes(this.options.HTMLAttributes, HTMLAttributes, {
                class: 'iarf-rich-quote',
            }),
            ['div', { class: 'iarf-quote-content' }, 0],
        ];
    },

    // The heading is drawn here for editing and is not part of the stored markup.
    addNodeView() {
        return ({ node: initial }) => {
            let node = initial;
            let headerAuthor: unknown = undefined;
            let headerDrawn = false;
            const dom = document.createElement('blockquote');
            dom.className = 'iarf-rich-quote';
            const content = document.createElement('div');
            content.className = 'iarf-quote-content';
            dom.append(content);

            const paintHeader = () => {
                const author: unknown = node.attrs.authorName;
                if (headerDrawn && author === headerAuthor) return;
                headerAuthor = author;
                headerDrawn = true;
                dom.querySelector(':scope > .iarf-quote-header')?.remove();
                dom.prepend(quoteBlockHeader(document, typeof author === 'string' ? author : null));
            };
            paintHeader();

            return {
                dom,
                contentDOM: content,
                update(updated) {
                    if (updated.type !== node.type) return false;
                    node = updated;
                    paintHeader();
                    return true;
                },
            };
        };
    },
});
