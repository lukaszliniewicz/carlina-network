import {
    lazy,
    Suspense,
    useEffect,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent,
    type MouseEvent,
    type ReactNode,
} from 'react';
import { useAppearanceSurface } from '@/shared/appearance/useAppearanceSurface';
import AppearanceControl from '@/shared/appearance/AppearanceControl';
import { useAppInstall } from '@/shared/hooks/useAppInstall';
import { useSidebarGroups } from '@/shared/hooks/useSidebarGroups';
import { __ } from '@/shared/i18n/wordpress';
import { signOutFromLink } from '@/shared/push/leavePushDevice';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import ScopedPortal from '../ScopedPortal';
import Icon, { type ShellIconName } from '../ShellIcon';
import { currentEntry, isSubmenu, sidebarMenu, sidebarPaths, type SidebarPanelName } from './menu';
import SidebarMenuList from './SidebarMenuList';
import type { GoTo, SidebarGroup, SidebarLinkComponent } from './types';
import { useHoverSettling } from './useHoverSettling';
import { isDrawerWidth, onDrawerWidthChange, type useSidebarDrawer } from './useSidebarDrawer';

const PANEL_ID = 'iarf-network-sidebar-panel';
const loadPanel = () => import('./SidebarPanel');
const SidebarPanel = lazy(() => loadChunkWithRecovery(loadPanel));
const warmPanel = () => void loadPanel().catch(() => undefined);

export interface SidebarFrameProps {
    drawer: ReturnType<typeof useSidebarDrawer>;
    pathname: string;
    /** Changes with every page that opens without loading a document. */
    routeKey?: string;
    counts: { messages: number; notifications: number; reports: number };
    Link: SidebarLinkComponent;
    go: GoTo;
    /** Turning on alerts in this browser, where the surface offers it. */
    alerts?: { busy: boolean; turnOn: () => void };
}

/**
 * The menu beside every page. The app and the rest of the site differ only in how a link is
 * followed, so both hand that over and share everything else.
 */
