import React, { useMemo, useState } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import {
    Link,
    Navigate,
    useLocation,
    useNavigate,
    useOutletContext,
    useParams,
} from 'react-router';
import api from '@/api';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { getNotificationLink, getNotificationText } from '@/shared/utils/notificationContent';
import { buildNotificationsCollectionUrl } from '@/shared/utils/notificationsQuery';
import {
    mergeNotificationPages,
    notificationTime,
    NOTIFICATION_PAGE_SIZE,
    type NotificationFilter,
} from './notificationPages';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { useNotificationActions } from '@/shared/hooks/useNotificationActions';
import {
    getInternalNetworkPath,
    getSafeNavigationHref,
    resolveSafeNavigationUrl,
} from '@/shared/navigation/safeNavigation';
import { settingsTabPath } from './settingsSections';
import { isNotificationUnread, settings } from './memberModels';
import NotificationFilterSwitch from './NotificationFilterSwitch';
import type { BuddyPressNotification, MemberOutletContext } from './memberModels';
import { Button, Heading } from '@/shared/components/ui';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { fullMoment, momentLabel } from '@/shared/utils/momentLabel';

type NotificationPageResult = {
    notes: BuddyPressNotification[];
    more: boolean;
};

const fetchNotificationPage = async (
    page: number,
    isNew: boolean,
    signal: AbortSignal,
): Promise<BuddyPressNotification[]> =>
    api
        .get<BuddyPressNotification[]>(
            buildNotificationsCollectionUrl(NOTIFICATION_PAGE_SIZE, { isNew, page }),
            { signal },
        )
        .then((res) => res.data);

