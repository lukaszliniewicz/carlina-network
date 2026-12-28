import { useId, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import api from '@/api';
import type { ContactPeople } from '@/api';
import Icon from '@/shared/components/Icon';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { inputClass } from './contactUi';
import { personName } from './whoCanSee';

export interface PickerPerson {
    id: number;
    name: string;
}

interface BuddyPressMember {
    id: number;
    name: string;
}

/**
 * Chooses group members by name. Without `options` it searches the group's members as the
 * Members tab does; with them (the settings screen already has the list) it filters locally.
 */
export default function MemberPicker({
    groupId,
    value,
    onChange,
    people,
    label,
    single = false,
    locked = [],
    options,
    currentUserId = 0,
    disabled = false,
    describedBy,
    onTypedChange,
    error,
}: {
    groupId: number;
    value: number[];
    onChange: (ids: number[], person?: PickerPerson) => void;
    people: ContactPeople;
    label: string;
    single?: boolean;
    locked?: number[];
    options?: PickerPerson[];
    currentUserId?: number;
    disabled?: boolean;
    describedBy?: string;
    // Reports the text in the field, so the parent can refuse to save a name that was not picked.
    onTypedChange?: (typed: string) => void;
    // A sentence for the field, shown when the parent refuses what is typed.
    error?: string;
}) {
    const inputId = useId();
    const listId = useId();
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const [known, setKnown] = useState<Record<number, string>>({});
    const search = useDebouncedValue(text.trim(), 300);

    const remote = useQuery({
        queryKey: ['group-contacts', groupId, 'member-search', search],
        queryFn: ({ signal }) =>
            api
                .get<BuddyPressMember[]>(`buddypress/v1/groups/${groupId}/members`, {
                    params: { search, per_page: 8, roles: ['admin', 'mod', 'member'] },
                    signal,
                })
                .then((res) => res.data.map((member) => ({ id: member.id, name: member.name }))),
        enabled: !options && open && search.length >= 2,
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    const needle = text.trim().toLocaleLowerCase();
    const candidates: PickerPerson[] = options
        ? options.filter((person) => !needle || person.name.toLocaleLowerCase().includes(needle))
        : search.length >= 2
          ? (remote.data ?? [])
          : [];
    const results = candidates.filter((person) => !value.includes(person.id)).slice(0, 8);
    const showList = open && (results.length > 0 || (!options && search.length >= 2));

    const nameOf = (id: number) =>
        people[String(id)]?.name || known[id] || personName(people, id, currentUserId);

    const choose = (person: PickerPerson) => {
        setKnown((current) => ({ ...current, [person.id]: person.name }));
        onChange(single ? [person.id] : [...value, person.id], person);
        setText('');
        setActive(0);
        onTypedChange?.('');
        if (single) setOpen(false);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => Math.min(index + 1, Math.max(0, results.length - 1)));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(0, index - 1));
        } else if (event.key === 'Enter' && showList && results[active]) {
            event.preventDefault();
            choose(results[active]);
        } else if (event.key === 'Escape') {
            setOpen(false);
        }
    };

    return (
        <div className="space-y-2">
            {value.length > 0 && (
                <ul className="flex flex-wrap gap-1.5" aria-label={label}>
                    {value.map((id) => {
                        const fixed = locked.includes(id);
                        const name = id === currentUserId ? __('You', 'iarf-network') : nameOf(id);
                        return (
                            <li
                                key={id}
                                className="inline-flex items-center gap-1 rounded-full border border-gray-200 bg-white py-0.5 pl-2.5 pr-1 text-sm text-gray-800"
                            >
                                {name}
                                {fixed || disabled ? (
                                    <span className="w-1" />
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onChange(value.filter((item) => item !== id))
                                        }
                                        className="inline-flex h-7 w-7 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-800"
                                        aria-label={sprintf(
                                            /* translators: %s: a member's name. */
                                            __('Remove %s', 'iarf-network'),
                                            name,
                                        )}
                                    >
                                        <Icon
                                            name="xmark"
                                            aria-hidden="true"
                                            className="h-3.5 w-3.5"
                                        />
                                    </button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {!(single && value.length > 0) && !disabled && (
                <div className="relative">
                    <label htmlFor={inputId} className="sr-only">
                        {label}
                    </label>
                    <input
                        id={inputId}
                        type="text"
                        role="combobox"
                        autoComplete="off"
                        aria-autocomplete="list"
                        aria-expanded={showList}
                        aria-controls={listId}
                        aria-describedby={describedBy}
                        aria-invalid={error ? true : undefined}
                        aria-activedescendant={
                            showList && results[active]
                                ? `${listId}-${results[active].id}`
                                : undefined
                        }
                        value={text}
                        placeholder={__('Type a member’s name', 'iarf-network')}
                        onChange={(event) => {
                            setText(event.target.value);
                            setOpen(true);
                            setActive(0);
                            onTypedChange?.(event.target.value);
                        }}
                        onFocus={() => setOpen(true)}
                        onBlur={() => setOpen(false)}
                        onKeyDown={onKeyDown}
                        className={inputClass}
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
                            className="absolute left-0 right-0 top-full z-30 mt-1 max-h-60 overflow-auto rounded-lg border border-gray-200 bg-white py-1 shadow-lg"
                        >
                            {results.length === 0 && (
                                <li className="px-3 py-2 text-sm text-gray-500" role="presentation">
                                    {remote.isFetching
                                        ? __('Searching...', 'iarf-network')
                                        : __('No members match.', 'iarf-network')}
                                </li>
                            )}
                            {results.map((person, index) => (
                                <li
                                    key={person.id}
                                    id={`${listId}-${person.id}`}
                                    role="option"
                                    aria-selected={index === active}
                                    onPointerDown={(event) => event.preventDefault()}
                                    onClick={() => choose(person)}
                                    className={`cursor-pointer px-3 py-2.5 text-sm text-gray-800 md:py-2 ${index === active ? 'bg-gray-100' : ''}`}
                                >
                                    {person.name}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
