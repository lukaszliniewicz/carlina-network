import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { CSSProperties, KeyboardEvent, ReactNode } from 'react';
import Icon from '@/shared/components/Icon';
import ScopedPortal from '@/shared/components/ScopedPortal';
import {
    filterTimezoneOptions,
    formatTimezoneLabel,
    getTimezoneOptions,
    isValidTimezone,
    type TimezoneOption,
} from '@/shared/utils/timezoneOptions';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

interface TimezoneComboboxProps {
    value: string;
    onChange: (timezone: string) => void;
    label: ReactNode;
    id?: string;
    disabled?: boolean;
    required?: boolean;
    description?: ReactNode;
    className?: string;
    labelClassName?: string;
    inputClassName?: string;
    descriptionClassName?: string;
}

interface PopupPosition {
    bottom?: number;
    left: number;
    maxHeight: number;
    top?: number;
    width: number;
}

const popupMargin = 8;
const popupGap = 4;
const desiredPopupHeight = 288;

const optionDomId = (listboxId: string, index: number): string => `${listboxId}-option-${index}`;

export default function TimezoneCombobox({
    value,
    onChange,
    label,
    id,
    disabled = false,
    required = false,
    description,
    className = '',
    labelClassName = 'mb-1 block text-sm font-bold text-gray-700',
    inputClassName = '',
    descriptionClassName = '',
}: TimezoneComboboxProps) {
    const generatedId = useId();
    const inputId = id ?? `timezone-${generatedId}`;
    const listboxId = `${inputId}-listbox`;
    const descriptionId = description ? `${inputId}-description` : undefined;
    const errorId = `${inputId}-error`;
    const containerRef = useRef<HTMLDivElement>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const listboxRef = useRef<HTMLUListElement>(null);
    const optionElementsRef = useRef(new Map<string, HTMLLIElement>());

    const [hasOpened, setHasOpened] = useState(false);
    // Formatting every runtime timezone is only needed after interaction. Keep
    // the resulting options stable across later close/reopen cycles.
    const options = useMemo(() => (hasOpened ? getTimezoneOptions(value) : []), [hasOpened, value]);
    const selectedOption = useMemo(
        () => options.find((option) => option.value === value),
        [options, value],
    );
    const fallbackLabel = useMemo(() => formatTimezoneLabel(value), [value]);
    const validValue = useMemo(() => isValidTimezone(value), [value]);
    const selectedLabel = selectedOption?.label ?? fallbackLabel;
    const hasInvalidValue = value.length > 0 && !validValue;

    const [isOpen, setIsOpen] = useState(false);
    const [hasUserQuery, setHasUserQuery] = useState(false);
    const [inputText, setInputText] = useState(selectedLabel);
    const [activeValue, setActiveValue] = useState<string | null>(validValue ? value : null);
    const [popupPosition, setPopupPosition] = useState<PopupPosition | null>(null);
    const [scrollTop, setScrollTop] = useState(0);
    const [optionHeight, setOptionHeight] = useState(52);

    const filteredOptions = useMemo(
        () => (hasUserQuery ? filterTimezoneOptions(options, inputText) : options),
        [hasUserQuery, inputText, options],
    );
    const resolvedActiveValue =
        activeValue && filteredOptions.some((option) => option.value === activeValue)
            ? activeValue
            : filteredOptions.some((option) => option.value === value)
              ? value
              : (filteredOptions[0]?.value ?? null);

    const closeMenu = useCallback(() => {
        setIsOpen(false);
        setHasUserQuery(false);
        setInputText(selectedLabel);
        setActiveValue(selectedOption?.value ?? null);
    }, [selectedLabel, selectedOption?.value]);

    const openMenu = useCallback(() => {
        if (disabled) return;
        setHasOpened(true);
        setScrollTop(0);
        setInputText(selectedLabel);
        setHasUserQuery(false);
        setActiveValue(selectedOption?.value ?? options[0]?.value ?? null);
        setIsOpen(true);
        inputRef.current?.select();
        window.requestAnimationFrame(() => {
            const input = inputRef.current;
            // A delayed focus selection must never replace a query already typed.
            if (input && document.activeElement === input && input.value === selectedLabel)
                input.select();
        });
    }, [disabled, options, selectedLabel, selectedOption?.value]);

    const commitOption = useCallback(
        (option: TimezoneOption) => {
            onChange(option.value);
            setInputText(option.label);
            setHasUserQuery(false);
            setActiveValue(option.value);
            setIsOpen(false);
            inputRef.current?.focus({ preventScroll: true });
        },
        [onChange],
    );

    const updatePopupPosition = useCallback(() => {
        const inputElement = inputRef.current;
        if (!inputElement || typeof window === 'undefined') return;

        const rect = inputElement.getBoundingClientRect();
        setOptionHeight(
            parseFloat(window.getComputedStyle(document.documentElement).fontSize) * 3.25,
        );
        const visualViewport = window.visualViewport;
        const viewportLeft = visualViewport?.offsetLeft ?? 0;
        const viewportTop = visualViewport?.offsetTop ?? 0;
        const viewportWidth = visualViewport?.width ?? window.innerWidth;
        const viewportHeight = visualViewport?.height ?? window.innerHeight;
        const viewportRight = viewportLeft + viewportWidth;
        const viewportBottom = viewportTop + viewportHeight;
        const spaceBelow = viewportBottom - rect.bottom - popupMargin - popupGap;
        const spaceAbove = rect.top - viewportTop - popupMargin - popupGap;
        const placeAbove = spaceBelow < 192 && spaceAbove > spaceBelow;
        const availableHeight = Math.max(48, placeAbove ? spaceAbove : spaceBelow);
        const width = Math.min(
            Math.max(rect.width, 320),
            Math.max(1, viewportWidth - popupMargin * 2),
        );
        const left = Math.max(
            viewportLeft + popupMargin,
            Math.min(rect.left, viewportRight - width - popupMargin),
        );

        setPopupPosition({
            left,
            width,
            maxHeight: Math.min(desiredPopupHeight, availableHeight),
            ...(placeAbove
                ? { bottom: window.innerHeight - rect.top + popupGap }
                : { top: rect.bottom + popupGap }),
        });
    }, []);

    useLayoutEffect(() => {
        if (!isOpen) return;

        updatePopupPosition();
        window.addEventListener('resize', updatePopupPosition);
        window.addEventListener('scroll', updatePopupPosition, true);
        window.visualViewport?.addEventListener('resize', updatePopupPosition);
        window.visualViewport?.addEventListener('scroll', updatePopupPosition);
        return () => {
            window.removeEventListener('resize', updatePopupPosition);
            window.removeEventListener('scroll', updatePopupPosition, true);
            window.visualViewport?.removeEventListener('resize', updatePopupPosition);
            window.visualViewport?.removeEventListener('scroll', updatePopupPosition);
        };
    }, [isOpen, updatePopupPosition]);

    useEffect(() => {
        if (!isOpen) return;
        const activeOption = resolvedActiveValue
            ? optionElementsRef.current.get(resolvedActiveValue)
            : null;
        activeOption?.scrollIntoView({ block: 'nearest' });
    }, [filteredOptions, isOpen, resolvedActiveValue]);

    useEffect(() => {
        if (!isOpen) return;
        const handlePointerDown = (event: PointerEvent) => {
            const target = event.target as Node;
            if (containerRef.current?.contains(target) || listboxRef.current?.contains(target))
                return;
            closeMenu();
        };
        document.addEventListener('pointerdown', handlePointerDown, true);
        return () => document.removeEventListener('pointerdown', handlePointerDown, true);
    }, [closeMenu, isOpen]);

    const moveActiveOption = (direction: 1 | -1) => {
        if (filteredOptions.length === 0) return;
        const currentIndex = filteredOptions.findIndex(
            (option) => option.value === resolvedActiveValue,
        );
        const nextIndex =
            currentIndex < 0
                ? direction === 1
                    ? 0
                    : filteredOptions.length - 1
                : (currentIndex + direction + filteredOptions.length) % filteredOptions.length;
        setActiveValue(filteredOptions[nextIndex].value);
    };

    const handleKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                if (!isOpen) openMenu();
                else moveActiveOption(1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                if (!isOpen) openMenu();
                else moveActiveOption(-1);
                break;
            case 'Enter': {
                // Enter never submits the form the picker sits in, whether or not its list is open.
                event.preventDefault();
                if (!isOpen) return;
                const option = filteredOptions.find(
                    (candidate) => candidate.value === resolvedActiveValue,
                );
                if (option) commitOption(option);
                break;
            }
            case 'Escape':
                if (!isOpen) return;
                event.preventDefault();
                event.stopPropagation();
                closeMenu();
                break;
            case 'Tab':
                if (isOpen) closeMenu();
                break;
            default:
                break;
        }
    };

    const describedBy =
        [descriptionId, hasInvalidValue ? errorId : undefined].filter(Boolean).join(' ') ||
        undefined;
    const activeIndex = filteredOptions.findIndex((option) => option.value === resolvedActiveValue);
    const firstVisible = Math.max(0, Math.floor(scrollTop / optionHeight) - 3);
    const visibleCount =
        Math.ceil((popupPosition?.maxHeight ?? desiredPopupHeight) / optionHeight) + 6;
    const renderedIndices = new Set(
        Array.from(
            { length: Math.min(visibleCount, Math.max(0, filteredOptions.length - firstVisible)) },
            (_, offset) => firstVisible + offset,
        ),
    );
    // Keep the active option mounted even outside the scroll window, so its
    // aria-activedescendant and scrollIntoView target are always valid.
    if (activeIndex >= 0) renderedIndices.add(activeIndex);

    return (
        <div ref={containerRef} className={className} data-timezone-combobox="true">
            <label htmlFor={inputId} className={labelClassName}>
                {label}
                {required ? ' *' : ''}
            </label>
            <div className="relative">
                <input
                    ref={inputRef}
                    id={inputId}
                    type="text"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-controls={listboxId}
                    aria-describedby={describedBy}
                    aria-errormessage={hasInvalidValue ? errorId : undefined}
                    aria-expanded={isOpen}
                    aria-haspopup="listbox"
                    aria-invalid={hasInvalidValue || undefined}
                    aria-required={required || undefined}
                    aria-activedescendant={
                        isOpen && activeIndex >= 0 ? optionDomId(listboxId, activeIndex) : undefined
                    }
                    autoComplete="off"
                    spellCheck={false}
                    disabled={disabled}
                    required={required}
                    value={isOpen ? inputText : selectedLabel}
                    onChange={(event) => {
                        const nextQuery = event.target.value;
                        setHasOpened(true);
                        setScrollTop(0);
                        listboxRef.current?.scrollTo({ top: 0 });
                        setInputText(nextQuery);
                        setHasUserQuery(true);
                        setActiveValue(filterTimezoneOptions(options, nextQuery)[0]?.value ?? null);
                        if (!isOpen) setIsOpen(true);
                    }}
                    onClick={() => {
                        if (!isOpen) openMenu();
                    }}
                    onFocus={() => {
                        if (!isOpen) openMenu();
                    }}
                    onBlur={() => {
                        window.requestAnimationFrame(() => {
                            const focused = document.activeElement;
                            if (
                                focused &&
                                (containerRef.current?.contains(focused) ||
                                    listboxRef.current?.contains(focused))
                            )
                                return;
                            closeMenu();
                        });
                    }}
                    onKeyDown={handleKeyDown}
                    className={`w-full rounded-lg border border-gray-300 bg-white p-2.5 pr-10 text-sm text-gray-900 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500 ${inputClassName}`}
                />
                <Icon
                    name="chevron-down"
                    aria-hidden="true"
                    className={`pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 transition-transform ${isOpen ? 'rotate-180' : ''}`}
                />
            </div>
            {description && (
                <p
                    id={descriptionId}
                    className={`mt-1 text-xs text-gray-500 ${descriptionClassName}`}
                >
                    {description}
                </p>
            )}
            {hasInvalidValue && (
                <p id={errorId} className="mt-1 text-xs font-medium text-red-600">
                    {__(
                        'This stored timezone is no longer recognized. Choose a valid timezone.',
                        'iarf-network',
                    )}
                </p>
            )}
            <span className="sr-only" aria-live="polite">
                {isOpen
                    ? sprintf(
                          _n(
                              '%d timezone available.',
                              '%d timezones available.',
                              filteredOptions.length,
                              'iarf-network',
                          ),
                          filteredOptions.length,
                      )
                    : ''}
            </span>

            {isOpen && popupPosition && (
                <ScopedPortal>
                    <ul
                        ref={listboxRef}
                        id={listboxId}
                        role="listbox"
                        aria-label={__('Timezone options', 'iarf-network')}
                        className="fixed z-[11000] m-0 list-none overflow-y-auto overscroll-contain rounded-lg border border-gray-200 bg-white p-1 shadow-xl"
                        style={popupPosition as CSSProperties}
                        onMouseDown={(event) => event.preventDefault()}
                        onScroll={(event) => setScrollTop(event.currentTarget.scrollTop)}
                    >
                        {filteredOptions.length > 0 && (
                            <li
                                role="presentation"
                                aria-hidden="true"
                                style={{ height: `${filteredOptions.length * 3.25}rem` }}
                            />
                        )}
                        {[...renderedIndices]
                            .sort((a, b) => a - b)
                            .map((index) => {
                                const option = filteredOptions[index];
                                const isSelected = option.value === value;
                                const isActive = option.value === resolvedActiveValue;
                                return (
                                    <li
                                        key={option.value}
                                        ref={(node) => {
                                            if (node)
                                                optionElementsRef.current.set(option.value, node);
                                            else optionElementsRef.current.delete(option.value);
                                        }}
                                        id={optionDomId(listboxId, index)}
                                        role="option"
                                        aria-selected={isSelected}
                                        aria-posinset={index + 1}
                                        aria-setsize={filteredOptions.length}
                                        style={{ top: `calc(${index} * 3.25rem + 0.25rem)` }}
                                        className={`absolute left-1 right-1 flex h-[3.25rem] cursor-pointer items-center justify-between gap-3 rounded-md px-3 py-2 text-sm ${isActive ? 'bg-primary-subtle text-primary-dark' : 'text-gray-700 hover:bg-gray-50'}`}
                                        onPointerMove={() => setActiveValue(option.value)}
                                        onClick={() => commitOption(option)}
                                    >
                                        <span className="min-w-0">
                                            <span className="block truncate font-medium">
                                                {option.label}
                                            </span>
                                            {(option.value !== 'UTC' || option.isDetected) && (
                                                <span className="block truncate text-xs text-gray-500">
                                                    {option.value !== 'UTC' ? option.value : ''}
                                                    {option.value !== 'UTC' && option.isDetected
                                                        ? ' · '
                                                        : ''}
                                                    {option.isDetected
                                                        ? __(
                                                              'Detected on this device',
                                                              'iarf-network',
                                                          )
                                                        : ''}
                                                </span>
                                            )}
                                        </span>
                                        {isSelected && (
                                            <Icon
                                                name="check"
                                                aria-hidden="true"
                                                className="shrink-0 text-primary"
                                            />
                                        )}
                                    </li>
                                );
                            })}
                        {filteredOptions.length === 0 && (
                            <li className="m-0 list-none px-3 py-4 text-center text-sm text-gray-500">
                                {__('No matching timezones.', 'iarf-network')}
                            </li>
                        )}
                    </ul>
                </ScopedPortal>
            )}
        </div>
    );
}
