import type { Editor } from '@tiptap/core';
import type { Node } from '@tiptap/pm/model';
import type { Transaction } from '@tiptap/pm/state';
import { canSplit } from '@tiptap/pm/transform';
import type { MediaLibraryItem } from '@/api';
import { __ } from '@/shared/i18n/wordpress';

export type PictureNode = ReturnType<typeof pictureNode>;

/** A picture of the media library as the editor's own image node. */
export function pictureNode(item: MediaLibraryItem) {
    const mediaKind =
        item.iarf_media_kind === 'diagram' || item.mime_type === 'image/svg+xml'
            ? 'diagram'
            : 'photo';
    const viewerUrl = item.iarf_viewer_url || item.iarf_network_file_url || item.source_url;
    const title = typeof item.title === 'string' ? item.title : item.title?.rendered || '';
    const caption = typeof item.caption === 'string' ? item.caption : item.caption?.rendered || '';
    return {
        type: 'image',
        attrs: {
            src: item.selectedUrl || item.source_url,
            alt:
                item.alt_text ||
                title ||
                (mediaKind === 'diagram' ? __('Diagram', 'iarf-network') : ''),
            title: caption.replace(/<[^>]*>/g, '').trim() || null,
            attachmentId: String(item.id || ''),
            mediaKind,
            viewerUrl,
            downloadUrl: item.iarf_download_url || viewerUrl,
        },
    };
}

/**
 * Puts pictures into the text and leaves the caret in writing, never on a picture: there the next letter would take
 * its place. An empty line stays below the pictures, a line with text is divided, and out of code or a heading of a
 * quote the pictures go to the next place that may hold them. Gives back where a further picture belongs.
 */
function placePictures(tr: Transaction, at: number, pictures: Node[]): number {
    const place = tr.doc.resolve(at);
    const mayHold = (depth: number, index: number) =>
        depth >= 0 && place.node(depth).canReplaceWith(index, index, pictures[0].type);
    const size = pictures.reduce((sum, picture) => sum + picture.nodeSize, 0);
    const line = place.parent;
    const outside = place.depth - 1;

    if (line.isTextblock && !line.type.spec.code) {
        if (place.parentOffset === 0 && mayHold(outside, place.index(outside))) {
            tr.insert(place.before(), pictures);
            return at + size;
        }
        const divided =
            place.parentOffset > 0 &&
            (place.parentOffset < line.content.size ||
                (tr.selection.empty && tr.selection.from === at));
        if (divided && mayHold(outside, place.indexAfter(outside)) && canSplit(tr.doc, at)) {
            tr.split(at).insert(at + 1, pictures);
            return at + 2 + size;
        }
    }
    for (let depth = place.depth; depth > 0; depth -= 1) {
        if (!mayHold(depth - 1, place.indexAfter(depth - 1))) continue;
        tr.insert(place.after(depth), pictures);
        return place.after(depth) + size;
    }
    tr.insert(at, pictures);
    return at + size;
}

/** Puts pictures into the text of an editor. `finish` may add to the same step of its history. */
export function insertPictures(
    editor: Editor,
    pictures: PictureNode[],
    at = editor.state.selection.to,
    finish?: (tr: Transaction, next: number) => void,
) {
    const { tr, schema } = editor.state;
    const nodes = pictures.map((picture) => schema.nodeFromJSON(picture));
    const next = nodes.length ? placePictures(tr, at, nodes) : at;
    finish?.(tr, next);
    editor.view.dispatch(tr);
}
