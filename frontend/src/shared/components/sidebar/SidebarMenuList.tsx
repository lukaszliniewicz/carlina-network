import type { MouseEvent, ReactNode } from 'react';
import Icon from '../ShellIcon';
import { isSubmenu, type SidebarEntry, type SidebarLink, type SidebarPanelName } from './menu';
import type { SidebarLinkComponent } from './types';

interface SidebarMenuListProps {
    menu: SidebarEntry[][];
    /** Key of the entry that stands for this page. */
    current: string | undefined;
    expanded: string | null;
    onExpand: (key: string | null) => void;
    panel: SidebarPanelName | null;
    panelId: string;
    onPanel: (event: MouseEvent<HTMLAnchorElement>, panel: SidebarPanelName) => void;
    /** The pointer or the keyboard reached something that may open a panel. */
    onIntent: () => void;
    onNavigate: (event: MouseEvent) => void;
    Link: SidebarLinkComponent;
}

const Label = ({ entry, children }: { entry: SidebarEntry; children?: ReactNode }) => (
    <>
        <Icon name={entry.icon} className="w-5" />
        <span className="sidebar-text">{entry.label}</span>
        {children}
    </>
);

/** The entries themselves. The styles know `current-menu-item` and `current-menu-ancestor`. */
export default function SidebarMenuList(props: SidebarMenuListProps) {
    const { menu, current, expanded, onExpand, panel, panelId, onPanel, onIntent, Link } = props;

    const link = (entry: SidebarLink) => {
        const isCurrent = entry.key === current;
        const shared = { 'aria-current': isCurrent ? ('page' as const) : undefined };
        const label = (
            <Label entry={entry}>
                {!!entry.count && <span className="counter">{entry.count}</span>}
            </Label>
        );
        const { panel: opens } = entry;
        return (
            <li key={entry.key} className={isCurrent ? 'current-menu-item' : undefined}>
                {opens ? (
                    // A real address, so that it also opens in a new tab and without the panel.
                    <a
                        {...shared}
                        href={entry.href}
                        className={`flyout-trigger ${panel === opens ? 'active' : ''}`}
                        aria-expanded={panel === opens}
                        aria-controls={panel === opens ? panelId : undefined}
                        data-panel={opens}
                        onMouseEnter={onIntent}
                        onFocus={onIntent}
                        onClick={(event) => onPanel(event, opens)}
                    >
                        {label}
                    </a>
                ) : entry.search ? (
                    <a
                        href={entry.href}
                        data-iarf-search-trigger=""
                        data-iarf-search-scope="global"
                        onClick={props.onNavigate}
                    >
                        {label}
                    </a>
                ) : (
                    <Link {...shared} to={entry.href} onClick={props.onNavigate}>
                        {label}
                    </Link>
                )}
            </li>
        );
    };

    return menu.flatMap((section, index) => [
        ...(index > 0 ? [<li key={`before-${section[0]?.key}`} className="nav-divider" />] : []),
        ...section.map((entry) => {
            if (!isSubmenu(entry)) return link(entry);
            const isOpen = expanded === entry.key;
            const holdsPage = entry.items.some(({ key }) => key === current);
            const listId = `iarf-network-sidebar-${entry.key}`;
            return (
                <li
                    key={entry.key}
                    className={
                        [isOpen && 'open', holdsPage && 'current-menu-ancestor']
                            .filter(Boolean)
                            .join(' ') || undefined
                    }
                >
                    <button
                        type="button"
                        className="has-submenu-toggle"
                        aria-expanded={isOpen}
                        aria-controls={listId}
                        data-submenu={entry.key}
                        onMouseEnter={onIntent}
                        onFocus={onIntent}
                        onClick={() => onExpand(isOpen ? null : entry.key)}
                    >
                        <Label entry={entry}>
                            <Icon name="chevron-right" className="submenu-indicator" />
                        </Label>
                    </button>
                    <ul id={listId} className="submenu">
                        {entry.items.map(link)}
                    </ul>
                </li>
            );
        }),
    ]);
}
