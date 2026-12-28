/**
 * Headless schema of an LMS text (course page): the shared editor's nodes minus
 * images, mentions and the notification audience, plus figures, recording times,
 * material references, superscript and subscript, and h2-h4 headings that keep
 * the `id` the server writes. No React: tests load it in Node, and the page
 * editor (P4) builds on it.
 *
 * What this schema writes is what `config/lms-page-vocabulary.json` allows and
 * the PHP normaliser accepts; `tests/lms-page-vocabulary.test.mjs` and fixture
 * `tests/fixtures/lms-page/fixture.html` hold the three in step.
 */
import { Editor, Extension, Mark, mergeAttributes, Node, type Content } from '@tiptap/core';
import Subscript from '@tiptap/extension-subscript';
import Superscript from '@tiptap/extension-superscript';
import {
    IframeNode,
    LocalTimeNode,
    MermaidNode,
    RichQuote,
    richTextLink,
    richTextStarterKit,
    richTextTable,
} from '@/shared/editor/richTextExtensions';
import { isPageEmbedUrl } from '@/shared/security/sanitizePageHtml';

export const PAGE_HEADING_LEVELS = [2, 3, 4] as const;

const SEEK_SECONDS = /^[0-9]{1,6}$/;
const POSITIVE_ID = /^[1-9][0-9]{0,19}$/;
const PAGE_NUMBER = /^[1-9][0-9]{0,5}$/;
const SLOT_ID = /^[1-9][0-9]{0,19}$/;

const matching = (value: string | null, pattern: RegExp) =>
    value !== null && pattern.test(value) ? value : null;

/** Headings keep their `id`; the server discards authors' ids and writes its own. */
export const PageHeadingIds = Extension.create({
    name: 'pageHeadingIds',

    addGlobalAttributes() {
        return [
            {
                types: ['heading'],
                attributes: {
                    id: {
                        default: null,
                        parseHTML: (element) => element.getAttribute('id') || null,
                        renderHTML: (attributes) => (attributes.id ? { id: attributes.id } : {}),
                    },
                },
            },
        ];
    },
});

/**
 * Recording time: `<a class="iarf-lms-seek" data-iarf-seek="582" href="#recording">09:42</a>`,
 * optionally with `data-iarf-slot` naming the time slot whose recording it points into.
 * A dedicated mark rather than a Link variant: it carries no Link classes, target or rel,
 * and cannot nest inside a link.
 */
export const LmsSeekMark = Mark.create({
    name: 'lmsSeek',
    priority: 1000,
    inclusive: false,
    excludes: 'link lmsSeek lmsMaterial',

    addAttributes() {
        return {
            seek: {
                default: null,
                parseHTML: (element) =>
                    matching(element.getAttribute('data-iarf-seek'), SEEK_SECONDS),
                renderHTML: () => ({}),
            },
            slot: {
                default: null,
                parseHTML: (element) => matching(element.getAttribute('data-iarf-slot'), SLOT_ID),
                renderHTML: () => ({}),
            },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'a.iarf-lms-seek[data-iarf-seek]',
                priority: 60,
                getAttrs: (element) =>
                    matching(element.getAttribute('data-iarf-seek'), SEEK_SECONDS) ? null : false,
            },
        ];
    },

    renderHTML({ mark }) {
        return [
            'a',
            mergeAttributes({
                class: 'iarf-lms-seek',
                'data-iarf-seek': String(mark.attrs.seek),
                ...(mark.attrs.slot ? { 'data-iarf-slot': String(mark.attrs.slot) } : {}),
                href: '#recording',
            }),
            0,
        ];
    },
});

/**
 * Material reference:
 * `<a class="iarf-lms-material" data-iarf-resource-id="137" data-iarf-page="16" href="…">`,
 * where `href` is the material's normal address so the link still works in mail.
 */
export const LmsMaterialMark = Mark.create({
    name: 'lmsMaterial',
    priority: 1000,
    inclusive: false,
    excludes: 'link lmsSeek lmsMaterial',

    addAttributes() {
        return {
            resourceId: {
                default: null,
                parseHTML: (element) =>
                    matching(element.getAttribute('data-iarf-resource-id'), POSITIVE_ID),
                renderHTML: () => ({}),
            },
            page: {
                default: null,
                parseHTML: (element) =>
                    matching(element.getAttribute('data-iarf-page'), PAGE_NUMBER),
                renderHTML: () => ({}),
            },
            href: {
                default: null,
                parseHTML: (element) => element.getAttribute('href') || null,
                renderHTML: () => ({}),
            },
        };
    },

    parseHTML() {
        return [
            {
                tag: 'a.iarf-lms-material[data-iarf-resource-id][href]',
                priority: 60,
                getAttrs: (element) =>
                    matching(element.getAttribute('data-iarf-resource-id'), POSITIVE_ID) &&
                    element.getAttribute('href')
                        ? null
                        : false,
            },
        ];
    },

    renderHTML({ mark }) {
        return [
            'a',
            mergeAttributes({
                class: 'iarf-lms-material',
                'data-iarf-resource-id': String(mark.attrs.resourceId),
                ...(mark.attrs.page ? { 'data-iarf-page': String(mark.attrs.page) } : {}),
                href: String(mark.attrs.href || ''),
            }),
            0,
        ];
    },
});

/**
 * The shared embed node, reading only sources the page vocabulary allows (the
 * normaliser's rule): any other iframe is left out of the document.
 */
