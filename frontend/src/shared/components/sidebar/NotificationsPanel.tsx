import { useMemo, type MouseEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { confirmDialog } from '@/shared/feedback';
import { useNotificationActions } from '@/shared/hooks/useNotificationActions';
import { __ } from '@/shared/i18n/wordpress';
import { fullMoment, momentLabel } from '@/shared/utils/momentLabel';
import { getSafeNavigationHref } from '@/shared/navigation/safeNavigation';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import {
    getNotificationLink,
    getNotificationText,
    type NotificationContent,
} from '@/shared/utils/notificationContent';
import { buildNotificationsCollectionUrl } from '@/shared/utils/notificationsQuery';
import { shellRestGet } from '@/shared/utils/shellRest';
import Icon from '../ShellIcon';
import { sidebarPaths } from './menu';
import { PanelEmpty, PanelFailed, PanelLoading } from './PanelParts';
import type { PanelProps } from './types';
import { notificationCount } from './useSidebarCounts';

interface SidebarNotification extends NotificationContent {
    id: number | string;
    is_new?: boolean | number | string;
    date_notified?: string;
    date?: string;
    date_gmt?: string;
}

const isUnread = (note: SidebarNotification) =>
    note.is_new === true || note.is_new === 1 || note.is_new === '1';

const timeOf = (note: SidebarNotification) =>
    new Date(note.date_notified || note.date || note.date_gmt || '').getTime() || 0;

const newestFirst = (a: SidebarNotification, b: SidebarNotification) =>
    timeOf(b) - timeOf(a) || Number(b.id || 0) - Number(a.id || 0);

export default function NotificationsPanel({ Link, go, onNavigate }: PanelProps) {
    const { me } = sidebarPaths();
    const actions = useNotificationActions();
    const isClearing = actions.isPending && actions.variables?.type === 'clear';
    const query = useQuery({
        queryKey: ['notifications', 'flyout'],
        queryFn: ({ signal }) =>
            shellRestGet<SidebarNotification[]>(buildNotificationsCollectionUrl(12), signal),
        enabled: !actions.isPending,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        refetchOnWindowFocus: true,
    });
    // The menu may still be waiting for the page to settle before it counts.
    useQuery({
        ...notificationCount,
        enabled: !actions.isPending,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const notes = useMemo(
        () => (Array.isArray(query.data) ? [...query.data].sort(newestFirst) : []),
        [query.data],
    );

    const markRead = (note: SidebarNotification) =>
        isUnread(note) && !actions.isPending
            ? actions.mutateAsync({ type: 'read', id: note.id }).catch(() => undefined)
            : undefined;

    const open = (event: MouseEvent, note: SidebarNotification, link: string) => {
        const saved = markRead(note);
        // A new tab or window opens by itself and leaves the panel as it is.
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
            return;
        event.preventDefault();
        onNavigate();
        go(link, saved);
    };

    const body = (note: SidebarNotification) => (
        <span className="sidebar-preview-card-row">
            <span className="sidebar-preview-card-icon">
                <Icon name="bell" />
            </span>
            <span className="sidebar-preview-card-body">
                <span className="sidebar-preview-card-title">{getNotificationText(note)}</span>
                <span className="sidebar-preview-card-meta">
                    {isUnread(note) && (
                        <>
                            <span className="sidebar-preview-unread-dot" aria-hidden="true" />
                            <span className="sr-only">{__('Unread', 'iarf-network')}</span>
                        </>
                    )}
                    <span title={fullMoment(timeOf(note) || Number.NaN)}>
                        {momentLabel(timeOf(note) || Number.NaN)}
                    </span>
                </span>
            </span>
        </span>
    );

    return (
        <div className="flyout-content active sidebar-preview-panel sidebar-preview-panel--muted">
            <div className="sidebar-preview-toolbar">
                <Link
                    to={`${me}/settings/notifications`}
                    onClick={onNavigate}
                    className="sidebar-preview-action sidebar-preview-action--primary"
                >
                    <span className="sidebar-preview-action-label">
                        <Icon name="sliders" className="sidebar-preview-action-icon" />
                        <span>{__('Notification settings', 'iarf-network')}</span>
                    </span>
                    <Icon name="arrow-right" className="sidebar-preview-action-arrow" />
                </Link>
                <button
                    type="button"
                    onClick={async () => {
                        const confirmed = await confirmDialog({
                            title: __('Clear all notifications?', 'iarf-network'),
                            message: __(
                                'Every notification is removed for good, including those you have not read yet. This cannot be undone.',
                                'iarf-network',
                            ),
                            confirmLabel: __('Clear all', 'iarf-network'),
                            tone: 'danger',
                        });
                        if (confirmed) actions.mutate({ type: 'clear' });
                    }}
                    disabled={!notes.length || actions.isPending}
                    className="sidebar-preview-action sidebar-preview-action--danger"
                >
                    <span className="sidebar-preview-action-label">
                        <Icon
                            name={isClearing ? 'spinner' : 'trash-can'}
                            className={`sidebar-preview-action-icon ${isClearing ? 'animate-spin' : ''}`}
                        />
                        <span>
                            {isClearing
                                ? __('Clearing notifications...', 'iarf-network')
                                : __('Clear all notifications', 'iarf-network')}
                        </span>
                    </span>
                </button>
            </div>

            <div className="sidebar-preview-body">
                {query.isLoading ? (
                    <PanelLoading>{__('Loading notifications...', 'iarf-network')}</PanelLoading>
                ) : query.isLoadingError ? (
                    <PanelFailed query={query}>
                        {__('Notifications could not be loaded.', 'iarf-network')}
                    </PanelFailed>
                ) : notes.length === 0 ? (
                    <PanelEmpty icon="bell-slash" title={__('No notifications', 'iarf-network')}>
                        {__('You are all caught up.', 'iarf-network')}
                    </PanelEmpty>
                ) : (
                    <ul className="sidebar-preview-list">
                        {notes.map((note) => {
                            const target = getNotificationLink(note);
                            const link =
                                target &&
                                getSafeNavigationHref(
                                    target,
                                    `${me}/notifications`,
                                    window.location.href,
                                );
                            const look = `sidebar-preview-card ${isUnread(note) ? 'is-unread' : ''}`;
                            return (
                                <li key={note.id}>
                                    {link ? (
                                        <a
                                            href={link}
                                            className={look}
                                            onClick={(event) => open(event, note, link)}
                                        >
                                            {body(note)}
                                        </a>
                                    ) : (
                                        <button
                                            type="button"
                                            className={look}
                                            onClick={() => void markRead(note)}
                                        >
                                            {body(note)}
                                        </button>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>

            <div className="sidebar-preview-footer">
                <Link
                    to={`${me}/notifications`}
                    onClick={onNavigate}
                    className="sidebar-preview-action sidebar-preview-action--neutral sidebar-preview-action--center"
                >
                    {__('View all notifications', 'iarf-network')}
                </Link>
            </div>
        </div>
    );
}
