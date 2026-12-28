import { useCallback, useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Link, useLocation, useNavigate } from 'react-router';
import { usePushSubscription } from '@/shared/hooks/usePushSubscription';
import { useStartupReady } from '@/shared/hooks/useStartupReady';
import { shouldUseDocumentNavigation, toDocumentHref } from '@/shared/navigation/networkNavPolicy';
import {
    getInternalNetworkPath,
    resolveSafeNavigationUrl,
} from '@/shared/navigation/safeNavigation';
import { leaveFor } from './sidebar/leaveFor';
import SidebarFrame from './sidebar/SidebarFrame';
import type { GoTo, SidebarLinkComponent } from './sidebar/types';
import { useSidebarCounts } from './sidebar/useSidebarCounts';
import type { useSidebarDrawer } from './sidebar/useSidebarDrawer';

const AppLink: SidebarLinkComponent = ({ to, ...link }) => {
    const { pathname } = useLocation();
    return shouldUseDocumentNavigation(to, pathname) ? (
        <a {...link} href={toDocumentHref(to)} />
    ) : (
        <Link {...link} to={to} />
    );
};

/** The menu inside the app, where most links open without loading a page. */
export default function Sidebar({ drawer }: { drawer: ReturnType<typeof useSidebarDrawer> }) {
    const location = useLocation();
    const navigate = useNavigate();
    const startupReady = useStartupReady(useQueryClient());
    const { isSubscribed, subscribeToPush, loading } = usePushSubscription();
    const settings: Partial<NonNullable<Window['IARF_Settings']>> = window.IARF_Settings || {};
    const isApproved = String(settings.approval_status || 'approved') === 'approved';
    // The page comes first; on these two a count belongs to it.
    const wanted = (page: string) =>
        isApproved && (startupReady || location.pathname.includes(`/${page}`));
    const counts = useSidebarCounts({
        messages: wanted('messages'),
        notifications: wanted('notifications'),
    });

    const { setIsOpen } = drawer;
    // Also when the page changed by other means, such as Back.
    useEffect(() => setIsOpen(false), [location.key, setIsOpen]);

    const go = useCallback<GoTo>(
        (href, saved) => {
            const url = resolveSafeNavigationUrl(href, window.location.href);
            if (!url) return;
            const path = getInternalNetworkPath(
                url,
                String(window.IARF_Settings?.app_root || '/network'),
                window.location.origin,
            );
            if (path) void navigate(path);
            else leaveFor(url.href, saved);
        },
        [navigate],
    );

    return (
        <SidebarFrame
            drawer={drawer}
            pathname={location.pathname}
            routeKey={location.key}
            counts={counts}
            Link={AppLink}
            go={go}
            alerts={
                isSubscribed ? undefined : { busy: loading, turnOn: () => void subscribeToPush() }
            }
        />
    );
}
