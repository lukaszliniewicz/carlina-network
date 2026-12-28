import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import type { FocusEvent, KeyboardEvent, MouseEvent, ReactNode } from 'react';
import Icon from './Icon';
import { toDocumentHref } from '../navigation/networkNavPolicy';
import { fitFloatingPanelToViewport } from './floatingPanelLayout';
import {
    getNavigationItemSignature,
    getVisibleNavigationRootIds,
    hasActiveNavigationDescendant,
} from './responsiveNavigationHelpers';
import type { NavigationItemLike } from './responsiveNavigationHelpers';
import { __ } from '@/shared/i18n/wordpress';

/** A destination, a non-interactive heading, or a branch of either. */
export type ResponsiveNavigationItem = NavigationItemLike & {
    icon?: string;
    badge?: ReactNode;
    /** Headings provide context for their children and are never interactive. */
    children?: ResponsiveNavigationItem[];
};

export type ResponsiveNavigationMenuProps = {
    items: ResponsiveNavigationItem[];
    activeId?: string;
    ariaLabel: string;
    className?: string;
    /** Optional visible label for the overflow disclosure, useful in compact/mobile layouts. */
    moreLabel?: string;
    /** Use when the active destination is not represented by a stable item id. */
    routeKey?: string;
    /**
     * Called for ordinary left-click navigation only. Call `event.preventDefault()`
     * here when handing navigation to a client-side router.
     */
    onNavigate?: (event: MouseEvent<HTMLAnchorElement>, item: ResponsiveNavigationItem) => void;
};

type NavigationTreeProps = {
    items: ResponsiveNavigationItem[];
    activeId?: string;
    baseId: string;
    expandedIds: ReadonlySet<string>;
    onToggle: (id: string) => void;
    onNavigate: (event: MouseEvent<HTMLAnchorElement>, item: ResponsiveNavigationItem) => void;
    registerTrigger: (id: string, element: HTMLButtonElement | null) => void;
    isActiveBranch: (item: ResponsiveNavigationItem) => boolean;
    level?: number;
    className?: string;
};

const ITEM_GAP = 6;
const ROOT_GAP_CLASS = 'gap-1.5';
const LIST_RESET_CLASS = 'm-0 list-none p-0';
const LIST_ITEM_RESET_CLASS = 'm-0 list-none p-0';
// Keep the real root controls and their off-screen measurements in lockstep.
const ROOT_ITEM_LAYOUT_CLASS =
    'inline-flex min-h-11 items-center gap-2 whitespace-nowrap border-b-[3px] px-3 py-2.5 text-sm font-bold sm:px-4 sm:text-base';

function isPlainPrimaryActivation(event: MouseEvent<HTMLAnchorElement>) {
    return (
        event.button === 0 && !event.metaKey && !event.altKey && !event.ctrlKey && !event.shiftKey
    );
}

function panelId(baseId: string, itemId: string) {
    return `${baseId}-${itemId.replace(/[^a-zA-Z0-9_-]/g, '-')}-panel`;
}

function NavigationTree({
    items,
    activeId,
    baseId,
    expandedIds,
    onToggle,
    onNavigate,
    registerTrigger,
    isActiveBranch,
    level = 0,
    className = '',
}: NavigationTreeProps) {
    return (
        <ul
            className={`${LIST_RESET_CLASS} ${className}`}
            aria-label={level ? undefined : __('Sections', 'iarf-network')}
        >
            {items.map((item) => (
                <NavigationTreeItem
                    key={item.id}
                    item={item}
                    activeId={activeId}
                    baseId={baseId}
                    expandedIds={expandedIds}
                    onToggle={onToggle}
                    onNavigate={onNavigate}
                    registerTrigger={registerTrigger}
                    isActiveBranch={isActiveBranch}
                    level={level}
                />
            ))}
        </ul>
    );
}

type NavigationTreeItemProps = Omit<NavigationTreeProps, 'items' | 'className'> & {
    item: ResponsiveNavigationItem;
};

