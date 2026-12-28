import { useQuery } from '@tanstack/react-query';
import { getLmsSettings, type LmsConnections } from '@/api/lms';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

const NOTHING_CONNECTED: LmsConnections = {
    library: false,
    google_drive: false,
    zoom: false,
    youtube_upload: false,
};

/**
 * What this site has connected, as the server answered with the LMS settings. Until the answer
 * arrives nothing counts as connected, so a screen never offers a control the server would refuse.
 * Shares the `lms-settings` query with the course wizard.
 */
export function useLmsConnectionsQuery() {
    return useQuery({
        queryKey: ['lms-settings'],
        queryFn: () => getLmsSettings(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
}

export function useLmsConnections(): LmsConnections {
    return useLmsConnectionsQuery().data?.connections ?? NOTHING_CONNECTED;
}
