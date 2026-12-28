import { useQuery, type QueryClient } from '@tanstack/react-query';
import { getFriendRequests } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

export const FRIEND_REQUESTS_KEY = ['friend-requests'];

/** The friend requests that wait for the reader's answer. */
export const useFriendRequests = (enabled: boolean) =>
    useQuery({
        queryKey: FRIEND_REQUESTS_KEY,
        queryFn: getFriendRequests,
        enabled,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

/** A friendship shows on the other person's profile, among the friends and among the requests. */
export const refreshFriendships = (client: QueryClient) =>
    Promise.all(
        [['member'], ['member-friends'], FRIEND_REQUESTS_KEY].map((queryKey) =>
            client.invalidateQueries({ queryKey }),
        ),
    );