function NavigationTreeItem({
    item,
    activeId,
    baseId,
    expandedIds,
    onToggle,
    onNavigate,
    registerTrigger,
    isActiveBranch,
    level = 0,
}: NavigationTreeItemProps) {
    const localTriggerRef = useRef<HTMLButtonElement>(null);
    const children = item.children ?? [];
    const hasChildren = children.length > 0;
    const active = item.id === activeId;
    const activeBranch = isActiveBranch(item);
    const controlsId = panelId(baseId, item.id);
    const expanded = expandedIds.has(item.id) || activeBranch;
    const indent = level ? 'pl-6' : '';
    const rowClass = `flex min-h-10 w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm font-bold transition-colors ${indent} ${
        active
            ? 'bg-blue-50 text-primary'
            : activeBranch
              ? 'text-primary'
              : 'text-gray-700 hover:bg-gray-50 hover:text-primary'
    }`;

    if (item.kind === 'heading') {
        return (
            <li className={`${LIST_ITEM_RESET_CLASS} py-1`}>
                <span
                    className={`block px-3 py-2 text-xs font-bold uppercase tracking-wider text-gray-500 ${indent}`}
                >
                    {item.label}
                </span>
                {hasChildren && (
                    <NavigationTree
                        items={children}
                        activeId={activeId}
                        baseId={baseId}
                        expandedIds={expandedIds}
                        onToggle={onToggle}
                        onNavigate={onNavigate}
                        registerTrigger={registerTrigger}
                        isActiveBranch={isActiveBranch}
                        level={level + 1}
                        className="space-y-1"
                    />
                )}
            </li>
        );
    }

    if (!hasChildren) {
        if (item.disabled || !item.href) {
            return (
                <li className={LIST_ITEM_RESET_CLASS}>
                    <span
                        aria-disabled="true"
                        className={`${rowClass} cursor-not-allowed opacity-40`}
                    >
                        {item.icon && <Icon name={item.icon} />}
                        <span className="min-w-0 flex-1 truncate">{item.label}</span>
                        {item.badge}
                    </span>
                </li>
            );
        }

        return (
            <li className={LIST_ITEM_RESET_CLASS}>
                <a
                    href={toDocumentHref(item.href)}
                    aria-current={active ? 'page' : undefined}
                    onClick={(event) => onNavigate(event, item)}
                    className={rowClass}
                >
                    {item.icon && <Icon name={item.icon} />}
                    <span className="min-w-0 flex-1 truncate">{item.label}</span>
                    {item.badge}
                </a>
            </li>
        );
    }

    if (item.disabled) {
        return (
            <li className={`${LIST_ITEM_RESET_CLASS} py-1`}>
                <span aria-disabled="true" className={`${rowClass} cursor-not-allowed opacity-40`}>
                    {item.icon && <Icon name={item.icon} />}
                    <span className="min-w-0 flex-1 truncate">{item.label}</span>
                    {item.badge}
                </span>
                <NavigationTree
                    items={children}
                    activeId={activeId}
                    baseId={baseId}
                    expandedIds={expandedIds}
                    onToggle={onToggle}
                    onNavigate={onNavigate}
                    registerTrigger={registerTrigger}
                    isActiveBranch={isActiveBranch}
                    level={level + 1}
                    className="space-y-1"
                />
            </li>
        );
    }

    return (
        <li
            className={`${LIST_ITEM_RESET_CLASS} py-1`}
            onKeyDown={(event) => {
                if (event.key !== 'Escape' || !expandedIds.has(item.id)) return;
                event.preventDefault();
                event.stopPropagation();
                onToggle(item.id);
                requestAnimationFrame(() => localTriggerRef.current?.focus());
            }}
        >
            <button
                ref={(element) => {
                    localTriggerRef.current = element;
                    registerTrigger(item.id, element);
                }}
                type="button"
                aria-expanded={expanded}
                aria-controls={controlsId}
                onClick={(event) => {
                    event.currentTarget.focus();
                    onToggle(item.id);
                }}
                className={rowClass}
            >
                {item.icon && <Icon name={item.icon} />}
                <span className="min-w-0 flex-1 truncate">{item.label}</span>
                {item.badge}
                <Icon name={expanded ? 'chevron-up' : 'chevron-down'} className="ml-auto" />
            </button>
            {expanded && (
                <div id={controlsId} className="ml-2 border-l border-gray-200 pl-2">
                    <NavigationTree
                        items={
                            item.href
                                ? [
                                      {
                                          ...item,
                                          label: __('Overview', 'iarf-network'),
                                          children: undefined,
                                          kind: undefined,
                                      },
                                      ...children,
                                  ]
                                : children
                        }
                        activeId={activeId}
                        baseId={baseId}
                        expandedIds={expandedIds}
                        onToggle={onToggle}
                        onNavigate={onNavigate}
                        registerTrigger={registerTrigger}
                        isActiveBranch={isActiveBranch}
                        level={level + 1}
                        className="space-y-1"
                    />
                </div>
            )}
        </li>
    );
}