export const PageIframeNode = IframeNode.extend({
    parseHTML() {
        return [
            {
                tag: 'iframe',
                getAttrs: (element) =>
                    isPageEmbedUrl(element.getAttribute('src') ?? '') ? null : false,
            },
        ];
    },
});

export type PageFigureWidth = 'text' | 'wide' | 'small';
const FIGURE_WIDTHS: readonly PageFigureWidth[] = ['text', 'wide', 'small'];
const ATTACHMENT_ID = /^[1-9][0-9]{0,18}$/;

/** What a figure image says when a text is read: shown in the editor, never written. */
export interface PageFigureDisplay {
    src: string | null;
    fullSrc: string | null;
    mediaKind: 'image' | 'diagram' | null;
    naturalWidth: number | null;
    naturalHeight: number | null;
}

const figureImage = (element: Element) => {
    const image = element.firstElementChild;
    return image?.tagName === 'IMG' ? (image as HTMLImageElement) : null;
};

const displayAttribute = (parse: (image: HTMLImageElement) => unknown) => ({
    default: null,
    parseHTML: (element: HTMLElement) => {
        const image = figureImage(element);
        return image ? parse(image) : null;
    },
    renderHTML: () => ({}),
});

const positiveNumber = (value: string | null) =>
    value !== null && /^[1-9][0-9]{0,4}$/.test(value) ? Number(value) : null;

/**
 * Figure (lessons plan P6):
 * `<figure class="iarf-figure" data-iarf-width="wide"><img data-iarf-attachment-id="12" alt="…">
 * <figcaption>…</figcaption></figure>`. The image is named by its attachment only; the address
 * the reader sees is signed for them when the text is read, so the editor keeps what the read
 * gave it for display and writes none of it. `data-iarf-width` is left out for `text`, the
 * caption element when there is no caption, and the caption is plain text, as a diagram's is.
 */
export const PageFigureNode = Node.create({
    name: 'pageFigure',
    group: 'block',
    atom: true,
    draggable: true,
    selectable: true,

    addAttributes() {
        return {
            attachmentId: {
                default: null,
                parseHTML: (element) =>
                    matching(
                        figureImage(element)?.getAttribute('data-iarf-attachment-id') ?? null,
                        ATTACHMENT_ID,
                    ),
                renderHTML: () => ({}),
            },
            alt: {
                default: '',
                parseHTML: (element) => figureImage(element)?.getAttribute('alt') ?? '',
                renderHTML: () => ({}),
            },
            caption: {
                default: '',
                parseHTML: (element) =>
                    (element.querySelector(':scope > figcaption')?.textContent ?? '').trim(),
                renderHTML: () => ({}),
            },
            width: {
                default: 'text',
                parseHTML: (element) => {
                    const value = element.getAttribute('data-iarf-width') as PageFigureWidth | null;
                    return value && FIGURE_WIDTHS.includes(value) ? value : 'text';
                },
                renderHTML: () => ({}),
            },
            src: displayAttribute((image) => image.getAttribute('src') || null),
            fullSrc: displayAttribute((image) => image.getAttribute('data-iarf-full-src') || null),
            mediaKind: displayAttribute((image) => {
                const kind = image.getAttribute('data-iarf-media-kind');
                return kind === 'image' || kind === 'diagram' ? kind : null;
            }),
            naturalWidth: displayAttribute((image) => positiveNumber(image.getAttribute('width'))),
            naturalHeight: displayAttribute((image) =>
                positiveNumber(image.getAttribute('height')),
            ),
        };
    },

    parseHTML() {
        return [
            {
                tag: 'figure.iarf-figure',
                priority: 60,
                getAttrs: (element) =>
                    matching(
                        figureImage(element)?.getAttribute('data-iarf-attachment-id') ?? null,
                        ATTACHMENT_ID,
                    )
                        ? null
                        : false,
            },
        ];
    },

    renderHTML({ node }) {
        const width = FIGURE_WIDTHS.includes(node.attrs.width) ? node.attrs.width : 'text';
        const caption = String(node.attrs.caption || '').trim();
        return [
            'figure',
            { class: 'iarf-figure', ...(width !== 'text' ? { 'data-iarf-width': width } : {}) },
            [
                'img',
                {
                    'data-iarf-attachment-id': String(node.attrs.attachmentId),
                    alt: String(node.attrs.alt || ''),
                },
            ],
            ...(caption ? [['figcaption', {}, caption]] : []),
        ];
    },
});

/**
 * The page extension set. Underline is left out because the vocabulary has no `u`;
 * images are figures (`PageFigureNode`), not the shared editor's image node.
 */
export const createPageExtensions = () => [
    richTextStarterKit({
        heading: { levels: [...PAGE_HEADING_LEVELS] },
        underline: false,
    }),
    Superscript,
    Subscript,
    richTextTable(),
    RichQuote,
    PageIframeNode,
    MermaidNode,
    LocalTimeNode,
    PageFigureNode,
    richTextLink(),
    LmsSeekMark,
    LmsMaterialMark,
    PageHeadingIds,
];

/** A headless editor on the page schema; the caller destroys it. */
export const createPageEditor = (content: Content = '') =>
    new Editor({ element: null, extensions: createPageExtensions(), content });

/** What the page editor writes for `content` (HTML or ProseMirror JSON). */
export const renderPageHtml = (content: Content): string => {
    const editor = createPageEditor(content);
    try {
        return editor.getHTML();
    } finally {
        editor.destroy();
    }
};