export function MemberNotifications() {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const notificationActions = useNotificationActions();
    const [filter, setFilter] = useState<NotificationFilter>('all');
    const navigate = useNavigate();
    const location = useLocation();
    const { slug } = useParams();
    const ROOT = settings.app_root || '/network';
    const settingsPath = settingsTabPath(`${ROOT}/members/${slug || ''}`, 'notifications');

    // Emails already sent link to ?view=settings; those links open the Settings tab for good.
    const searchParams = new URLSearchParams(location.search);
    const isSettingsView = searchParams.get('view') === 'settings';

    // --- HOOKS MUST RUN BEFORE ANY RETURN STATEMENT ---

    // BuddyPress lists read and unread notifications separately, so "All" asks for both, page by page.
    const query = useInfiniteQuery({
        queryKey: ['notifications', 'member-tab', filter],
        queryFn: async ({ pageParam, signal }): Promise<NotificationPageResult> => {
            const [unread, read] = await Promise.all([
                fetchNotificationPage(pageParam, true, signal),
                filter === 'all' ? fetchNotificationPage(pageParam, false, signal) : [],
            ]);
            return {
                notes: [...unread, ...read],
                more:
                    unread.length === NOTIFICATION_PAGE_SIZE ||
                    read.length === NOTIFICATION_PAGE_SIZE,
            };
        },
        initialPageParam: 1,
        getNextPageParam: (lastPage, _pages, lastPageParam) =>
            lastPage.more ? lastPageParam + 1 : undefined,
        // Optimization: Don't fetch list if we are in settings view or not authorized
        enabled: isOwnProfile && !isSettingsView && !notificationActions.isPending,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        refetchOnWindowFocus: true,
    });

    const { isLoading } = query;
    const notifications = useMemo(
        () => mergeNotificationPages((query.data?.pages ?? []).map((page) => page.notes)),
        [query.data],
    );
    const hasUnread = notifications.some(isNotificationUnread);

    const navigateToNotificationLink = (link?: string | null) => {
        const fallback = `${ROOT}/members/${settings.user_slug}/notifications`;
        const href = getSafeNavigationHref(link, fallback, window.location.href);
        const url = resolveSafeNavigationUrl(href, window.location.href);
        if (!url) return;
        const internalPath = getInternalNetworkPath(url, ROOT, window.location.origin);
        if (internalPath) {
            navigate(internalPath);
            return;
        }
        window.location.assign(url.href);
    };

    const handleNotificationLinkClick = async (
        event: React.MouseEvent<HTMLElement>,
        note: BuddyPressNotification,
    ) => {
        if (!isNotificationUnread(note)) return;

        event.preventDefault();
        try {
            if (!notificationActions.isPending)
                await notificationActions.mutateAsync({ type: 'read', id: note.id });
        } catch (error) {
            console.error('Failed to mark notification as read', error);
        }

        navigateToNotificationLink(getNotificationLink(note));
    };

    // --- CONDITIONAL RENDERING ---

    if (isSettingsView) {
        searchParams.delete('view');
        const rest = searchParams.toString();
        return <Navigate to={`${settingsPath}${rest ? `?${rest}` : ''}${location.hash}`} replace />;
    }

    // 1. Security Guard
    if (!isOwnProfile) {
        return (
            <div className="text-red-500 p-4">
                {__('You are not authorized to view these notifications.', 'iarf-network')}
            </div>
        );
    }

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading notifications...', 'iarf-network')}
            </div>
        );

    return (
        <div className="bg-white p-6 rounded-xl border border-gray-100 shadow-sm min-h-[500px] animate-fade-in">
            <Heading as="h2" className="mb-4 text-primary">
                {__('Notifications', 'iarf-network')}
            </Heading>

            {query.isLoadingError && (
                <LoadFailed
                    query={query}
                    message={__('Notifications could not be loaded.', 'iarf-network')}
                />
            )}
            <div className="mb-5 flex flex-wrap items-center gap-2 border-b border-gray-100 pb-4">
                <NotificationFilterSwitch value={filter} onChange={setFilter} />
                <div className="ml-auto flex flex-wrap items-center gap-1">
                    {hasUnread && (
                        <Button
                            variant="ghost"
                            icon="check-double"
                            onClick={() => notificationActions.mutate({ type: 'read-all' })}
                            disabled={notificationActions.isPending}
                        >
                            {__('Mark all read', 'iarf-network')}
                        </Button>
                    )}
                    <Link
                        to={settingsPath}
                        aria-label={__('Notification settings', 'iarf-network')}
                        title={__('Notification settings', 'iarf-network')}
                        className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--sm iarf-ui-button--icon-only"
                    >
                        <Icon name="sliders" aria-hidden="true" />
                    </Link>
                </div>
            </div>

            {!query.isLoadingError && notifications.length === 0 && (
                <div className="text-center py-16 bg-gray-50 rounded-xl border border-dashed border-gray-200">
                    <Icon name="bell-slash" className="text-4xl text-gray-300 mb-3" />
                    <p className="text-gray-500 font-medium">
                        {filter === 'unread'
                            ? __('You have no unread notifications.', 'iarf-network')
                            : __('You have no notifications.', 'iarf-network')}
                    </p>
                </div>
            )}

            <div className="space-y-3">
                {notifications.map((note) => {
                    const unread = isNotificationUnread(note);
                    const notificationLink = getNotificationLink(note);
                    const notificationText = getNotificationText(note);
                    const notificationHref = getSafeNavigationHref(
                        notificationLink,
                        `${ROOT}/members/${settings.user_slug}/notifications`,
                        window.location.href,
                    );

                    return (
                        <div
                            key={note.id}
                            className={`p-4 rounded-xl flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 transition-all ${
                                unread
                                    ? 'bg-blue-50/50 border-l-4 border-l-primary border-t border-r border-b border-blue-100 shadow-sm'
                                    : 'bg-white border border-gray-100 hover:border-gray-300'
                            }`}
                        >
                            <div className="flex-1">
                                {notificationLink ? (
                                    <a
                                        href={notificationHref}
                                        onClick={(e) => handleNotificationLinkClick(e, note)}
                                        className="text-sm text-gray-800 font-medium hover:text-primary hover:underline block leading-relaxed"
                                    >
                                        {notificationText}
                                    </a>
                                ) : (
                                    <div className="text-sm text-gray-800 leading-relaxed">
                                        {notificationText}
                                    </div>
                                )}
                                <span
                                    className="mt-1 block text-xs text-gray-500"
                                    title={fullMoment(notificationTime(note) || Number.NaN)}
                                >
                                    {momentLabel(notificationTime(note) || Number.NaN)}
                                </span>
                            </div>

                            <div className="flex gap-2 flex-shrink-0 self-end sm:self-center">
                                {unread && (
                                    <button
                                        onClick={() =>
                                            notificationActions.mutate({
                                                type: 'read',
                                                id: note.id,
                                            })
                                        }
                                        disabled={notificationActions.isPending}
                                        className="w-8 h-8 rounded-full bg-white border border-gray-200 text-blue-500 hover:text-blue-700 hover:border-blue-300 flex items-center justify-center transition-colors shadow-sm"
                                        title={__('Mark as Read', 'iarf-network')}
                                    >
                                        <Icon name="check" className="text-xs" />
                                    </button>
                                )}
                                <button
                                    onClick={() =>
                                        notificationActions.mutate({ type: 'delete', id: note.id })
                                    }
                                    disabled={notificationActions.isPending}
                                    className="w-8 h-8 rounded-full bg-white border border-gray-200 text-gray-500 hover:text-red-500 hover:border-red-200 flex items-center justify-center transition-colors shadow-sm"
                                    title={__('Delete', 'iarf-network')}
                                >
                                    <Icon name="trash" className="text-xs" />
                                </button>
                            </div>
                        </div>
                    );
                })}
            </div>

            {query.hasNextPage && (
                <div className="text-center pt-4">
                    <button
                        type="button"
                        onClick={() => void query.fetchNextPage()}
                        disabled={query.isFetchingNextPage}
                        className="text-xs font-bold text-primary hover:bg-blue-50 px-4 py-2 rounded-lg transition-colors border border-gray-200"
                    >
                        {__('Show more', 'iarf-network')}
                    </button>
                </div>
            )}
        </div>
    );
}
