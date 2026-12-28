export const NETWORK_QUERY_STALE_TIME = {
    live: 20 * 1000,
    admin: 45 * 1000,
    messages: 25 * 1000,
    feed: 90 * 1000,
    routeMetadata: 5 * 60 * 1000,
    directory: 3 * 60 * 1000,
    static: 10 * 60 * 1000,
} as const;

export const NETWORK_QUERY_GC_TIME = {
    short: 5 * 60 * 1000,
    route: 20 * 60 * 1000,
    long: 30 * 60 * 1000,
} as const;

export const NETWORK_QUERY_DEFAULTS = {
    staleTime: 60 * 1000,
    gcTime: NETWORK_QUERY_GC_TIME.route,
    refetchOnWindowFocus: false,
    retry: 1,
} as const;

export const keepPreviousRouteData = <T>(previousData: T | undefined): T | undefined =>
    previousData;
