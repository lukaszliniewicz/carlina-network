import { Extension } from '@tiptap/core';
import { ReactRenderer } from '@tiptap/react';
import Suggestion, { exitSuggestion, type SuggestionProps } from '@tiptap/suggestion';
import { PluginKey } from '@tiptap/pm/state';
import tippy, { type Instance } from 'tippy.js';
import { __ } from '@/shared/i18n/wordpress';
import SlashMenuList, { type SlashMenuHandle, type SlashMenuProps } from './SlashMenuList';

export type PageInsertId =
    | 'paragraph'
    | 'heading2'
    | 'heading3'
    | 'bulletList'
    | 'orderedList'
    | 'quote'
    | 'diagram'
    | 'image'
    | 'table'
    | 'recordingTime'
    | 'material'
    | 'codeBlock'
    | 'divider'
    | 'localTime'
    | 'embed'
    | 'markdown';

export interface PageInsertItem {
    id: PageInsertId;
    label: string;
    icon: string;
    /** Extra words the `/` menu matches, in English and in the label's language. */
    keywords: string;
}

/** Everything the `/` menu offers (lessons plan 6.7: the toolbar's items and More). */
export const pageInsertItems = (): PageInsertItem[] => [
    {
        id: 'paragraph',
        label: __('Paragraph', 'iarf-network'),
        icon: 'paragraph',
        keywords: 'text p',
    },
    {
        id: 'heading2',
        label: __('Heading 2', 'iarf-network'),
        icon: 'heading-2',
        keywords: 'h2 title section',
    },
    {
        id: 'heading3',
        label: __('Heading 3', 'iarf-network'),
        icon: 'heading-3',
        keywords: 'h3 subtitle',
    },
    {
        id: 'bulletList',
        label: __('Bulleted list', 'iarf-network'),
        icon: 'list-ul',
        keywords: 'ul bullet',
    },
    {
        id: 'orderedList',
        label: __('Numbered list', 'iarf-network'),
        icon: 'list-ol',
        keywords: 'ol number',
    },
    { id: 'quote', label: __('Quote', 'iarf-network'), icon: 'quote-left', keywords: 'blockquote' },
    {
        id: 'recordingTime',
        label: __('Recording time', 'iarf-network'),
        icon: 'play',
        keywords: 'seek video audio timestamp',
    },
    {
        id: 'material',
        label: __('Material', 'iarf-network'),
        icon: 'book-open',
        keywords: 'book reference reading file page',
    },
    {
        id: 'diagram',
        label: __('Diagram', 'iarf-network'),
        icon: 'sitemap',
        keywords: 'mermaid chart',
    },
    {
        id: 'image',
        label: __('Image', 'iarf-network'),
        icon: 'image',
        keywords: 'picture photo figure svg upload',
    },
    { id: 'table', label: __('Table', 'iarf-network'), icon: 'table', keywords: 'grid' },
    {
        id: 'codeBlock',
        label: __('Code', 'iarf-network'),
        icon: 'file-code',
        keywords: 'pre code block',
    },
    {
        id: 'divider',
        label: __('Divider', 'iarf-network'),
        icon: 'minus',
        keywords: 'hr rule line',
    },
    {
        id: 'localTime',
        label: __('Local time', 'iarf-network'),
        icon: 'clock',
        keywords: 'time zone date',
    },
    {
        id: 'embed',
        label: __('Embed', 'iarf-network'),
        icon: 'film',
        keywords: 'youtube vimeo video iframe google',
    },
    {
        id: 'markdown',
        label: __('Import Markdown', 'iarf-network'),
        icon: 'file-lines',
        keywords: 'md paste',
    },
];

export const matchInsertItems = (items: PageInsertItem[], query: string): PageInsertItem[] => {
    const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (words.length === 0) return items;
    return items.filter((item) => {
        const haystack = `${item.label} ${item.keywords} ${item.id}`.toLowerCase();
        return words.every((word) => haystack.includes(word));
    });
};

const slashKey = new PluginKey('iarfPageSlash');

/** The event the editor's DOM receives when an item is chosen from the `/` menu. */
export const PAGE_INSERT_EVENT = 'iarf-page-insert';

/**
 * `/` at the start of a line or after a space opens the insert menu; typing filters it. The
 * typed `/word` is removed, then the editor's DOM gets a `PAGE_INSERT_EVENT` naming the item,
 * which the screen inserts (some items open a dialog first).
 */
export const PageSlashCommand = Extension.create({
    name: 'iarfPageSlash',
    addProseMirrorPlugins() {
        return [
            Suggestion<PageInsertItem, PageInsertItem>({
                editor: this.editor,
                pluginKey: slashKey,
                char: '/',
                allowSpaces: false,
                // Not inside code, where a slash is just a slash.
                allow: ({ editor }) => !editor.isActive('codeBlock') && !editor.isActive('code'),
                items: ({ query }) => matchInsertItems(pageInsertItems(), query),
                command: ({ editor, range, props }) => {
                    editor.chain().focus().deleteRange(range).run();
                    editor.view.dom.dispatchEvent(
                        new CustomEvent<PageInsertId>(PAGE_INSERT_EVENT, { detail: props.id }),
                    );
                },
                render: () => {
                    let component: ReactRenderer<SlashMenuHandle, SlashMenuProps> | null = null;
                    let popup: Instance | null = null;
                    let view:
                        SuggestionProps<PageInsertItem, PageInsertItem>['editor']['view'] | null =
                        null;
                    return {
                        onStart: (props) => {
                            view = props.editor.view;
                            component = new ReactRenderer(SlashMenuList, {
                                props: { items: props.items, command: props.command },
                                editor: props.editor,
                            });
                            if (!props.clientRect) return;
                            const root =
                                props.editor.view.dom.closest('.iarf-network') ?? document.body;
                            [popup] = tippy([document.body], {
                                getReferenceClientRect: () =>
                                    props.clientRect?.() ??
                                    props.editor.view.dom.getBoundingClientRect(),
                                appendTo: () => root,
                                content: component.element,
                                showOnCreate: true,
                                duration: 0,
                                interactive: true,
                                trigger: 'manual',
                                placement: 'bottom-start',
                                // The text scrolls in its own pane: place against the window.
                                popperOptions: { strategy: 'fixed' },
                                // Above the workspace (z 10055), below its dialogs (10070).
                                zIndex: 10060,
                            });
                        },
                        onUpdate: (props) => {
                            component?.updateProps({
                                items: props.items,
                                command: props.command,
                            });
                            popup?.setProps({
                                getReferenceClientRect: () =>
                                    props.clientRect?.() ??
                                    props.editor.view.dom.getBoundingClientRect(),
                            });
                        },
                        onKeyDown: ({ event }) => {
                            if (event.key === 'Escape') {
                                if (view) exitSuggestion(view, slashKey);
                                // See useModalDialog: a window around the editor stays open.
                                event.stopPropagation();
                                return true;
                            }
                            return component?.ref?.onKeyDown(event) ?? false;
                        },
                        onExit: () => {
                            popup?.destroy();
                            component?.destroy();
                            popup = null;
                            component = null;
                            view = null;
                        },
                    };
                },
            }),
        ];
    },
});
