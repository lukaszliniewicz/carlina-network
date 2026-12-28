import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import Icon from '@/shared/components/Icon';
import { TextField } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import type { FilterOption } from './directoryModels';

/** A list longer than this can be searched. */
const SEARCHABLE = 12;
/** The server takes no more answers to one filter. */
const MOST_ANSWERS = 20;

interface Props {
    label: string;
    options: FilterOption[];
    chosen: string[];
    /** One answer at most, such as a member type. */
    single?: boolean;
    onChange: (values: string[]) => void;
}

/** One filter: a button with its name, and the answers to tick behind it. */
export default function FilterMenu({ label, options, chosen, single = false, onChange }: Props) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    // The address, which holds the answers, follows a moment after each click. Until it does,
    // the boxes and the next click go by what was just ticked.
    const address = JSON.stringify(chosen);
    const [ticked, setTicked] = useState({ address, answers: chosen });
    if (ticked.address !== address) setTicked({ address, answers: chosen });
    const { answers } = ticked;
    const change = (next: string[]) => {
        setTicked({ address, answers: next });
        onChange(next);
    };
    const id = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const words = query.trim().toLocaleLowerCase();
    const shown = options.filter((option) => option.label.toLocaleLowerCase().includes(words));

    // A menu near the end of the row opens towards its start rather than out of sight.
    useLayoutEffect(() => {
        const panel = panelRef.current;
        const row = rootRef.current?.parentElement?.getBoundingClientRect();
        if (!panel || !row) return;
        const { left, right } = panel.getBoundingClientRect();
        panel.style.left = `${Math.max(row.left - left, Math.min(0, row.right - right))}px`;
    }, [open]);

    useEffect(() => {
        if (!open) return;
        rootRef.current?.querySelector('input')?.focus();
        const closeOutside = (event: PointerEvent) => {
            if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', closeOutside);
        return () => document.removeEventListener('pointerdown', closeOutside);
    }, [open]);

    return (
        <div
            ref={rootRef}
            className="filter-menu"
            onKeyDown={(event) => {
                if (event.key !== 'Escape' || !open) return;
                event.stopPropagation();
                setOpen(false);
                triggerRef.current?.focus();
            }}
            onBlur={(event) => {
                if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget))
                    setOpen(false);
            }}
        >
            <button
                ref={triggerRef}
                type="button"
                className="filter-menu__trigger"
                aria-expanded={open}
                aria-controls={open ? id : undefined}
                onClick={() => {
                    setQuery('');
                    setOpen(!open);
                }}
            >
                <span>{label}</span>
                {chosen.length > 0 && <span className="filter-menu__count">{chosen.length}</span>}
                <Icon name="chevron-down" />
            </button>
            {open && (
                <div
                    ref={panelRef}
                    id={id}
                    className="filter-menu__panel"
                    role="group"
                    aria-label={label}
                >
                    {options.length > SEARCHABLE && (
                        <TextField
                            icon="search"
                            aria-label={sprintf(
                                /* translators: %s: the name of a directory filter, such as "Country". */
                                __('Search in %s', 'iarf-network'),
                                label,
                            )}
                            placeholder={__('Search', 'iarf-network')}
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                        />
                    )}
                    <ul>
                        {shown.map((option) => (
                            <li key={option.value}>
                                <label>
                                    <input
                                        type={single ? 'radio' : 'checkbox'}
                                        name={id}
                                        checked={answers.includes(option.value)}
                                        disabled={
                                            !single &&
                                            answers.length >= MOST_ANSWERS &&
                                            !answers.includes(option.value)
                                        }
                                        onChange={(event) =>
                                            change(
                                                event.target.checked
                                                    ? [...(single ? [] : answers), option.value]
                                                    : answers.filter((one) => one !== option.value),
                                            )
                                        }
                                    />
                                    <span>{option.label}</span>
                                    {option.count !== undefined && (
                                        <span className="filter-menu__number">{option.count}</span>
                                    )}
                                </label>
                            </li>
                        ))}
                    </ul>
                    {shown.length === 0 && <p role="status">{__('No matches', 'iarf-network')}</p>}
                </div>
            )}
        </div>
    );
}
