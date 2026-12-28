import { use, useEffect, useState } from 'react';
import type { QueryClient } from '@tanstack/react-query';
import { RouteLoadingLifecycleContext } from '../components/routeLoadingContext';
import { scheduleStartupWork } from '../query/startupWork';

export function useStartupReady(queryClient: QueryClient) {
    const lifecycle = use(RouteLoadingLifecycleContext);
    const [ready, setReady] = useState(false);
    useEffect(
        () =>
            scheduleStartupWork(
                () => queryClient.isFetching() > 0 || Boolean(lifecycle?.activeSessionCount),
                () => setReady(true),
            ),
        [queryClient, lifecycle],
    );
    return ready;
}
