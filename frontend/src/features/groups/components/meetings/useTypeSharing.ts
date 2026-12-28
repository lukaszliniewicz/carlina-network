import { useQuery } from '@tanstack/react-query';
import { getMeetingTypes } from '@/api';
import type { MeetingArtifactKind } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

/** Whether the meeting's type shares documents of a kind with the calendar unless somebody says otherwise. */
export function useTypeSharing(groupId: number, typeId = 0) {
    const { data: types } = useQuery({
        queryKey: ['group-meeting-types', groupId],
        queryFn: () => getMeetingTypes(groupId),
        enabled: typeId > 0,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const shared = types?.find((type) => type.id === typeId)?.default_shared_artifacts ?? [];
    return (kind: MeetingArtifactKind) => shared.includes(kind);
}