function NavigationRootItem({
    item,
    activeId,
    baseId,
    open,
    onToggle,
    onNavigate,
    registerTrigger,
    isActiveBranch,
    expandedIds,
    onTreeToggle,
}: {
    item: ResponsiveNavigationItem;
    activeId?: string;
    baseId: string;
    open: boolean;
    onToggle: () => void;
    onNavigate: (event: MouseEvent<HTMLAnchorElement>, item: ResponsiveNavigationItem) => void;
    registerTrigger: (id: string, element: HTMLButtonElement | null) => void;
    isActiveBranch: (item: ResponsiveNavigationItem) => boolean;
    expandedIds: ReadonlySet<string>;
    onTreeToggle: (itemId: string) => void;
}) {
    const children = item.children ?? [];
    const hasChildren = children.length > 0;
    const activeBranch = isActiveBranch(item);
    const controlsId = panelId(baseId, item.id);
    const itemClass = `relative ${ROOT_ITEM_LAYOUT_CLASS} transition-colors ${
        activeBranch
            ? 'border-primary text-primary'
            : 'border-transparent text-gray-500 hover:border-gray-200 hover:text-gray-800'
    }`;

    if (item.kind === 'heading' && !hasChildren) {
        return (
            <li
                className={`${LIST_ITEM_RESET_CLASS} px-3 py-2.5 text-xs font-bold uppercase tracking-wider text-gray-500 sm:px-4`}
            >
                {item.label}
            </li>
        );
    }

    if (!hasChildren) {
        if (item.disabled || !item.href) {
            return (
                <li className={LIST_ITEM_RESET_CLASS}>
                    <span
                        aria-disabled="true"
                        className={`${itemClass} cursor-not-allowed opacity-40`}
                    >
                        {item.icon && <Icon name={item.icon} />}
                        <span>{item.label}</span>
                        {item.badge}
                    </span>
                </li>
            );
        }
        return (
            <li className={LIST_ITEM_RESET_CLASS}>
                <a
                    href={toDocumentHref(item.href)}
                    aria-current={item.id === activeId ? 'page' : undefined}
                    onClick={(event) => onNavigate(event, item)}
                    className={itemClass}
                >
                    {item.icon && <Icon name={item.icon} />}
                    <span>{item.label}</span>
                    {item.badge}
                </a>
            </li>
        );
    }

    if (item.disabled) {
        return (
            <li className={LIST_ITEM_RESET_CLASS}>
                <span aria-disabled="true" className={`${itemClass} cursor-not-allowed opacity-40`}>
                    {item.icon && <Icon name={item.icon} />}
                    <span>{item.label}</span>
                    {item.badge}
                </span>
            </li>
        );
    }

    return (
        <li className={`${LIST_ITEM_RESET_CLASS} relative`}>
            <button
                ref={(element) => registerTrigger(item.id, element)}
                type="button"
                aria-expanded={open}
                aria-controls={controlsId}
                onClick={(event) => {
                    event.currentTarget.focus();
                    onToggle();
                }}
                className={itemClass}
            >
                {item.icon && <Icon name={item.icon} />}
                <span>{item.label}</span>
                {item.badge}
                <Icon name={open ? 'chevron-up' : 'chevron-down'} />
            </button>
            {open && (
                <div
                    data-responsive-floating-panel
                    id={controlsId}
                    className="absolute left-0 top-full z-[100] mt-1 w-[min(22rem,calc(100vw-2rem))] overflow-y-auto rounded-xl border border-gray-200 bg-white p-2 shadow-xl"
                >
                    <NavigationTree
                        items={
                            item.href
                                ? [
                                      {
                                          ...item,
                                          label: __('Overview', 'iarf-network'),
                                          children: undefined,
                                          kind: undefined,
                                      },
                                      ...children,
                                  ]
                                : children
                        }
                        activeId={activeId}
                        baseId={baseId}
                        expandedIds={expandedIds}
                        onToggle={onTreeToggle}
                        onNavigate={onNavigate}
                        registerTrigger={registerTrigger}
                        isActiveBranch={isActiveBranch}
                        className="space-y-1"
                    />
                </div>
            )}
        </li>
    );
}

