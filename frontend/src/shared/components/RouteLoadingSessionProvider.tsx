import { useEffect, useId, useState, type ReactNode } from 'react';
import { RouteLoadingLifecycle, type RouteLoadingSeed } from './routeLoadingContract';
import { RouteLoadingLifecycleContext } from './routeLoadingContext';

export function RouteLoadingSessionProvider({
    children,
    initialSeed,
    initialRouteId,
}: {
    children: ReactNode;
    initialSeed?: RouteLoadingSeed;
    // The only server seed is created in main.tsx from the document pathname,
    // after applying BrowserRouter's basename. Keeping that route identity at
    // the app-root boundary lets this provider own every App mode, including
    // modes whose router is mounted further down the tree.
    initialRouteId?: string;
}) {
    const rootId = useId();
    const [lifecycle] = useState(() => {
        const nextLifecycle = new RouteLoadingLifecycle(rootId);
        if (initialSeed && initialRouteId) {
            nextLifecycle.seed(initialSeed, initialRouteId);
        }
        return nextLifecycle;
    });

    useEffect(() => {
        lifecycle.discardUnclaimedSeeds();
        // WordPress app hosts are static mount points. React's normal unmount is
        // the ownership boundary, so a document-wide MutationObserver is neither
        // needed nor desirable for lifecycle cleanup.
        return () => lifecycle.dispose();
    }, [lifecycle]);

    return (
        <RouteLoadingLifecycleContext value={lifecycle}>{children}</RouteLoadingLifecycleContext>
    );
}
