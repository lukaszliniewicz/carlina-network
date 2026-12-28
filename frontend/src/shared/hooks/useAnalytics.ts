import { use, useEffect } from 'react';
import api, { silentRequestConfig } from '@/api/client';
import type { QueryClient } from '@tanstack/react-query';
import { RouteLoadingLifecycleContext } from '../components/routeLoadingContext';
import { scheduleStartupWork } from '../query/startupWork';

/** Records that a member was here today: once a page load, and once a day on the server. */
export function useAnalytics(queryClient: QueryClient): void {
    const lifecycle = use(RouteLoadingLifecycleContext);

    useEffect(() => {
        const analyticsWindow = window as Window & { __iarfAnalyticsActive?: boolean };
        // Access settings inside the effect to ensure window object is ready
        const settings = window.IARF_Settings || {};

        // wp_localize_script can expose scalar IDs as strings (including "0").
        // Treat the value numerically so anonymous public routes never emit
        // authenticated Network analytics requests. Pending and suspended
        // accounts are refused by the server, so they send none either.
        if (Number(settings.user_id) <= 0) return;
        if (String(settings.approval_status || 'approved') !== 'approved') return;
        if (analyticsWindow.__iarfAnalyticsActive) return;
        analyticsWindow.__iarfAnalyticsActive = true;

        const restRoot = new URL(settings.root || '/wp-json/', window.location.origin).href;
        let visitSent = false;
        const recordVisit = (keepalive = false) => {
            if (visitSent) return;
            visitSent = true;
            if (!keepalive) {
                // Silent: a blocked analytics request is not a connection problem.
                void api
                    .post('iarf/v1/analytics/visit', undefined, silentRequestConfig())
                    .catch(() => {});
                return;
            }
            void fetch(`${restRoot}iarf/v1/analytics/visit`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': settings.nonce || '' },
                credentials: 'same-origin',
                keepalive: true,
            }).catch(() => {});
        };
        const cancelVisit = scheduleStartupWork(
            () => queryClient.isFetching() > 0 || Boolean(lifecycle?.activeSessionCount),
            () => recordVisit(),
        );

        // Somebody who leaves before the page is idle was here too.
        const onLeave = () => {
            if (document.visibilityState === 'hidden') recordVisit(true);
        };
        const onPageHide = () => recordVisit(true);
        document.addEventListener('visibilitychange', onLeave);
        window.addEventListener('pagehide', onPageHide);

        return () => {
            document.removeEventListener('visibilitychange', onLeave);
            window.removeEventListener('pagehide', onPageHide);
            cancelVisit();
            recordVisit(true);
            analyticsWindow.__iarfAnalyticsActive = false;
        };
    }, [queryClient, lifecycle]);
}
