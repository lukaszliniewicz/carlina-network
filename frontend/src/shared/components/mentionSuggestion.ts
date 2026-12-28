import { ReactRenderer } from '@tiptap/react';
import type {
    SuggestionKeyDownProps,
    SuggestionOptions,
    SuggestionProps,
} from '@tiptap/suggestion';
import { exitSuggestion } from '@tiptap/suggestion';
import tippy, { type Instance } from 'tippy.js';
import MentionList, {
    type MentionItem,
    type MentionListHandle,
    type MentionListProps,
} from './MentionList';
import { findMentionItems, type MentionActions } from './mentionItems';

type MentionCommand = { id: string; label: string };
type MentionSuggestionConfig = Pick<
    SuggestionOptions<MentionItem, MentionCommand>,
    'items' | 'render'
>;

export const createMentionSuggestion = (actions: MentionActions = {}): MentionSuggestionConfig => ({
    items: ({ query }: { query: string }) => findMentionItems(query, actions),

    render: () => {
        let component: ReactRenderer<MentionListHandle, MentionListProps> | null = null;
        let popup: Instance[] | null = null;
        let activeEditor: SuggestionProps<MentionItem, MentionCommand>['editor'] | null = null;

        return {
            onStart: (props: SuggestionProps<MentionItem, MentionCommand>) => {
                activeEditor = props.editor;
                component = new ReactRenderer<MentionListHandle, MentionListProps>(MentionList, {
                    props,
                    editor: props.editor,
                });

                const clientRect = props.clientRect;
                if (!clientRect) {
                    return;
                }

                // In a window, the list is drawn inside that window: the page behind it is covered.
                const scopeRoot =
                    props.editor?.view?.dom?.closest('[data-iarf-dialog]') ??
                    props.editor?.view?.dom?.closest('.iarf-network') ??
                    document.querySelector('.iarf-network') ??
                    document.body;

                popup = tippy('body', {
                    getReferenceClientRect: () =>
                        clientRect() ?? props.editor.view.dom.getBoundingClientRect(),
                    appendTo: () => scopeRoot,
                    content: component.element,
                    showOnCreate: true,
                    duration: 0,
                    interactive: true,
                    trigger: 'manual',
                    placement: 'bottom-start',
                });
            },

            onUpdate: (props: SuggestionProps<MentionItem, MentionCommand>) => {
                if (!component) return;
                component.updateProps(props);

                const clientRect = props.clientRect;
                if (!clientRect || !popup?.[0]) {
                    return;
                }

                popup[0].setProps({
                    getReferenceClientRect: () =>
                        clientRect() ?? props.editor.view.dom.getBoundingClientRect(),
                });
            },

            onKeyDown: (props: SuggestionKeyDownProps) => {
                if (props.event.key === 'Escape') {
                    if (activeEditor) exitSuggestion(activeEditor.view);
                    // The editor prevents the default of every Escape it receives, so the dialog around it
                    // can only tell that this one was taken by the list when it does not reach the dialog.
                    props.event.stopPropagation();

                    return true;
                }

                return component?.ref?.onKeyDown({ event: props.event }) ?? false;
            },

            onExit: () => {
                popup?.[0]?.destroy();
                component?.destroy();
                popup = null;
                component = null;
                activeEditor = null;
            },
        };
    },
});

export default createMentionSuggestion();
