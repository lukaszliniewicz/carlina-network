import { useEffect, useId, useImperativeHandle, useRef, useState, type Ref } from 'react';
import type { Editor, Range } from '@tiptap/core';
import { __ } from '@/shared/i18n/wordpress';
import Icon from './Icon';

export type MentionItem = {
    id: string;
    name: string;
    mentionLabel?: string;
    avatar?: string | null;
    type_icon?: string | null;
    audienceMode?: 'only' | 'except';
    onSelect?: () => void;
};

export type MentionListHandle = {
    onKeyDown: ({ event }: { event: KeyboardEvent }) => boolean;
};

export type MentionListProps = {
    items: MentionItem[];
    loading?: boolean;
    editor?: Editor;
    range: Range;
    command: (attributes: { id: string; label: string }) => void;
    ref?: Ref<MentionListHandle>;
};

export default function MentionList({ ref, ...props }: MentionListProps) {
    const listId = useId();
    const listRef = useRef<HTMLDivElement>(null);
    const [selection, setSelection] = useState<{ items: MentionItem[]; index: number }>({
        items: props.items,
        index: 0,
    });
    const selectedIndex =
        selection.items === props.items
            ? Math.min(selection.index, Math.max(0, props.items.length - 1))
            : 0;
    const setSelectedIndex = (index: number) => {
        setSelection({ items: props.items, index });
    };

    const selectItem = (index: number) => {
        const item = props.items[index];

        if (item) {
            if (typeof item.onSelect === 'function') {
                props.editor?.chain().focus().deleteRange(props.range).run();
                item.onSelect();
                return;
            }
            const label = item.mentionLabel || item.id;
            props.command({ id: item.id, label });
        }
    };

    const upHandler = () => {
        if (!props.items.length) return;
        setSelectedIndex((selectedIndex + props.items.length - 1) % props.items.length);
    };

    const downHandler = () => {
        if (!props.items.length) return;
        setSelectedIndex((selectedIndex + 1) % props.items.length);
    };

    const enterHandler = () => {
        selectItem(selectedIndex);
    };

    useEffect(() => {
        const dom = props.editor?.view.dom;
        const selectedId = props.items.length ? `${listId}-${selectedIndex}` : '';
        dom?.setAttribute('aria-controls', listId);
        if (selectedId) dom?.setAttribute('aria-activedescendant', selectedId);
        else dom?.removeAttribute('aria-activedescendant');
        listRef.current
            ?.querySelector('[aria-selected="true"]')
            ?.scrollIntoView({ block: 'nearest' });
        return () => {
            dom?.removeAttribute('aria-controls');
            dom?.removeAttribute('aria-activedescendant');
        };
    }, [listId, props.editor, props.items, selectedIndex]);

    useImperativeHandle(ref, () => ({
        onKeyDown: ({ event }) => {
            if (event.isComposing || !props.items.length) return false;
            if (event.key === 'ArrowUp') {
                upHandler();
                return true;
            }

            if (event.key === 'ArrowDown') {
                downHandler();
                return true;
            }

            if (event.key === 'Enter' || (event.key === 'Tab' && !event.shiftKey)) {
                enterHandler();
                return true;
            }

            return false;
        },
    }));

    return (
        <div className="bg-white rounded-lg shadow-xl border border-gray-200 overflow-hidden w-80 max-w-[calc(100vw-2rem)] z-50">
            <div className="px-3 py-2 border-b border-gray-100 text-xs text-gray-500">
                {__('Actions & mentions · ↑↓ to browse · Enter to select', 'iarf-network')}
            </div>
            <div
                ref={listRef}
                id={listId}
                role="listbox"
                aria-label={__('Actions and mentions', 'iarf-network')}
                className="max-h-64 overflow-y-auto"
            >
                {props.items.length ? (
                    props.items.map((item, index) => (
                        <button
                            type="button"
                            role="option"
                            id={`${listId}-${index}`}
                            aria-selected={index === selectedIndex}
                            tabIndex={-1}
                            onMouseDown={(event) => event.preventDefault()}
                            onMouseMove={() => setSelectedIndex(index)}
                            className={`w-full text-left px-4 py-2 flex items-center gap-3 text-sm transition-colors ${
                                index === selectedIndex
                                    ? 'bg-blue-50 text-blue-700'
                                    : 'bg-white text-gray-700 hover:bg-gray-50'
                            }`}
                            key={item.id}
                            onClick={() => selectItem(index)}
                        >
                            {item.avatar ? (
                                <img
                                    loading="lazy"
                                    decoding="async"
                                    src={item.avatar}
                                    className="w-8 h-8 rounded-full bg-gray-100 object-cover flex-shrink-0"
                                    alt=""
                                />
                            ) : item.type_icon ? (
                                <div className="w-8 h-8 rounded-full bg-green-100 text-green-600 flex items-center justify-center text-xs font-bold flex-shrink-0">
                                    <Icon name={item.type_icon} />
                                </div>
                            ) : (
                                <div className="w-8 h-8 rounded-full bg-blue-100 text-blue-500 flex items-center justify-center text-xs font-bold flex-shrink-0">
                                    {item.name.charAt(0)}
                                </div>
                            )}
                            <div className="flex flex-col min-w-0">
                                <span className="font-bold leading-snug">{item.name}</span>
                                <span className="text-xs text-gray-500 leading-none mt-1 truncate">
                                    @{item.id}
                                </span>
                            </div>
                        </button>
                    ))
                ) : (
                    <div role="status" className="px-4 py-2 text-sm text-gray-500">
                        {props.loading
                            ? __('Searching…', 'iarf-network')
                            : __('No matching actions or members.', 'iarf-network')}
                    </div>
                )}
            </div>
        </div>
    );
}
