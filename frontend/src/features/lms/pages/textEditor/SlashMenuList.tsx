import { useEffect, useId, useImperativeHandle, useRef, useState, type Ref } from 'react';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import type { PageInsertItem } from './slashCommand';

export interface SlashMenuHandle {
    onKeyDown: (event: KeyboardEvent) => boolean;
}

export interface SlashMenuProps {
    items: PageInsertItem[];
    command: (item: PageInsertItem) => void;
    ref?: Ref<SlashMenuHandle>;
}

export default function SlashMenuList({ items, command, ref }: SlashMenuProps) {
    const listId = useId();
    const listRef = useRef<HTMLDivElement>(null);
    const [state, setState] = useState({ items, index: 0 });
    const index = state.items === items ? Math.min(state.index, Math.max(0, items.length - 1)) : 0;
    const move = (next: number) => setState({ items, index: next });

    useImperativeHandle(ref, () => ({
        onKeyDown: (event) => {
            if (items.length === 0) return false;
            if (event.key === 'ArrowDown') {
                move((index + 1) % items.length);
                return true;
            }
            if (event.key === 'ArrowUp') {
                move((index + items.length - 1) % items.length);
                return true;
            }
            if (event.key === 'Enter' || event.key === 'Tab') {
                command(items[index]);
                return true;
            }
            return false;
        },
    }));

    useEffect(() => {
        listRef.current
            ?.querySelector<HTMLElement>(`[data-index="${index}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [index]);

    return (
        <div
            ref={listRef}
            id={listId}
            role="listbox"
            aria-label={__('Insert', 'iarf-network')}
            className="iarf-text-editor-slash max-h-72 w-64 overflow-y-auto rounded-xl border border-slate-200 bg-white py-1 shadow-xl"
        >
            {items.length === 0 ? (
                <p className="px-3 py-2 text-sm text-slate-600">
                    {__('Nothing matches', 'iarf-network')}
                </p>
            ) : (
                items.map((item, position) => (
                    <button
                        key={item.id}
                        type="button"
                        role="option"
                        data-index={position}
                        aria-selected={position === index}
                        // Keep the caret in the text: a click must not move focus first.
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => command(item)}
                        onMouseEnter={() => move(position)}
                        className={`flex w-full items-center gap-3 px-3 py-2 text-left text-sm ${position === index ? 'bg-primary-subtle text-slate-950' : 'text-slate-800'}`}
                    >
                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-600">
                            <Icon name={item.icon} />
                        </span>
                        {item.label}
                    </button>
                ))
            )}
        </div>
    );
}
