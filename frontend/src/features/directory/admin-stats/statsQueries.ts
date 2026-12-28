import { useQuery } from '@tanstack/react-query';
import { getAdminStatsPreferences, getAdminStatsSettings } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

/** Whose activity is left out of the figures. */
export const useExcludedUsers = () =>
    useQuery({
        queryKey: ['stats-prefs'],
        queryFn: getAdminStatsPreferences,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

export const useStatsSettings = () =>
    useQuery({
        queryKey: ['admin-stats-settings'],
        queryFn: getAdminStatsSettings,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
    });
