import { useMemo } from 'react';
import { useInfiniteQuery } from '@tanstack/react-query';
import { getGroupMeetingsPage } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

export function useGroupMeetingPages(
    groupId: number,
    scope: 'upcoming' | 'past',
    typeId: string,
    enabled: boolean,
) {
    const pageSize = scope === 'past' ? 5 : 25;
    const query = useInfiniteQuery({
        queryKey: ['group-meetings', groupId, 'pages', scope, typeId, pageSize],
        queryFn: ({ pageParam, signal }) =>
            getGroupMeetingsPage(
                groupId,
                {
                    scope,
                    type_id: typeId ? Number(typeId) : undefined,
                    per_page: pageSize,
                    page: pageParam,
                },
                signal,
            ),
        initialPageParam: 1,
        getNextPageParam: (lastPage) => (lastPage.has_more ? lastPage.page + 1 : undefined),
        enabled,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const { data } = query;
    const meetings = useMemo(() => {
        // Offset pages are fresh observations, not an immutable snapshot. Keep
        // one row per ID if a meeting moves across pages between requests.
        const rows = new Map(
            data?.pages.flatMap((page) => page.items).map((item) => [item.id, item]),
        );
        return [...rows.values()];
    }, [data]);
    return { query, meetings, pageSize };
}