export default function ResponsiveNavigationMenu({
    items,
    activeId,
    ariaLabel,
    className = '',
    moreLabel,
    routeKey,
    onNavigate,
}: ResponsiveNavigationMenuProps) {
    const rootRef = useRef<HTMLElement>(null);
    const measurementRef = useRef<HTMLUListElement>(null);
    const moreMeasurementRef = useRef<HTMLButtonElement>(null);
    const triggerRef = useRef(new Map<string, HTMLButtonElement>());
    const navigationItemsRef = useRef(items);
    const navigationId = useId().replace(/:/g, '');
    const signature = useMemo(() => getNavigationItemSignature(items), [items]);
    const navigationStateKey = `${signature}\u001d${activeId ?? ''}\u001d${routeKey ?? ''}`;
    const [visibleRootIds, setVisibleRootIds] = useState<string[]>(() =>
        items.map((item) => item.id),
    );
    const [openSurface, setOpenSurface] = useState<string | null>(null);
    const [expandedIds, setExpandedIds] = useState<Set<string>>(() => new Set());
    const [disclosureStateKey, setDisclosureStateKey] = useState(navigationStateKey);

    const isActiveBranch = (item: ResponsiveNavigationItem) =>
        hasActiveNavigationDescendant(item, activeId);
    const visibleRoots = useMemo(() => new Set(visibleRootIds), [visibleRootIds]);
    const overflowRoots = items.filter((item) => !visibleRoots.has(item.id));
    const registerTrigger = (itemId: string, element: HTMLButtonElement | null) => {
        if (element) triggerRef.current.set(itemId, element);
        else triggerRef.current.delete(itemId);
    };
    const disclosuresAreCurrent = disclosureStateKey === navigationStateKey;
    const currentOpenSurface = disclosuresAreCurrent ? openSurface : null;
    const currentExpandedIds = disclosuresAreCurrent ? expandedIds : new Set<string>();
    const closeDisclosures = useCallback(
        (returnFocus = false) => {
            const focusId = currentOpenSurface;
            setDisclosureStateKey(navigationStateKey);
            setOpenSurface(null);
            setExpandedIds(new Set());
            if (returnFocus && focusId)
                requestAnimationFrame(() => triggerRef.current.get(focusId)?.focus());
        },
        [currentOpenSurface, navigationStateKey],
    );

    useLayoutEffect(() => {
        navigationItemsRef.current = items;
    }, [items]);

    useLayoutEffect(() => {
        const root = rootRef.current;
        const measurement = measurementRef.current;
        if (!root || !measurement) return undefined;

        const recalculate = () => {
            const widths = new Map(
                Array.from(measurement.children, (element) => [
                    element.getAttribute('data-navigation-root') ?? '',
                    element.getBoundingClientRect().width,
                ]),
            );
            const availableWidth = root.getBoundingClientRect().width;
            const moreWidth = moreMeasurementRef.current?.getBoundingClientRect().width ?? 0;
            const nextVisible = getVisibleNavigationRootIds(
                navigationItemsRef.current,
                widths,
                availableWidth,
                moreWidth,
                ITEM_GAP,
                activeId,
            );

            setVisibleRootIds((previous) =>
                previous.length === nextVisible.length &&
                previous.every((item, index) => item === nextVisible[index])
                    ? previous
                    : nextVisible,
            );
            setDisclosureStateKey(navigationStateKey);
            setOpenSurface(null);
            setExpandedIds(new Set());
        };

        recalculate();
        if (typeof ResizeObserver === 'undefined') return undefined;
        const observer = new ResizeObserver(recalculate);
        observer.observe(root);
        observer.observe(measurement);
        if (moreMeasurementRef.current) observer.observe(moreMeasurementRef.current);
        return () => observer.disconnect();
    }, [activeId, navigationStateKey, signature]);

    useEffect(() => {
        if (!currentOpenSurface) return undefined;
        const closeOnOutsidePointer = (event: PointerEvent) => {
            if (event.target instanceof Node && !rootRef.current?.contains(event.target))
                closeDisclosures();
        };
        document.addEventListener('pointerdown', closeOnOutsidePointer);
        return () => document.removeEventListener('pointerdown', closeOnOutsidePointer);
    }, [closeDisclosures, currentOpenSurface]);

    useEffect(() => {
        if (!currentOpenSurface) return undefined;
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
    }, [currentOpenSurface, expandedIds]);

    const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
        if (event.key !== 'Escape' || !currentOpenSurface) return;
        event.preventDefault();
        event.stopPropagation();
        closeDisclosures(true);
    };
    const onBlur = (event: FocusEvent<HTMLElement>) => {
        if (event.relatedTarget instanceof Node && rootRef.current?.contains(event.relatedTarget))
            return;
        if (event.relatedTarget) {
            closeDisclosures();
            return;
        }
        // WebKit can report null while a pointer is moving focus inside the
        // disclosure. Outside pointers are handled by the document listener.
    };
    const onTreeToggle = (itemId: string) => {
        setDisclosureStateKey(navigationStateKey);
        setExpandedIds((previous) => {
            const next = new Set(disclosuresAreCurrent ? previous : []);
            if (next.has(itemId)) next.delete(itemId);
            else next.add(itemId);
            return next;
        });
    };
    const onAnchorNavigate = (
        event: MouseEvent<HTMLAnchorElement>,
        item: ResponsiveNavigationItem,
    ) => {
        if (!isPlainPrimaryActivation(event)) return;
        closeDisclosures();
        onNavigate?.(event, item);
    };

    return (
        <nav
            ref={rootRef}
            aria-label={ariaLabel}
            onKeyDown={onKeyDown}
            onBlurCapture={onBlur}
            className={`relative min-w-0 ${className}`}
        >
            <ul
                ref={measurementRef}
                aria-hidden="true"
                className={`pointer-events-none absolute -left-[10000px] top-0 flex items-end ${ROOT_GAP_CLASS} ${LIST_RESET_CLASS} whitespace-nowrap invisible`}
            >
                {items.map((item) => (
                    <li
                        key={item.id}
                        data-navigation-root={item.id}
                        className={`${LIST_ITEM_RESET_CLASS} ${ROOT_ITEM_LAYOUT_CLASS}`}
                    >
                        {item.icon && <Icon name={item.icon} />}
                        <span>{item.label}</span>
                        {item.badge}
                        {item.children?.length ? <Icon name="chevron-down" /> : null}
                    </li>
                ))}
            </ul>
            <button
                ref={moreMeasurementRef}
                type="button"
                tabIndex={-1}
                aria-hidden="true"
                className="pointer-events-none absolute -left-[10000px] top-0 inline-flex h-9 items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border px-2 invisible"
            >
                <Icon name="ellipsis-vertical" />
                {moreLabel && <span>{moreLabel}</span>}
            </button>
            <div className={`flex min-w-0 items-end ${ROOT_GAP_CLASS}`}>
                <ul className={`flex min-w-0 items-end ${ROOT_GAP_CLASS} ${LIST_RESET_CLASS}`}>
                    {items
                        .filter((item) => visibleRoots.has(item.id))
                        .map((item) => (
                            <NavigationRootItem
                                key={item.id}
                                item={item}
                                activeId={activeId}
                                baseId={navigationId}
                                open={currentOpenSurface === item.id}
                                onToggle={() => {
                                    setDisclosureStateKey(navigationStateKey);
                                    setExpandedIds(new Set());
                                    setOpenSurface((current) =>
                                        disclosuresAreCurrent && current === item.id
                                            ? null
                                            : item.id,
                                    );
                                }}
                                onNavigate={onAnchorNavigate}
                                registerTrigger={registerTrigger}
                                isActiveBranch={isActiveBranch}
                                expandedIds={currentExpandedIds}
                                onTreeToggle={onTreeToggle}
                            />
                        ))}
                </ul>
                {overflowRoots.length > 0 && (
                    <div className="relative ml-auto flex flex-none self-stretch items-center">
                        <button
                            ref={(element) => registerTrigger('more', element)}
                            type="button"
                            aria-label={__('More sections', 'iarf-network')}
                            aria-expanded={currentOpenSurface === 'more'}
                            aria-controls={`${navigationId}-more-panel`}
                            onClick={(event) => {
                                event.currentTarget.focus();
                                setDisclosureStateKey(navigationStateKey);
                                setExpandedIds(new Set());
                                setOpenSurface((current) =>
                                    disclosuresAreCurrent && current === 'more' ? null : 'more',
                                );
                            }}
                            className={`flex h-9 items-center justify-center gap-1.5 rounded-lg border px-2 transition-colors ${overflowRoots.some(isActiveBranch) ? 'border-primary bg-blue-50 text-primary' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 hover:text-primary'}`}
                        >
                            <Icon name="ellipsis-vertical" />
                            {moreLabel && <span className="text-sm font-bold">{moreLabel}</span>}
                        </button>
                        {currentOpenSurface === 'more' && (
                            <div
                                data-responsive-floating-panel
                                id={`${navigationId}-more-panel`}
                                className="absolute right-0 top-full z-[100] mt-1 w-[min(24rem,calc(100vw-2rem))] overflow-y-auto rounded-xl border border-gray-200 bg-white p-2 shadow-xl"
                            >
                                <NavigationTree
                                    items={overflowRoots}
                                    activeId={activeId}
                                    baseId={navigationId}
                                    expandedIds={currentExpandedIds}
                                    onToggle={onTreeToggle}
                                    onNavigate={onAnchorNavigate}
                                    registerTrigger={registerTrigger}
                                    isActiveBranch={isActiveBranch}
                                    className="space-y-1"
                                />
                            </div>
                        )}
                    </div>
                )}
            </div>
        </nav>
    );
}