export default function SidebarFrame({
    drawer,
    pathname,
    routeKey = '',
    counts,
    Link,
    go,
    alerts,
}: SidebarFrameProps) {
    const settings: Partial<NonNullable<Window['IARF_Settings']>> = window.IARF_Settings || {};
    const status = String(settings.approval_status || 'approved');
    const isApproved = status === 'approved';
    const name = String(settings.user_name || __('User', 'iarf-network'));
    const { root, me } = sidebarPaths(settings);
    const { isOpen, setIsOpen, close: closeDrawer } = drawer;

    const sidebarRef = useRef<HTMLElement | null>(null);
    useAppearanceSurface(sidebarRef);
    // The theme's menu button, or the app's own, which appears together with this menu.
    const [headerToggle, setHeaderToggle] = useState(() =>
        document.getElementById('sidebar-toggle'),
    );
    const { settling, settle, track } = useHoverSettling(routeKey);
    const install = useAppInstall();
    const initialGroups = settings.initial_groups;
    const { groups, setGroups, refreshGroups } = useSidebarGroups<SidebarGroup>(
        Array.isArray(initialGroups) ? initialGroups : [],
        isOpen,
        isApproved,
    );

    const menu = sidebarMenu({ settings, hasGroups: groups.length > 0, ...counts });
    const current = currentEntry(menu, pathname);
    const holdsPage = menu
        .flat()
        .find((entry) => isSubmenu(entry) && entry.items.some(({ key }) => key === current))?.key;

    const [panel, setPanel] = useState<SidebarPanelName | null>(null);
    const [expanded, setExpanded] = useState<string | null>(null);

    // A new page, or the drawer opening or closing, starts the menu afresh. The open drawer shows
    // the submenu that holds the page.
    const [shown, setShown] = useState({ routeKey, isOpen });
    if (shown.routeKey !== routeKey || shown.isOpen !== isOpen) {
        setShown({ routeKey, isOpen });
        setPanel(null);
        setExpanded(isOpen ? (holdsPage ?? null) : null);
    }

    useEffect(() => {
        if (headerToggle) return undefined;
        const frame = requestAnimationFrame(() =>
            setHeaderToggle(document.getElementById('sidebar-toggle')),
        );
        return () => cancelAnimationFrame(frame);
    }, [headerToggle]);

    useEffect(() => {
        if (headerToggle && window.getComputedStyle(headerToggle).position === 'static') {
            // The dot for news is placed against the button.
            headerToggle.style.setProperty('position', 'relative');
        }
    }, [headerToggle]);

    // A closed drawer is out of sight, so it is out of reach too.
    useEffect(() => {
        const sidebar = sidebarRef.current;
        if (!sidebar) return undefined;
        const sync = () => {
            const hidden = isDrawerWidth() && !isOpen;
            sidebar.inert = hidden;
            if (hidden) sidebar.setAttribute('aria-hidden', 'true');
            else sidebar.removeAttribute('aria-hidden');
        };
        sync();
        if (isOpen && isDrawerWidth()) {
            window.requestAnimationFrame(() => {
                sidebar.querySelector<HTMLElement>('a[href], button:not([disabled])')?.focus();
            });
        }
        return onDrawerWidthChange(sync);
    }, [isOpen]);

    useEffect(() => {
        if (!panel) return undefined;
        const outside = (event: globalThis.PointerEvent) => {
            const target = event.target as Node | null;
            if (sidebarRef.current?.contains(target)) return;
            setPanel(null);
            if (!isDrawerWidth()) setExpanded(null);
        };
        document.addEventListener('pointerdown', outside);
        return () => document.removeEventListener('pointerdown', outside);
    }, [panel]);

    const find = (selector: string) => sidebarRef.current?.querySelector<HTMLElement>(selector);

    const closePanel = () => {
        const trigger = panel && find(`[data-panel="${panel}"]`);
        setPanel(null);
        if (trigger) trigger.focus({ preventScroll: true });
    };

    const leave = () => {
        setPanel(null);
        setExpanded(null);
        if (isDrawerWidth()) setIsOpen(false);
        else settle();
    };

    const onNavigate = (event?: MouseEvent) => {
        // A link opened in another tab leaves this page as it is.
        if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)) return;
        leave();
    };

    const openPanel = (event: MouseEvent, next: SidebarPanelName) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (next === 'groups') refreshGroups();
        setPanel(panel === next ? null : next);
    };

    const onKeyDown = (event: KeyboardEvent) => {
        if (event.key !== 'Escape' || event.defaultPrevented) return;
        if (panel) {
            closePanel();
        } else if (expanded && !isOpen) {
            find(`[data-submenu="${expanded}"]`)?.focus({ preventScroll: true });
            setExpanded(null);
        } else {
            return;
        }
        // One layer at a time: the drawer around it stays.
        event.preventDefault();
        event.stopPropagation();
    };

    const action = (
        icon: ShellIconName,
        label: ReactNode,
        run: () => void,
        where: string,
        busy = false,
    ) => (
        <li className={where}>
            <button type="button" onClick={run} disabled={busy}>
                <Icon name={icon} className="w-5" />
                <span className="sidebar-text">{label}</span>
            </button>
        </li>
    );
    const canInstall = isApproved && !install.isInstalled;
    /** Installing and alerts: first in the drawer, last beside a wide page. */
    const appActions = (where: string) => (
        <>
            {canInstall &&
                action('download', install.installLabel, () => void install.installApp(), where)}
            {isApproved &&
                alerts &&
                action(
                    'bell-plus',
                    alerts.busy
                        ? __('Enabling...', 'iarf-network')
                        : __('Enable Notifications', 'iarf-network'),
                    alerts.turnOn,
                    where,
                    alerts.busy,
                )}
        </>
    );

    const hasNews = counts.messages > 0 || counts.notifications > 0;
    const roleLabel = isApproved
        ? __('Member', 'iarf-network')
        : status === 'pending'
          ? __('Pending Approval', 'iarf-network')
          : __('Account Restricted', 'iarf-network');
    const look = useMemo(
        () =>
            [
                'sidebar group',
                isOpen && 'mobile-active',
                panel && 'flyout-active',
                settling && 'nav-settling',
            ]
                .filter(Boolean)
                .join(' '),
        [isOpen, panel, settling],
    );

    return (
        <>
            <aside
                id="iarf-network-sidebar"
                data-iarf-appearance="v1"
                data-iarf-product="network"
                aria-label={__('User navigation', 'iarf-network')}
                ref={sidebarRef}
                className={look}
                onKeyDown={onKeyDown}
                onPointerDownCapture={track}
                onMouseEnter={refreshGroups}
                onFocusCapture={refreshGroups}
                onMouseLeave={(event) => {
                    // Not while a panel depends on it or the keyboard is in it.
                    if (isOpen || panel || event.currentTarget.querySelector(':focus-visible'))
                        return;
                    setExpanded(null);
                }}
            >
                {hasNews && headerToggle && (
                    <ScopedPortal target={headerToggle}>
                        <span className="iarf-header-update-indicator" aria-hidden="true" />
                    </ScopedPortal>
                )}

                <div className="sidebar-panels">
                    <div className="sidebar-panel-primary custom-scrollbar">
                        <AppearanceControl />

                        <div className="sidebar-user">
                            <Link
                                to={isApproved ? me : root}
                                className="sidebar-user-link"
                                onClick={onNavigate}
                            >
                                <span className="relative flex-shrink-0">
                                    {settings.user_avatar ? (
                                        <img
                                            loading="lazy"
                                            decoding="async"
                                            src={String(settings.user_avatar)}
                                            alt=""
                                            className="sidebar-avatar"
                                        />
                                    ) : (
                                        <span className="sidebar-avatar sidebar-avatar--empty">
                                            <Icon name="user" />
                                        </span>
                                    )}
                                    {hasNews && (
                                        <span className="sidebar-update-dot" aria-hidden="true" />
                                    )}
                                </span>
                                <span className="sidebar-user-info">
                                    <span className="sidebar-user-name truncate" title={name}>
                                        {name}
                                    </span>
                                    <span className="sidebar-user-role truncate">{roleLabel}</span>
                                </span>
                            </Link>
                        </div>

                        <nav className="sidebar-nav" aria-label={__('Menu', 'iarf-network')}>
                            <ul className="flex flex-1 flex-col">
                                {appActions('lg:hidden')}
                                {(canInstall || (isApproved && alerts)) && (
                                    <li className="nav-divider lg:hidden" />
                                )}
                                <SidebarMenuList
                                    menu={menu}
                                    current={current}
                                    expanded={expanded}
                                    onExpand={setExpanded}
                                    panel={panel}
                                    panelId={PANEL_ID}
                                    onPanel={openPanel}
                                    onIntent={warmPanel}
                                    onNavigate={onNavigate}
                                    Link={Link}
                                />
                                <li className="nav-divider mt-auto" />
                                {settings.current_page_edit_link && (
                                    <li>
                                        <a href={String(settings.current_page_edit_link)}>
                                            <Icon name="pen-to-square" className="w-5" />
                                            <span className="sidebar-text">
                                                {__('Edit This Page', 'iarf-network')}
                                            </span>
                                        </a>
                                    </li>
                                )}
                                {appActions('hidden lg:block')}
                                <li>
                                    <a
                                        href={String(settings.logout_url || '#')}
                                        onClick={(event) =>
                                            signOutFromLink(event, event.currentTarget.href)
                                        }
                                    >
                                        <Icon name="sign-out-alt" className="w-5" />
                                        <span className="sidebar-text">
                                            {__('Log Out', 'iarf-network')}
                                        </span>
                                    </a>
                                </li>
                            </ul>
                        </nav>
                    </div>

                    {panel && (
                        <Suspense
                            fallback={
                                <div className="sidebar-panel-flyout active">
                                    <div className="sidebar-preview-loading" role="status">
                                        <Icon
                                            name="spinner"
                                            className="sidebar-preview-spinner animate-spin"
                                        />
                                        {__('Loading...', 'iarf-network')}
                                    </div>
                                </div>
                            }
                        >
                            <SidebarPanel
                                id={PANEL_ID}
                                name={panel}
                                groups={groups}
                                setGroups={setGroups}
                                Link={Link}
                                go={go}
                                onNavigate={onNavigate}
                                onClose={closePanel}
                            />
                        </Suspense>
                    )}
                </div>
            </aside>

            {isOpen && (
                <button
                    type="button"
                    aria-label={__('Close user navigation', 'iarf-network')}
                    className="fixed inset-0 z-[9999] bg-black/50 lg:hidden fade-in"
                    onClick={closeDrawer}
                />
            )}
        </>
    );
}
