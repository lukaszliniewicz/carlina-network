import { useId, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { searchContacts } from '@/api';
import type { ContactKind, ContactRef } from '@/api';
import Icon from '@/shared/components/Icon';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { contactsKey } from './contactsContext';
import { inputClass } from './contactUi';

import type { QuickAddOrganisation } from './quickAddInput';

export type ContactPick = QuickAddOrganisation;

type Option = { type: 'existing'; ref: ContactRef } | { type: 'create'; name: string };

/**
 * Picks an existing person or organisation by typing. Searching goes through the search route, so
 * the typed name stays out of addresses. A new organisation is only ever an explicit last choice.
 */
export default function ContactSearchPicker({
    groupId,
    kind,
    value,
    onChange,
    label,
    inputId,
    allowCreate = false,
    excludeId,
    large = false,
    onTypedChange,
    error,
}: {
    groupId: number;
    kind: ContactKind;
    value: ContactPick;
    onChange: (value: ContactPick) => void;
    label: string;
    inputId?: string;
    allowCreate?: boolean;
    excludeId?: number;
    large?: boolean;
    // Reports the text in the field, so the parent can refuse to save a name that was not picked.
    onTypedChange?: (typed: string) => void;
    // A sentence for the field, shown when the parent refuses what is typed.
    error?: string;
}) {
    const ownId = useId();
    const id = inputId || ownId;
    const listId = useId();
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    // Whether the member has used the arrow keys since typing. Only then can Enter pick the new organisation.
    const [moved, setMoved] = useState(false);
    // Set by Change: the input opens while the old value stays in the form until a new one is picked.
    const [changing, setChanging] = useState(false);
    const search = useDebouncedValue(text.trim(), 300);

    const results = useQuery({
        queryKey: [...contactsKey(groupId), 'pick', kind, search],
        queryFn: () => searchContacts(groupId, search, { kind, per_page: 8 }),
        enabled: open && search.length >= 2,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    if (value && !changing) {
        const name = 'existing' in value ? value.existing.display_name : value.create;
        return (
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-sm text-gray-900">
                    {'existing' in value
                        ? name
                        : sprintf(
                              /* translators: %s: the name of an organisation the member is adding. */
                              __('%s (new organisation)', 'iarf-network'),
                              name,
                          )}
                </span>
                <button
                    type="button"
                    onClick={() => {
                        setChanging(true);
                        setText('');
                        onTypedChange?.('');
                    }}
                    className="min-h-[2.75rem] text-sm font-medium text-primary hover:underline md:min-h-0"
                    aria-label={sprintf(
                        /* translators: %s: a person's or organisation's name. */
                        __('Change %s', 'iarf-network'),
                        name,
                    )}
                >
                    {__('Change', 'iarf-network')}
                </button>
            </div>
        );
    }

    const typed = text.trim();
    // The search for exactly what was typed has finished. Only then may the list say that nothing
    // matches, offer a new organisation, or stay silent about a search that did not work.
    const current = search.length >= 2 && search === typed;
    const searched = current && results.isSuccess;
    const failed = current && results.isError;
    const found = search.length >= 2 ? (results.data?.items ?? []) : [];
    const matches: Option[] = found
        .filter((item) => item.id !== excludeId)
        .map((item): Option => ({
            type: 'existing',
            ref: { id: item.id, display_name: item.display_name },
        }));
    const sameName = found.some(
        (item) => item.display_name.trim().toLowerCase() === typed.toLowerCase(),
    );
    const options: Option[] = [
        ...matches,
        ...(allowCreate && searched && !sameName
            ? [{ type: 'create', name: typed } as Option]
            : []),
    ];
    const showList = open && typed.length >= 2;
    const isHighlighted = (option: Option, index: number) =>
        index === active && (option.type === 'existing' || moved);

    const pick = (option: Option) => {
        onChange(option.type === 'existing' ? { existing: option.ref } : { create: option.name });
        setText('');
        setOpen(false);
        setChanging(false);
        onTypedChange?.('');
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setMoved(true);
            setActive((index) => Math.min(index + 1, Math.max(0, options.length - 1)));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setMoved(true);
            setActive((index) => Math.max(0, index - 1));
        } else if (event.key === 'Enter' && showList) {
            // Enter never submits the form from the picker. It picks the highlighted option.
            event.preventDefault();
            const option = options[active];
            if (option && isHighlighted(option, active)) pick(option);
        } else if (event.key === 'Escape') {
            if (changing) {
                setText('');
                setChanging(false);
                onTypedChange?.('');
            }
            setOpen(false);
        }
    };

    return (
        <div className="relative">
            {!inputId && (
                <label htmlFor={id} className="sr-only">
                    {label}
                </label>
            )}
            <input
                id={id}
                type="text"
                role="combobox"
                autoComplete="off"
                aria-autocomplete="list"
                aria-expanded={showList}
                aria-controls={listId}
                aria-activedescendant={
                    showList && options[active] ? `${listId}-${active}` : undefined
                }
                value={text}
                placeholder={
                    kind === 'organisation'
                        ? __('Type to find an organisation', 'iarf-network')
                        : __('Type to find a person', 'iarf-network')
                }
                onChange={(event) => {
                    setText(event.target.value);
                    setMoved(false);
                    setOpen(true);
                    setActive(0);
                    onTypedChange?.(event.target.value);
                }}
                onFocus={() => setOpen(true)}
                onBlur={() => {
                    setOpen(false);
                    if (changing && !text.trim()) setChanging(false);
                }}
                onKeyDown={onKeyDown}
                aria-invalid={error ? true : undefined}
                className={`${inputClass} ${large ? 'min-h-[3rem] text-base md:min-h-0 md:text-sm' : ''}`}
            />
            {error && (
                <p role="alert" className="mt-1 text-sm text-red-700">
                    {error}
                </p>
            )}
            {showList && (
                <ul
                    id={listId}
                    role="listbox"
                    aria-label={label}
                    className="absolute left-0 right-0 top-full z-30 mt-1 max-h-64 overflow-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg"
                >
                    {!searched && !failed && (
                        <li role="presentation" className="px-3 py-2 text-sm text-gray-500">
                            {__('Searching...', 'iarf-network')}
                        </li>
                    )}
                    {failed && (
                        <li role="presentation" className="px-3 py-2 text-sm text-red-700">
                            {__(
                                'The search could not be run. Try typing the name again.',
                                'iarf-network',
                            )}
                        </li>
                    )}
                    {searched && matches.length === 0 && (
                        <li role="presentation" className="px-3 py-2 text-sm text-gray-500">
                            {__('Nothing matches.', 'iarf-network')}
                        </li>
                    )}
                    {options.map((option, index) => (
                        <li
                            key={option.type === 'existing' ? option.ref.id : 'create'}
                            id={`${listId}-${index}`}
                            role="option"
                            aria-selected={isHighlighted(option, index)}
                            onPointerDown={(event) => event.preventDefault()}
                            onClick={() => pick(option)}
                            className={`flex cursor-pointer items-center gap-2 px-3 py-3 text-sm md:py-2 ${isHighlighted(option, index) ? 'bg-gray-100' : ''} ${option.type === 'create' ? 'border-t border-gray-200 text-primary' : 'text-gray-800'}`}
                        >
                            {option.type === 'create' && <Icon name="plus" aria-hidden="true" />}
                            {option.type === 'existing'
                                ? option.ref.display_name
                                : sprintf(
                                      /* translators: %s: the name the member typed. */
                                      __("Add '%s' as a new organisation", 'iarf-network'),
                                      option.name,
                                  )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
