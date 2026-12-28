import { useId, useRef, useState } from 'react';
import './resourceAuthoring.css';
import { __ } from '@/shared/i18n/wordpress';

export interface ResourceStartOption {
    id: string;
    label: string;
    detail?: string;
    depth: number;
}

interface Props {
    options: ResourceStartOption[];
    value?: string;
    selectedLabel?: string;
    disabled?: boolean;
    onChange: (id: string | null) => void;
}

/** Text filters the choices; only an explicit choice changes the reading position. */
export default function ResourceStartPicker({
    options,
    value,
    selectedLabel,
    disabled,
    onChange,
}: Props) {
    const id = useId();
    const listRef = useRef<HTMLUListElement>(null);
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [active, setActive] = useState(0);
    const choices = [
        { id: '', label: __('Beginning of document', 'iarf-network'), depth: 0 },
        ...options,
    ].filter((option) =>
        `${option.label} ${option.detail || ''}`
            .toLocaleLowerCase()
            .includes(search.toLocaleLowerCase()),
    );
    const expanded = open && !disabled;
    const activeIndex = Math.min(active, choices.length - 1);
    const selectionIndex = value ? options.findIndex((option) => option.id === value) : -1;
    const reopenIndex = value && selectionIndex < 0 ? -1 : selectionIndex + 1;
    const reveal = () => {
        setOpen(true);
        setSearch('');
        setActive(reopenIndex);
    };
    const choose = (option: ResourceStartOption) => {
        onChange(option.id || null);
        setOpen(false);
        setSearch('');
    };
    const activate = (index: number) => {
        setActive(index);
        listRef.current?.children[index]?.scrollIntoView({ block: 'nearest' });
    };
    return (
        <div
            className="lms-resource-start"
            onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) {
                    setOpen(false);
                    setSearch('');
                }
            }}
        >
            <label htmlFor={id} className="lms-resource-field-label">
                {__('Start at', 'iarf-network')}
            </label>
            <div className="lms-resource-start__control">
                <input
                    id={id}
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded={expanded}
                    aria-controls={`${id}-options`}
                    aria-activedescendant={
                        expanded && activeIndex >= 0 ? `${id}-option-${activeIndex}` : undefined
                    }
                    autoComplete="off"
                    className="iarf-ui-field iarf-ui-field--md"
                    disabled={disabled}
                    placeholder={__('Search chapters or sections', 'iarf-network')}
                    value={
                        expanded
                            ? search
                            : value
                              ? selectedLabel || __('Previously selected chapter', 'iarf-network')
                              : __('Beginning of document', 'iarf-network')
                    }
                    onFocus={reveal}
                    onClick={() => {
                        if (!expanded) reveal();
                    }}
                    onChange={(event) => {
                        setSearch(event.target.value);
                        setOpen(true);
                        setActive(0);
                    }}
                    onKeyDown={(event) => {
                        if (event.nativeEvent.isComposing) return;
                        if (
                            !expanded &&
                            !event.ctrlKey &&
                            !event.metaKey &&
                            !event.altKey &&
                            (event.key.length === 1 ||
                                event.key === 'Backspace' ||
                                event.key === 'Delete')
                        ) {
                            event.preventDefault();
                            setOpen(true);
                            setSearch(event.key.length === 1 ? event.key : '');
                            setActive(0);
                        } else if (event.key === 'Escape') {
                            if (expanded) {
                                event.preventDefault();
                                event.stopPropagation();
                            }
                            setOpen(false);
                            setSearch('');
                        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                            event.preventDefault();
                            if (!expanded) reveal();
                            else
                                activate(
                                    event.key === 'ArrowDown'
                                        ? Math.min(activeIndex + 1, choices.length - 1)
                                        : Math.max(activeIndex - 1, 0),
                                );
                        } else if (expanded && (event.key === 'Home' || event.key === 'End')) {
                            event.preventDefault();
                            activate(event.key === 'Home' ? 0 : choices.length - 1);
                        } else if (event.key === 'Enter') {
                            event.preventDefault();
                            event.stopPropagation();
                            if (!expanded) reveal();
                            else if (choices[activeIndex]) choose(choices[activeIndex]);
                        }
                    }}
                />
                <span className="lms-resource-start__chevron" aria-hidden="true">
                    ⌄
                </span>
            </div>
            {expanded && (
                <ul
                    id={`${id}-options`}
                    ref={listRef}
                    role="listbox"
                    aria-label={__('Reading positions', 'iarf-network')}
                    className="lms-resource-start__options"
                >
                    {choices.map((option, index) => (
                        <li
                            key={option.id}
                            id={`${id}-option-${index}`}
                            role="option"
                            aria-selected={(value || '') === option.id}
                            className={index === activeIndex ? 'is-active' : ''}
                            style={{
                                paddingInlineStart: `${0.75 + Math.min(option.depth, 4) * 0.75}rem`,
                            }}
                            onPointerDown={(event) => event.preventDefault()}
                            onClick={() => choose(option)}
                        >
                            <span>{option.label}</span>
                            {option.detail && (
                                <span className="lms-resource-hint">{option.detail}</span>
                            )}
                            {(value || '') === option.id && (
                                <span className="lms-resource-start__check" aria-hidden="true">
                                    ✓
                                </span>
                            )}
                        </li>
                    ))}
                    {!choices.length && (
                        <li role="presentation" className="lms-resource-hint">
                            {__('No matching chapters or sections.', 'iarf-network')}
                        </li>
                    )}
                </ul>
            )}
        </div>
    );
}
