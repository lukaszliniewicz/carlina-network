import { useEffect, useRef } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import Icon from '../ShellIcon';
import BookmarksPanel from './BookmarksPanel';
import GroupsPanel from './GroupsPanel';
import NotificationsPanel from './NotificationsPanel';
import ToursPanel from './ToursPanel';
import type { SidebarPanelName } from './menu';
import type { PanelProps, SidebarGroup } from './types';

const titles: Record<SidebarPanelName, () => string> = {
    groups: () => __('My Groups', 'iarf-network'),
    notifications: () => __('Notifications', 'iarf-network'),
    bookmarks: () => __('Bookmarks', 'iarf-network'),
    tours: () => __('Tours', 'iarf-network'),
};

export interface SidebarPanelProps extends PanelProps {
    id: string;
    name: SidebarPanelName;
    groups: SidebarGroup[];
    setGroups: (groups: SidebarGroup[]) => void;
    onClose: () => void;
}

/** The panel beside the menu. Focus moves to its title, since it stands after the whole menu. */
export default function SidebarPanel({
    id,
    name,
    groups,
    setGroups,
    onClose,
    ...panel
}: SidebarPanelProps) {
    const titleRef = useRef<HTMLHeadingElement | null>(null);

    useEffect(() => {
        titleRef.current?.focus({ preventScroll: true });
    }, [name]);

    return (
        <section id={id} className="sidebar-panel-flyout active" aria-labelledby={`${id}-title`}>
            <div className="flyout-header">
                <button
                    type="button"
                    aria-label={__('Go Back', 'iarf-network')}
                    className="btn-icon flyout-back"
                    onClick={onClose}
                >
                    <Icon name="arrow-left" />
                </button>
                <h3 ref={titleRef} id={`${id}-title`} tabIndex={-1} className="flyout-title">
                    {titles[name]()}
                </h3>
                <button
                    type="button"
                    aria-label={__('Close panel', 'iarf-network')}
                    className="btn-icon flyout-close"
                    onClick={onClose}
                >
                    <Icon name="times" />
                </button>
            </div>
            <div className="flyout-content-container custom-scrollbar">
                {name === 'groups' && (
                    <GroupsPanel {...panel} groups={groups} setGroups={setGroups} />
                )}
                {name === 'notifications' && <NotificationsPanel {...panel} />}
                {name === 'bookmarks' && <BookmarksPanel />}
                {name === 'tours' && <ToursPanel {...panel} />}
            </div>
        </section>
    );
}
