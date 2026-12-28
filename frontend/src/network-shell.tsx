import './shared/appearance/appearance.css';
import { AppearanceProvider } from './shared/appearance/AppearanceContext';
import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClientProvider } from '@tanstack/react-query';
import './network-shell.css';
import './styles/network-shell-chrome.css';
import ShellSidebar from './shared/components/ShellSidebar';
import { useSidebarCounts } from './shared/components/sidebar/useSidebarCounts';
import { useSidebarDrawer } from './shared/components/sidebar/useSidebarDrawer';
import StandaloneNavigationToggle from './shared/components/StandaloneNavigationToggle';
import BrowserCapabilityNoticeDialog from './shared/components/BrowserCapabilityNoticeDialog';
import QuickMessagesShellLauncherLite from '@/features/messaging/components/QuickMessagesShellLauncherLite';
import { mountFeedbackSystem } from '@/shared/feedback';
import { SilentErrorBoundary } from '@/shared/components/ErrorBoundaries';
import { SocketProvider } from '@/shared/context/SocketContext';
import RealtimeBridge from '@/shared/realtime/RealtimeBridge';
import { createNetworkQueryClient } from '@/shared/query/createNetworkQueryClient';
import { installChunkRecovery } from '@/shared/utils/chunkRecovery';
import { syncBrowserUserBoundary } from '@/shared/utils/browserPrivacy';
import { resumeBrowserAlertsOnBoot } from '@/shared/push/resumeBrowserAlertsOnBoot';

installChunkRecovery();

const applyNetworkShellScope = (container: Element) => {
    container.classList.add('iarf-app', 'iarf-app--network', 'iarf-network');
    container.setAttribute('data-iarf-product', 'network');
    container.setAttribute('data-iarf-app', 'network');
    container.setAttribute('data-iarf-product-kind', 'react-shell');
    // Owned v1 boundary: see applyNetworkScope in main.tsx.
    container.setAttribute('data-iarf-appearance', 'v1');

    if (document.body?.classList.contains('iarf-app-page')) {
        document.documentElement.classList.add('iarf-network-app-page-root');
    }
};

const isWpAdminContext = () => {
    const pathname = window.location?.pathname || '';
    let isFrame = false;

    try {
        isFrame = window.self !== window.top;
    } catch {
        isFrame = true;
    }

    return (
        isFrame ||
        pathname.startsWith('/wp-admin/') ||
        document.body?.classList.contains('wp-admin') ||
        Boolean(document.getElementById('wpwrap'))
    );
};

export function NetworkShell() {
    const drawer = useSidebarDrawer();
    const settings = window.IARF_Settings || {};
    const isLoggedIn = Number(settings.user_id) > 0;
    const isApproved = settings.approval_status === 'approved';
    const counts = useSidebarCounts({
        messages: isLoggedIn && isApproved,
        notifications: isLoggedIn && isApproved,
    });

    if (!isLoggedIn) {
        return null;
    }

    return (
        <>
            <StandaloneNavigationToggle />
            <SilentErrorBoundary>
                <ShellSidebar drawer={drawer} counts={counts} />
            </SilentErrorBoundary>
            {isApproved && (
                <SilentErrorBoundary>
                    <QuickMessagesShellLauncherLite unreadCount={counts.messages} />
                </SilentErrorBoundary>
            )}
            <BrowserCapabilityNoticeDialog />
        </>
    );
}

const mount = () => {
    if (isWpAdminContext()) {
        return;
    }

    const container = document.getElementById('iarf-network-shell-root');
    if (!container || container.hasAttribute('data-mounted')) {
        return;
    }

    window.IARF_NETWORK_SHELL_MODE = true;
    syncBrowserUserBoundary(window.IARF_Settings?.user_id);
    resumeBrowserAlertsOnBoot();
    mountFeedbackSystem();
    applyNetworkShellScope(container);
    container.setAttribute('data-mounted', 'true');

    const queryClient = createNetworkQueryClient();

    createRoot(container).render(
        <React.StrictMode>
            <SilentErrorBoundary>
                <AppearanceProvider
                    owner={container}
                    localeContext={window.IARF_Settings?.localeContext}
                >
                    <QueryClientProvider client={queryClient}>
                        <SocketProvider>
                            <RealtimeBridge surface="shell" />
                            <NetworkShell />
                        </SocketProvider>
                    </QueryClientProvider>
                </AppearanceProvider>
            </SilentErrorBoundary>
        </React.StrictMode>,
    );
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mount);
} else {
    mount();
}
