import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { TextField } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import type { ChoiceOption, FieldControlProps } from './controlTypes';

const searchText = (value: string) =>
    value.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();

export default function SearchableChoice({
    value,
    onChange,
    input,
    choices,
    unavailable,
    placeholder = __('Search and select an option', 'iarf-network'),
}: FieldControlProps & { placeholder?: string }) {
    const listId = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const listRef = useRef<HTMLUListElement>(null);
    const selected = choices.find((choice) => choice.value === value);
    const [query, setQuery] = useState<string | null>(null);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const [placement, setPlacement] = useState({ above: false, height: 256 });
    const filtered =
        query === null
            ? choices
            : choices.filter((choice) =>
                  searchText(`${choice.label} ${choice.value}`).includes(searchText(query)),
              );
    const activeIndex = Math.max(0, Math.min(active, filtered.length - 1));
    const activeOption = filtered[activeIndex];
    // True from a pointer press inside the list until shortly after it lifts. A tap on an
    // option can blur the field before its click arrives; closing on that blur would remove
    // the list and the tap would select nothing (reported from an iPhone or iPad, 3 Dec 2026).
    const pickingRef = useRef(false);
    const pickingTimerRef = useRef<number | undefined>(undefined);
    const startPicking = () => {
        window.clearTimeout(pickingTimerRef.current);
        pickingRef.current = true;
    };
    const endPickingSoon = () => {
        window.clearTimeout(pickingTimerRef.current);
        pickingTimerRef.current = window.setTimeout(() => {
            pickingRef.current = false;
        }, 800);
    };
    useEffect(() => () => window.clearTimeout(pickingTimerRef.current), []);
    const close = () => {
        setOpen(false);
        setQuery(null);
    };
    const commit = (choice: ChoiceOption) => {
        if (unavailable.includes(choice.value)) return;
        window.clearTimeout(pickingTimerRef.current);
        pickingRef.current = false;
        onChange(choice.value);
        close();
    };
    // Leaving the field (the keyboard's Done button, AutoFill) keeps an answer typed in full
    // instead of silently dropping it; a partial entry is still discarded.
    const leave = () => {
        if (pickingRef.current) return;
        const typed = query === null ? '' : searchText(query.trim());
        const exact = typed
            ? choices.find(
                  (choice) =>
                      !unavailable.includes(choice.value) &&
                      (searchText(choice.label) === typed || searchText(choice.value) === typed),
              )
            : undefined;
        if (exact) commit(exact);
        else close();
    };
    const leaveRef = useRef(leave);
    useLayoutEffect(() => {
        leaveRef.current = leave;
    });
    useEffect(() => {
        if (!open) return;
        const update = () => {
            const bounds = rootRef.current?.getBoundingClientRect();
            if (!bounds) return;
            const view = window.visualViewport;
            const bottom = (view?.offsetTop ?? 0) + (view?.height ?? innerHeight);
            const below = bottom - bounds.bottom - 12;
            const above = bounds.top - (view?.offsetTop ?? 0) - 12;
            const useAbove = below < 160 && above > below;
            setPlacement({
                above: useAbove,
                height: Math.max(96, Math.min(256, useAbove ? above : below)),
            });
        };
        const outside = (event: PointerEvent) => {
            if (event.target instanceof Node && !rootRef.current?.contains(event.target)) {
                pickingRef.current = false;
                leaveRef.current();
            }
        };
        update();
        document.addEventListener('pointerdown', outside);
        window.addEventListener('resize', update);
        window.visualViewport?.addEventListener('resize', update);
        return () => {
            document.removeEventListener('pointerdown', outside);
            window.removeEventListener('resize', update);
            window.visualViewport?.removeEventListener('resize', update);
        };
    }, [open]);
    useEffect(() => {
        if (!open) return;
        listRef.current
            ?.querySelector('[data-active="true"]')
            ?.scrollIntoView({ block: 'nearest' });
    }, [open, activeIndex, query]);
    const keyboard = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setOpen(true);
            setActive((current) =>
                event.key === 'ArrowDown'
                    ? Math.min(filtered.length - 1, open ? current + 1 : 0)
                    : Math.max(0, current - 1),
            );
        } else if (event.key === 'Enter' && open) {
            event.preventDefault();
            if (activeOption) commit(activeOption);
        } else if (event.key === 'Escape' && open) {
            event.preventDefault();
            close();
        }
    };
    return (
        <div ref={rootRef} className="relative">
            <input type="hidden" name={input.name} value={typeof value === 'string' ? value : ''} />
            <TextField
                {...input}
                name={undefined}
                fieldSize="lg"
                type="text"
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={
                    open && activeOption ? `${listId}-${activeIndex}` : undefined
                }
                autoComplete="off"
                value={query ?? selected?.label ?? ''}
                placeholder={placeholder}
                onFocus={() => {
                    setOpen(true);
                    setActive(0);
                }}
                onClick={() => setOpen(true)}
                onKeyDown={keyboard}
                onChange={(event) => {
                    setQuery(event.target.value);
                    setActive(0);
                    setOpen(true);
                }}
                onBlur={leave}
            />
            {selected && !input.required && (
                <button
                    type="button"
                    disabled={input.disabled}
                    onClick={() => {
                        onChange('');
                        close();
                    }}
                    className="mt-2 text-sm text-gray-600 underline"
                >
                    {__('Clear selection', 'iarf-network')}
                </button>
            )}
            {open && !input.disabled && (
                <ul
                    ref={listRef}
                    id={listId}
                    role="listbox"
                    aria-label={__('Available options', 'iarf-network')}
                    onPointerDown={startPicking}
                    onPointerUp={endPickingSoon}
                    onPointerCancel={endPickingSoon}
                    className={`absolute z-30 w-full overflow-y-auto rounded-xl border border-gray-200 bg-white p-1 shadow-lg ${placement.above ? 'bottom-full mb-2' : 'top-full mt-2'}`}
                    style={{ maxHeight: placement.height }}
                >
                    {filtered.length === 0 && (
                        <li role="presentation" className="p-3 text-sm text-gray-600">
                            {__('No matching options. Choose a listed value.', 'iarf-network')}
                        </li>
                    )}
                    {filtered.map((choice, index) => {
                        const blocked = unavailable.includes(choice.value);
                        return (
                            <li
                                key={choice.value}
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={choice.value === value}
                                aria-disabled={blocked}
                                data-active={index === activeIndex}
                                // Keep focus in the field for a mouse or pen. Never cancel a touch:
                                // in WebKit that also cancels the click, so the tap selects nothing.
                                onPointerDown={(event) => {
                                    if (event.pointerType !== 'touch') event.preventDefault();
                                }}
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={() => !blocked && commit(choice)}
                                className={`cursor-pointer rounded-lg px-3 py-3 text-base ${blocked ? 'opacity-50' : ''} ${index === activeIndex ? 'bg-blue-50 text-primary' : 'text-gray-800'} ${choice.value === value ? 'font-semibold' : ''}`}
                            >
                                {choice.label}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}
