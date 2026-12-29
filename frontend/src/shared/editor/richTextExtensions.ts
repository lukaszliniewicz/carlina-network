/**
 * The shared rich-text editor's node and mark definitions, kept apart from the
 * React component so that the LMS page schema (and headless tests) build on the
 * same definitions. Everything here must stay free of React: the page schema
 * loads it in Node.
 *
 * Stored HTML depends on these settings (wrappers, classes, table styles), so a
 * change here changes what posts and LMS texts store. The LMS page vocabulary
 * (`wp-content/plugins/iarf-network/config/lms-page-vocabulary.json`) lists the
 * markup these extensions write; its test fails when the two drift apart.
 */
import { Node, mergeAttributes } from '@tiptap/core';
import StarterKit, { type StarterKitOptions } from '@tiptap/starter-kit';
import { TableCell, TableHeader, TableKit } from '@tiptap/extension-table';
import Link from '@tiptap/extension-link';
import Image from '@tiptap/extension-image';
import Mention, { type MentionOptions } from '@tiptap/extension-mention';
import { RichQuote } from '@/shared/components/RichQuote';
import MermaidNode from '@/shared/mermaid/MermaidNode';
import LocalTimeNode from '@/shared/time/LocalTimeNode';
import { EMBED_FRAME_SANDBOX, isTrustedEmbedSource } from '@/shared/security/trustedEmbeds';

export { RichQuote, MermaidNode, LocalTimeNode };

export const IframeNode = Node.create({
    name: 'iframe',
    group: 'block',
    atom: true,

    addAttributes() {
        return {
            src: { default: null },
            frameborder: { default: '0' },
            allowfullscreen: { default: true },
            allow: { default: null },
            class: { default: 'w-full h-full rounded-lg' },
        };
    },
    parseHTML() {
        return [
            {
                tag: 'iframe',
                getAttrs: (element) =>
                    isTrustedEmbedSource(element.getAttribute('src') ?? '') ? null : false,
            },
        ];
    },
    // The editor's frame runs sandboxed. Saved markup stays the renderHTML below, so the LMS
    // page vocabulary keeps listing the same attributes.
    addNodeView() {
        return ({ HTMLAttributes }) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'aspect-video w-full my-3 iarf-iframe-wrapper';
            const frame = document.createElement('iframe');
            const attributes: Record<string, unknown> = {
                ...HTMLAttributes,
                sandbox: EMBED_FRAME_SANDBOX,
            };
            for (const [name, value] of Object.entries(attributes)) {
                if (value !== null && value !== undefined && value !== false) {
                    frame.setAttribute(name, String(value));
                }
            }
            wrapper.append(frame);
            return { dom: wrapper };
        };
    },
    renderHTML({ HTMLAttributes }) {
        return [
            'div',
            { class: 'aspect-video w-full my-3 iarf-iframe-wrapper' },
            ['iframe', mergeAttributes(HTMLAttributes)],
        ];
    },
});

export const NetworkImage = Image.extend({
    addAttributes() {
        return {
            ...this.parent?.(),
            attachmentId: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-iarf-attachment-id'),
                renderHTML: (attributes) =>
                    attributes.attachmentId
                        ? { 'data-iarf-attachment-id': attributes.attachmentId }
                        : {},
            },
            mediaKind: {
                default: 'photo',
                parseHTML: (element) => element.getAttribute('data-iarf-media-kind') || 'photo',
                renderHTML: (attributes) => ({
                    'data-iarf-media-kind': attributes.mediaKind || 'photo',
                }),
            },
            viewerUrl: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-iarf-viewer-url'),
                renderHTML: (attributes) =>
                    attributes.viewerUrl ? { 'data-iarf-viewer-url': attributes.viewerUrl } : {},
            },
            downloadUrl: {
                default: null,
                parseHTML: (element) => element.getAttribute('data-iarf-download-url'),
                renderHTML: (attributes) =>
                    attributes.downloadUrl
                        ? { 'data-iarf-download-url': attributes.downloadUrl }
                        : {},
            },
        };
    },
});

/** StarterKit with the shared editor's settings; `overrides` narrows it (the page schema). */
export const richTextStarterKit = (overrides: Partial<StarterKitOptions> = {}) =>
    StarterKit.configure({
        link: false,
        ...overrides,
    });

// Stored cells name their spans even when they are 1. Tiptap leaves those out since 3.31.4, so saving a text would
// rewrite each of its tables. These cells keep writing what is stored.
const StoredTableCell = TableCell.extend({
    renderHTML({ HTMLAttributes }) {
        return ['td', mergeAttributes(this.options.HTMLAttributes, HTMLAttributes), 0];
    },
});

const StoredTableHeader = TableHeader.extend({
    renderHTML({ HTMLAttributes }) {
        return ['th', mergeAttributes(this.options.HTMLAttributes, HTMLAttributes), 0];
    },
});

export const richTextTable = () =>
    TableKit.extend({
        addExtensions() {
            return [...(this.parent?.() ?? []), StoredTableCell, StoredTableHeader];
        },
    }).configure({
        table: { renderWrapper: true, cellMinWidth: 100 },
        tableCell: false,
        tableHeader: false,
    });

export const richTextLink = () =>
    Link.configure({
        openOnClick: false,
        HTMLAttributes: {
            class: 'text-primary hover:underline',
        },
    });

export const richTextImage = () =>
    NetworkImage.configure({
        HTMLAttributes: {
            class: 'rounded-lg border border-gray-200 !max-w-full h-auto my-2',
        },
    });

export const richTextMention = (suggestion: Partial<MentionOptions>['suggestion']) =>
    Mention.configure({
        HTMLAttributes: {
            class: 'mention',
        },
        suggestion,
    });

/** The shared editor's full extension list, in its original order. */
export const createRichTextExtensions = ({
    mentionSuggestion,
    trailingNode = true,
}: {
    mentionSuggestion: Partial<MentionOptions>['suggestion'];
    trailingNode?: boolean;
}) => [
    richTextStarterKit(trailingNode ? {} : { trailingNode: false }),
    richTextTable(),
    RichQuote,
    IframeNode,
    MermaidNode,
    LocalTimeNode,
    richTextLink(),
    richTextImage(),
    richTextMention(mentionSuggestion),
];
