import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { FocusEvent, ReactNode } from 'react';
import Icon from './Icon';
import { fitFloatingPanelToViewport } from './floatingPanelLayout';
import {
    getNavigationItemSignature,
    getVisibleNavigationRootIds,
} from './responsiveNavigationHelpers';
import { __, sprintf } from '@/shared/i18n/wordpress';

export type ResponsiveSelectionBarItem = {
    id: string;
    label: string;
    icon?: string;
    badge?: ReactNode;
    disabled?: boolean;
    /** @deprecated Hierarchy belongs in ResponsiveNavigationMenu. */
    parentId?: string;
    /** @deprecated Hierarchy belongs in ResponsiveNavigationMenu. */
    depth?: number;
    onSelect: () => void;
};

type ResponsiveSelectionBarProps = {
    items: ResponsiveSelectionBarItem[];
    activeId: string;
    ariaLabel: string;
    className?: string;
    size?: 'default' | 'large';
    moreLabel?: string;
};

const ITEM_GAP = 8;

export default function ResponsiveSelectionBar({
    items,
    activeId,
    ariaLabel,
    className = '',
    size = 'default',
    moreLabel,
}: ResponsiveSelectionBarProps) {
    const rootRef = useRef<HTMLDivElement>(null);
    const measurementRef = useRef<HTMLDivElement>(null);
    const moreMeasurementRef = useRef<HTMLButtonElement>(null);
    const moreButtonRef = useRef<HTMLButtonElement>(null);
    const selectionItemsRef = useRef(items);
    const panelId = `${useId().replace(/:/g, '')}-overflow-choices`;
    const signature = useMemo(() => getNavigationItemSignature(items), [items]);
    const [visibleIds, setVisibleIds] = useState<string[]>(() => items.map((item) => item.id));
    const [overflowOpen, setOverflowOpen] = useState(false);
    const visible = useMemo(() => new Set(visibleIds), [visibleIds]);
    const overflowItems = items.filter((item) => !visible.has(item.id));
    const itemClassName = size === 'large' ? 'px-4 py-3 text-base md:px-5' : 'px-3 py-2.5 text-sm';

    const closeOverflow = useCallback((returnFocus = false) => {
        setOverflowOpen(false);
        if (returnFocus) requestAnimationFrame(() => moreButtonRef.current?.focus());
    }, []);
    const closeOnFocusLeave = (event: FocusEvent<HTMLDivElement>) => {
        if (event.relatedTarget instanceof Node && rootRef.current?.contains(event.relatedTarget))
            return;
        if (event.relatedTarget) {
            closeOverflow();
            return;
        }
        // WebKit can report null while a pointer is moving focus inside the
        // disclosure. Outside pointers are handled by the document listener.
    };

    useLayoutEffect(() => {
        selectionItemsRef.current = items;
    }, [items]);

    useLayoutEffect(() => {
        const root = rootRef.current;
        const measurement = measurementRef.current;
        if (!root || !measurement) return undefined;

        const recalculate = () => {
            const widths = new Map(
                Array.from(measurement.children, (element) => [
                    element.getAttribute('data-tab-measure') ?? '',
                    element.getBoundingClientRect().width,
                ]),
            );
            const nextVisible = getVisibleNavigationRootIds(
                selectionItemsRef.current,
                widths,
                root.getBoundingClientRect().width,
                moreMeasurementRef.current?.getBoundingClientRect().width ?? 0,
                ITEM_GAP,
                activeId,
            );
            setVisibleIds((previous) =>
                previous.length === nextVisible.length &&
                previous.every((id, index) => id === nextVisible[index])
                    ? previous
                    : nextVisible,
            );
            setOverflowOpen(false);
        };

        recalculate();
        if (typeof ResizeObserver === 'undefined') return undefined;
        const observer = new ResizeObserver(recalculate);
        observer.observe(root);
        observer.observe(measurement);
        if (moreMeasurementRef.current) observer.observe(moreMeasurementRef.current);
        return () => observer.disconnect();
    }, [activeId, moreLabel, signature]);

    useEffect(() => {
        if (!overflowOpen) return undefined;
        const closeOnOutsidePointer = (event: PointerEvent) => {
            if (event.target instanceof Node && !rootRef.current?.contains(event.target))
                closeOverflow();
        };
        document.addEventListener('pointerdown', closeOnOutsidePointer);
        return () => document.removeEventListener('pointerdown', closeOnOutsidePointer);
    }, [closeOverflow, overflowOpen]);

    useEffect(() => {
        if (!overflowOpen) return undefined;
        const fitPanels = () =>
            rootRef.current
                ?.querySelectorAll<HTMLElement>('[data-responsive-floating-panel]')
                .forEach(fitFloatingPanelToViewport);
        fitPanels();
        window.addEventListener('resize', fitPanels);
        window.addEventListener('scroll', fitPanels, true);
        window.visualViewport?.addEventListener('resize', fitPanels);
        window.visualViewport?.addEventListener('scroll', fitPanels);
        return () => {
            window.removeEventListener('resize', fitPanels);
            window.removeEventListener('scroll', fitPanels, true);
            window.visualViewport?.removeEventListener('resize', fitPanels);
            window.visualViewport?.removeEventListener('scroll', fitPanels);
        };
    }, [overflowOpen]);

    const renderChoice = (item: ResponsiveSelectionBarItem, overflow = false) => {
        const active = item.id === activeId;
        return (
            <button
                key={`${overflow ? 'overflow' : 'visible'}:${item.id}`}
                type="button"
                data-responsive-choice={item.id}
                aria-pressed={active}
                disabled={item.disabled}
                onClick={(event) => {
                    if (overflow) closeOverflow(true);
                    else {
                        event.currentTarget.focus();
                        closeOverflow();
                    }
                    item.onSelect();
                }}
                className={`relative inline-flex flex-none items-center gap-2 whitespace-nowrap border-b-[3px] font-bold transition-colors ${itemClassName} ${
                    active
                        ? 'border-primary text-primary'
                        : 'border-transparent text-gray-500 hover:border-gray-200 hover:text-gray-800'
                } disabled:cursor-not-allowed disabled:opacity-40`}
            >
                {item.icon && <Icon name={item.icon} className="flex-none" />}
                <span>{item.label}</span>
                {item.badge}
            </button>
        );
    };

    return (
        <div
            ref={rootRef}
            className={`relative flex min-w-0 items-end gap-2 ${className}`}
            onKeyDown={(event) => {
                if (event.key === 'Escape' && overflowOpen) {
                    event.preventDefault();
                    closeOverflow(true);
                }
            }}
            onBlurCapture={closeOnFocusLeave}
        >
            <div
                ref={measurementRef}
                aria-hidden="true"
                className="pointer-events-none absolute -left-[10000px] top-0 flex items-end gap-2 invisible"
            >
                {items.map((item) => (
                    <div
                        key={item.id}
                        data-tab-measure={item.id}
                        className={`inline-flex items-center gap-2 whitespace-nowrap border-b-[3px] font-bold ${itemClassName}`}
                    >
                        {item.icon && <Icon name={item.icon} />}
                        <span>{item.label}</span>
                        {item.badge}
                    </div>
                ))}
            </div>
            <button
                ref={moreMeasurementRef}
                type="button"
                tabIndex={-1}
                aria-hidden="true"
                className="pointer-events-none absolute -left-[10000px] top-0 inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-lg border px-2 invisible"
            >
                <Icon name="ellipsis-vertical" />
                {moreLabel && <span>{moreLabel}</span>}
            </button>

            <div
                role="group"
                aria-label={ariaLabel}
                className="flex min-w-0 items-end gap-2 overflow-hidden"
            >
                {items.filter((item) => visible.has(item.id)).map((item) => renderChoice(item))}
            </div>

            {overflowItems.length > 0 && (
                <div className="relative ml-auto flex flex-none self-stretch items-center">
                    <button
                        ref={moreButtonRef}
                        type="button"
                        aria-label={
                            overflowItems.some((item) => item.id === activeId)
                                ? sprintf(
                                      /* translators: %s: label of the currently selected choice. */
                                      __('More sections, current selection: %s', 'iarf-network'),
                                      overflowItems.find((item) => item.id === activeId)?.label,
                                  )
                                : __('More sections', 'iarf-network')
                        }
                        aria-expanded={overflowOpen}
                        aria-controls={panelId}
                        onClick={(event) => {
                            event.currentTarget.focus();
                            setOverflowOpen((open) => !open);
                        }}
                        className={`flex h-9 items-center justify-center gap-1.5 rounded-lg border px-2 transition-colors ${
                            overflowItems.some((item) => item.id === activeId)
                                ? 'border-primary bg-blue-50 text-primary'
                                : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 hover:text-primary'
                        }`}
                    >
                        <Icon name="ellipsis-vertical" />
                        {moreLabel && <span className="text-sm font-bold">{moreLabel}</span>}
                    </button>
                    {overflowOpen && (
                        <div
                            data-responsive-floating-panel
                            id={panelId}
                            className="absolute right-0 top-full z-[100] mt-1 w-[min(20rem,calc(100vw-2rem))] overflow-y-auto rounded-xl border border-gray-200 bg-white p-2 shadow-xl"
                        >
                            <div
                                role="group"
                                aria-label={sprintf(
                                    /* translators: %s: name of the group of navigation choices. */
                                    __('%s more choices', 'iarf-network'),
                                    ariaLabel,
                                )}
                                className="flex flex-col items-stretch gap-1"
                            >
                                {overflowItems.map((item) => renderChoice(item, true))}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
