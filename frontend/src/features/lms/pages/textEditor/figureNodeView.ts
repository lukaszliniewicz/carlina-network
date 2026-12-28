import type { Node as ProseMirrorNode } from '@tiptap/pm/model';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { PageFigureNode } from '../pageSchema';

/**
 * The figure as the text editor shows it (lessons plan P6). The stored figure names its image by
 * attachment only, so the editor shows the address the read signed for this editor, or the one
 * the upload returned; what is saved is the schema's own `renderHTML`, which writes none of it.
 * Double-click or the toolbar's Image button edits it.
 */
export const PageFigureEditorNode = PageFigureNode.extend({
    addNodeView() {
        return ({ node }) => {
            const dom = document.createElement('figure');
            dom.className = 'iarf-figure iarf-figure-editing';
            dom.setAttribute('contenteditable', 'false');

            const render = (current: ProseMirrorNode) => {
                const { src, alt, caption, width, mediaKind, naturalWidth, naturalHeight } =
                    current.attrs as Record<string, string | number | null>;
                dom.replaceChildren();
                if (width && width !== 'text') dom.setAttribute('data-iarf-width', String(width));
                else dom.removeAttribute('data-iarf-width');

                if (src) {
                    const image = document.createElement('img');
                    image.src = String(src);
                    image.alt = String(alt || '');
                    if (naturalWidth) image.width = Number(naturalWidth);
                    if (naturalHeight) image.height = Number(naturalHeight);
                    if (mediaKind) image.setAttribute('data-iarf-media-kind', String(mediaKind));
                    image.draggable = false;
                    dom.append(image);
                } else {
                    // A kept copy restored on this device carries no address: the image is still
                    // there, and shows again when the text is opened anew.
                    const placeholder = document.createElement('div');
                    placeholder.className = 'iarf-figure-missing';
                    placeholder.textContent = alt
                        ? sprintf(
                              /* translators: %s: the image's description (its alternative text). */
                              __('Image: %s', 'iarf-network'),
                              String(alt),
                          )
                        : __('Image', 'iarf-network');
                    dom.append(placeholder);
                }
                if (caption) {
                    const figcaption = document.createElement('figcaption');
                    figcaption.textContent = String(caption);
                    dom.append(figcaption);
                }
                const notes = [
                    width === 'wide'
                        ? __('Wide', 'iarf-network')
                        : width === 'small'
                          ? __('Small', 'iarf-network')
                          : null,
                    alt ? null : __('No description', 'iarf-network'),
                ].filter(Boolean);
                if (notes.length) {
                    const meta = document.createElement('span');
                    meta.className = 'iarf-figure-editing-meta';
                    meta.textContent = notes.join(' · ');
                    dom.append(meta);
                }
            };
            render(node);

            return {
                dom,
                update: (updated) => {
                    if (updated.type !== node.type) return false;
                    render(updated);
                    return true;
                },
                ignoreMutation: () => true,
            };
        };
    },
});
