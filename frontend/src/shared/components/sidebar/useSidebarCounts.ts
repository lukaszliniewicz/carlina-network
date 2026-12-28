import { queryOptions, useQuery } from '@tanstack/react-query';
import { useNotificationsBusy } from '@/shared/hooks/useNotificationActions';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { shellRestGet } from '@/shared/utils/shellRest';
import { pollingInterval, useSocketConnected } from '@/shared/realtime/socketPolling';

export const notificationCount = queryOptions({
    queryKey: ['notifications-count'],
    queryFn: ({ signal }) =>
        shellRestGet<{ count: number }>('iarf/v1/notifications/unread-count', signal).then(
            (data) => data.count,
        ),
});

/** Unread messages and notifications: the only place that asks for them again and again. The reports are for those who handle them. */
export function useSidebarCounts(enabled: { messages: boolean; notifications: boolean }) {
    const notificationsBusy = useNotificationsBusy();
    const connected = useSocketConnected();
    const { data: inbox } = useQuery({
        queryKey: ['inbox-info'],
        queryFn: () => shellRestGet<{ count?: number | string }>('iarf/v1/messages/unread-count'),
        enabled: enabled.messages,
        refetchInterval: pollingInterval(connected, 60000),
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchOnWindowFocus: true,
    });
    const { data: notifications } = useQuery({
        ...notificationCount,
        enabled: enabled.notifications && !notificationsBusy,
        refetchInterval: pollingInterval(connected, 30000),
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchOnWindowFocus: true,
    });
    const { data: reports } = useQuery({
        queryKey: ['reports', 'count'],
        queryFn: ({ signal }) =>
            shellRestGet<{ open: number }>('iarf/v1/reports/count', signal).then(
                (data) => data.open,
            ),
        enabled: Boolean(window.IARF_Settings?.capabilities?.actions?.handle_reports?.allowed),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    return {
        messages: Number(inbox?.count || 0),
        notifications: Number(notifications || 0),
        reports: Number(reports || 0),
    };
}
