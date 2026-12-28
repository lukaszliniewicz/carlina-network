import { __ } from '@/shared/i18n/wordpress';
import {
    joinDescriptionSegments,
    replaceDescriptionSegment,
} from '../translationDescriptionSegments';

/**
 * A passage is what one editor of the workspace holds: one block of the stored description
 * when it is opened, and whatever that editor holds afterwards (Enter and paste add blocks to
 * it). A description is split once, and never again from what its own editors produced.
 */
export type Passage = { id: string; html: string };
export type Passages = { owner: string; value: string; list: Passage[] };

export const segmentKindLabel = (kind: string) =>
    kind === 'Heading'
        ? __('Heading', 'iarf-network')
        : kind === 'List'
          ? __('List', 'iarf-network')
          : kind === 'Quotation'
            ? __('Quotation', 'iarf-network')
            : kind === 'Section'
              ? __('Section', 'iarf-network')
              : __('Paragraph', 'iarf-network');

const BLOCK_ELEMENT =
    /^(address|article|aside|audio|blockquote|details|div|dl|fieldset|figure|footer|form|h[1-6]|header|hr|iframe|main|nav|ol|p|pre|section|table|ul|video)$/i;

/**
 * The description's top-level blocks, each written the way the browser writes it. Text and
 * inline elements that stand side by side outside a block are one paragraph.
 */
export const splitBlocks = (html: string): string[] => {
    const value = String(html || '').trim();
    if (!value) return [];
    const document = new DOMParser().parseFromString(value, 'text/html');
    const blocks: string[] = [];
    let loose = document.createElement('p');
    const close = () => {
        // Moved and serialised by the DOM, so that text stays text.
        if (loose.children.length || loose.textContent?.trim()) {
            loose.innerHTML = loose.innerHTML.trim();
            blocks.push(loose.outerHTML);
        }
        loose = document.createElement('p');
    };
    Array.from(document.body.childNodes).forEach((node) => {
        if (node.nodeType === Node.COMMENT_NODE) return;
        if (node.nodeType === Node.ELEMENT_NODE && BLOCK_ELEMENT.test(node.nodeName)) {
            close();
            blocks.push((node as HTMLElement).outerHTML);
        } else loose.appendChild(node);
    });
    close();
    return blocks;
};

export const passageKind = (html: string): string => {
    const tag = /^\s*<([a-z0-9]+)/i.exec(html)?.[1]?.toLowerCase() || 'p';
    if (/^h[1-6]$/.test(tag)) return 'Heading';
    if (tag === 'ul' || tag === 'ol') return 'List';
    if (tag === 'blockquote') return 'Quotation';
    return tag === 'p' ? 'Paragraph' : 'Section';
};

/** The key of a row that has no passage yet, and of the passage typed into it. */
export const blankId = (owner: string, index: number) => `${owner}#blank-${index}`;

let serial = 0;

/**
 * The passages of `value`. Those of `previous` that are still there unchanged keep their
 * identity, so their editors, with their cursor and undo history, are left alone.
 */
export const passagesOf = (owner: string, value: string, previous?: Passages): Passages => {
    const blocks = splitBlocks(value);
    const list: Passage[] = [];
    const fresh = (html: string) => list.push({ id: `${owner}#${++serial}`, html });
    let from = 0;
    for (const passage of previous?.owner === owner ? previous.list : []) {
        const own = splitBlocks(passage.html || '<p></p>');
        let at = from;
        while (at + own.length <= blocks.length && !own.every((b, i) => blocks[at + i] === b))
            at += 1;
        if (at + own.length > blocks.length) continue;
        blocks.slice(from, at).forEach(fresh);
        list.push(passage);
        from = at + own.length;
    }
    blocks.slice(from).forEach(fresh);
    return { owner, value, list };
};

/** The passages with one rewritten; a cleared passage keeps its place. */
export const withPassage = (passages: Passages, index: number, html: string): Passages => {
    const htmls = replaceDescriptionSegment(
        passages.list.map((passage) => passage.html),
        index,
        html,
    );
    return {
        owner: passages.owner,
        value: joinDescriptionSegments(htmls),
        list: htmls.map((own, at) => ({
            id: passages.list[at]?.id ?? blankId(passages.owner, at),
            html: own,
        })),
    };
};
