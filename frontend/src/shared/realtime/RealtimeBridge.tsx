import { useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import api from '@/api/client';
import { useSocket } from '@/shared/context/socketContextState';
import { toast } from '@/shared/feedback';
import { navigateNetworkPath } from '@/shared/navigation/navigateNetworkPath';
import { isPandataskOwnedRoute } from '@/shared/navigation/networkNavPolicy';
import {
    getInternalNetworkPath,
    getSafeNavigationHref,
    resolveSafeNavigationUrl,
} from '@/shared/navigation/safeNavigation';
import { answerNotificationMessage } from '@/shared/push/notificationOpen';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { getQuickMessageState } from './quickMessageState';
import { getNotificationLink, getNotificationText } from '@/shared/utils/notificationContent';
import { notificationsCollectionParams } from '@/shared/utils/notificationsQuery';
import { NOTIFICATION_MUTATION_KEY } from '@/shared/hooks/useNotificationActions';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { useRealtimeCatchUp } from './useRealtimeCatchUp';

type RealtimeSurface = 'app' | 'shell';

type ThreadUpdatedPayload = {
    thread_id?: number | string;
    message_id?: number | string;
    sender_id?: number | string;
    sender_name?: string;
    preview?: string;
};

type ThreadEventPayload = {
    threadId?: number | string;
    thread_id?: number | string;
};

type NotificationChangedPayload = {
    user_id?: number | string;
    notification_id?: number | string;
    change?: 'created' | 'updated' | 'deleted';
};

type TaskBoardActivityChangedPayload = {
    activity_id?: number | string;
    group_id?: number | string;
    change?:
        | 'task_created'
        | 'task_updated'
        | 'task_completed'
        | 'task_reopened'
        | 'task_started'
        | 'task_moved_in'
        | 'task_moved_out'
        | 'task_deleted'
        | 'migrated'
        | 'settings_updated';
    promoted?: boolean;
};

type NotificationPayload = {
    id?: number | string;
    is_new?: boolean | number | string;
    bp_formatted?: {
        text?: string;
        link?: string;
    };
    description?: {
        rendered?: string;
    };
};

function isUnreadNotification(notification: NotificationPayload) {
    return notification.is_new === true || notification.is_new === 1 || notification.is_new === '1';
}

function playMessageSound() {
    try {
        const AudioContextConstructor =
            window.AudioContext ||
            (window as typeof window & { webkitAudioContext?: typeof AudioContext })
                .webkitAudioContext;
        if (!AudioContextConstructor) return;

        const audioContext = new AudioContextConstructor();
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();
        const now = audioContext.currentTime;

        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(740, now);
        oscillator.frequency.exponentialRampToValueAtTime(520, now + 0.16);
        gain.gain.setValueAtTime(0.0001, now);
        gain.gain.exponentialRampToValueAtTime(0.12, now + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.22);
        oscillator.connect(gain);
        gain.connect(audioContext.destination);
        oscillator.start(now);
        oscillator.stop(now + 0.23);
        oscillator.addEventListener(
            'ended',
            () => {
                void audioContext.close();
            },
            { once: true },
        );
    } catch {
        // Browsers can block audio until the user has interacted with the page.
    }
}

function notificationRoute(link: string): { url: URL; appPath: string | null } | null {
    const settings = window.IARF_Settings || {};
    const root = String(settings.app_root || '/network').replace(/\/+$/, '');
    const fallback = `${root}/members/${String(settings.user_slug || '')}/notifications`;
    const href = getSafeNavigationHref(link, fallback, window.location.href);
    const url = resolveSafeNavigationUrl(href, window.location.href);
    return url ? { url, appPath: getInternalNetworkPath(url, root, window.location.origin) } : null;
}

function openNotificationLink(link: string) {
    const route = notificationRoute(link);
    if (!route) return;
    if (route.appPath) {
        navigateNetworkPath(route.appPath);
        return;
    }
    window.location.assign(route.url.href);
}

/** A window answers for a notification only when the app can move there without a document load. */
function canOpenNotificationInApp(link: string): boolean {
    const appPath = notificationRoute(link)?.appPath;
    if (!appPath || window.IARF_NETWORK_SHELL_MODE) return false;
    return !isPandataskOwnedRoute(appPath);
}

function currentThreadIsVisible(threadId: number) {
    const quickMessage = getQuickMessageState();
    if (quickMessage.isOpen && Number(quickMessage.threadId) === threadId) {
        return true;
    }

    const viewedThreadId = new URLSearchParams(window.location.search).get('thread_id');
    return window.location.pathname.includes('/messages') && Number(viewedThreadId) === threadId;
}

export default function RealtimeBridge({ surface }: { surface: RealtimeSurface }): null {
    const { socket } = useSocket();
    const queryClient = useQueryClient();
    useRealtimeCatchUp(socket);

    useEffect(() => {
        if (surface !== 'app' || !('serviceWorker' in navigator)) return undefined;
        const onWorkerMessage = (event: MessageEvent) => {
            answerNotificationMessage(event.data, event.ports[0], {
                canRouteTo: canOpenNotificationInApp,
                confirmLeaving,
                open: openNotificationLink,
            });
        };
        navigator.serviceWorker.addEventListener('message', onWorkerMessage);
        return () => navigator.serviceWorker.removeEventListener('message', onWorkerMessage);
    }, [surface]);

    useEffect(() => {
        if (!socket) return undefined;

        // Without refetchPages the loaded pages are only marked stale. An open conversation
        // gets new messages and read state over the socket and refreshes its newest page itself,
        // so refetching every page would load the whole history again.
        const invalidateMessages = (threadId?: number, refetchPages = true) => {
            void queryClient.invalidateQueries({ queryKey: ['threads'] });
            void queryClient.invalidateQueries({ queryKey: ['inbox-info'] });
            if (threadId) {
                void queryClient.invalidateQueries({
                    queryKey: ['messages'],
                    refetchType: refetchPages ? 'active' : 'none',
                });
            }
            window.dispatchEvent(new Event('refresh-messages'));
        };

        const invalidateNotifications = (broadcast = true) => {
            // The action's settlement refreshes all notification readers together.
            if (queryClient.isMutating({ mutationKey: NOTIFICATION_MUTATION_KEY })) return;
            void queryClient.invalidateQueries({ queryKey: ['notifications'] });
            void queryClient.invalidateQueries({ queryKey: ['notifications-count'] });
            if (broadcast) {
                window.dispatchEvent(new Event('refresh-notifications'));
            }
        };

        const handleThreadUpdated = (data: ThreadUpdatedPayload = {}) => {
            const threadId = Number(data.thread_id || 0);
            const currentUserId = Number(window.IARF_Settings?.user_id || 0);
            const senderId = Number(data.sender_id || 0);
            if (!threadId || senderId === currentUserId) return;

            invalidateMessages(threadId, false);
            if (currentThreadIsVisible(threadId)) return;

            const openThread = () => {
                const root = String(window.IARF_Settings?.app_root || '/network').replace(
                    /\/+$/,
                    '',
                );
                if (surface === 'app' && window.location.pathname.includes('/messages')) {
                    navigateNetworkPath(`${root}/messages?thread_id=${threadId}`);
                    return;
                }

                window.dispatchEvent(
                    new CustomEvent('open-quick-message', {
                        detail: { threadId },
                    }),
                );
            };

            playMessageSound();
            toast.message(data.preview || __('You have a new message.', 'iarf-network'), {
                id: `message-thread-${threadId}`,
                title: data.sender_name
                    ? sprintf(
                          /* translators: %s: name of the member who sent the message. */
                          __('New message from %s', 'iarf-network'),
                          data.sender_name,
                      )
                    : __('New message', 'iarf-network'),
                onClick: openThread,
                action: { label: __('Open', 'iarf-network'), onClick: openThread },
            });
        };

        const handleThreadEvent = (data: ThreadEventPayload = {}) => {
            invalidateMessages(Number(data.threadId || data.thread_id || 0) || undefined);
        };

        const handleReadSync = (data: ThreadEventPayload = {}) => {
            invalidateMessages(Number(data.threadId || data.thread_id || 0) || undefined, false);
        };

        const handleNotificationChanged = async (data: NotificationChangedPayload = {}) => {
            const currentUserId = Number(window.IARF_Settings?.user_id || 0);
            const affectedUserId = Number(data.user_id || 0);
            if (!affectedUserId || affectedUserId !== currentUserId) return;

            const notificationId = Number(data.notification_id || 0);
            invalidateNotifications();

            if (data.change !== 'created' || !notificationId) return;

            try {
                const response = await api.get('buddypress/v1/notifications', {
                    params: notificationsCollectionParams(12),
                });
                const notifications = Array.isArray(response.data)
                    ? (response.data as NotificationPayload[])
                    : [];
                // This lookup supplies toast details only. Query-managed reads own
                // the list: this response may arrive after a clear has already finished.

                const notification = notifications.find(
                    (item) => Number(item.id || 0) === notificationId,
                );
                if (!notification) {
                    toast.message(__('You have a new notification.', 'iarf-network'), {
                        id: `notification-${notificationId}`,
                        title: __('New notification', 'iarf-network'),
                    });
                    return;
                }
                if (!isUnreadNotification(notification)) return;

                const message = getNotificationText(notification);
                const link = getNotificationLink(notification);
                const openNotification = () => openNotificationLink(link);

                toast.message(message, {
                    id: `notification-${notificationId}`,
                    title: __('New notification', 'iarf-network'),
                    ...(link
                        ? {
                              onClick: openNotification,
                              action: {
                                  label: __('Open', 'iarf-network'),
                                  onClick: openNotification,
                              },
                          }
                        : {}),
                });
            } catch {
                toast.message(__('You have a new notification.', 'iarf-network'), {
                    id: `notification-${notificationId}`,
                    title: __('New notification', 'iarf-network'),
                });
            }
        };

        const invalidateTaskBoardActivity = (groupId: number, activityId: number) => {
            if (!groupId || !activityId) return;
            void queryClient.invalidateQueries({ queryKey: ['pandatask-board-activity', groupId] });
            void queryClient.invalidateQueries({ queryKey: ['group-activity', groupId] });
            void queryClient.invalidateQueries({ queryKey: ['activity'] });
            void queryClient.invalidateQueries({ queryKey: ['single-activity', activityId] });
        };

        const handleTaskBoardActivityChanged = (data: TaskBoardActivityChangedPayload = {}) => {
            invalidateTaskBoardActivity(Number(data.group_id || 0), Number(data.activity_id || 0));
        };

        const handleRefreshNotifications = () => invalidateNotifications(false);

        socket.on('thread_updated', handleThreadUpdated);
        socket.on('thread_read_sync', handleReadSync);
        socket.on('message_deleted', handleThreadEvent);
        socket.on('message_updated', handleThreadEvent);
        socket.on('notification_changed', handleNotificationChanged);
        socket.on('task_board_activity_changed', handleTaskBoardActivityChanged);
        window.addEventListener('refresh-notifications', handleRefreshNotifications);

        return () => {
            socket.off('thread_updated', handleThreadUpdated);
            socket.off('thread_read_sync', handleReadSync);
            socket.off('message_deleted', handleThreadEvent);
            socket.off('message_updated', handleThreadEvent);
            socket.off('notification_changed', handleNotificationChanged);
            socket.off('task_board_activity_changed', handleTaskBoardActivityChanged);
            window.removeEventListener('refresh-notifications', handleRefreshNotifications);
        };
    }, [queryClient, socket, surface]);

    return null;
}
