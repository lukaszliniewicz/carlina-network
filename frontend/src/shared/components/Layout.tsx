import AppearanceControl from '../appearance/AppearanceControl';
import { useAppearanceDescendant } from '../appearance/useAppearanceSurface';
import StandaloneNavigationToggle from './StandaloneNavigationToggle';
import React, { useEffect, useRef } from 'react';
import { matchPath, useLocation } from 'react-router';
import Sidebar from './Sidebar';
import { SilentErrorBoundary } from '@/shared/components/ErrorBoundaries';
import { useSidebarDrawer } from './sidebar/useSidebarDrawer';
import { useRouteScrollPosition } from '../navigation/useRouteScrollPosition';
import QuickMessagesShellLauncher from '@/features/messaging/components/QuickMessagesShellLauncher';
import { usePWAUpdate } from '@/shared/hooks/usePWA';
import BrowserCapabilityNoticeDialog from './BrowserCapabilityNoticeDialog';
import { toast } from '@/shared/feedback';
import { useSocket } from '@/shared/context/socketContextState';
import { __, sprintf } from '@/shared/i18n/wordpress';
import PageTitle from '@/shared/navigation/PageTitle';

function PWAUpdateToast(): null {
    const { updateAvailable, reloadForUpdate, dismissUpdate } = usePWAUpdate();

    useEffect(() => {
        if (!updateAvailable) {
            toast.dismiss('pwa-update');
            return;
        }

        toast.show({
            id: 'pwa-update',
            kind: 'info',
            title: __('Update available', 'iarf-network'),
            message: __('A fresh version is ready.', 'iarf-network'),
            duration: null,
            placement: 'top',
            action: { label: __('Reload', 'iarf-network'), onClick: reloadForUpdate },
            secondaryAction: { label: __('Later', 'iarf-network'), onClick: dismissUpdate },
            onDismiss: dismissUpdate,
        });
    }, [dismissUpdate, reloadForUpdate, updateAvailable]);

    return null;
}

interface ApiFailureDetail {
    kind?: 'offline' | 'timeout' | 'session' | 'approval';
    requestId?: string;
    operation?: 'message_count' | 'learning_events';
}

function ApiFailureToastBridge(): null {
    useEffect(() => {
        const handleFailure = (event: Event) => {
            const detail = (event as CustomEvent<ApiFailureDetail>).detail || {};
            const withReference = (message: string) =>
                detail.requestId
                    ? sprintf(
                          /* translators: 1: message text, 2: request reference. */
                          __('%1$s Reference: %2$s.', 'iarf-network'),
                          message,
                          detail.requestId,
                      )
                    : message;

            if (detail.kind === 'offline') {
                toast.message(
                    __('You appear to be offline. Changes will need a connection.', 'iarf-network'),
                    {
                        id: 'api-offline',
                        title: __('Connection unavailable', 'iarf-network'),
                    },
                );
            } else if (detail.kind === 'timeout') {
                const backgroundMessage =
                    detail.operation === 'message_count'
                        ? __(
                              'The unread message count could not be refreshed. We’ll try again automatically.',
                              'iarf-network',
                          )
                        : detail.operation === 'learning_events'
                          ? __(
                                'Your viewing progress could not be saved yet. We’ll try again automatically.',
                                'iarf-network',
                            )
                          : '';
                toast.message(
                    withReference(
                        backgroundMessage ||
                            __('The server took too long to respond.', 'iarf-network'),
                    ),
                    {
                        id: 'api-timeout',
                        title: backgroundMessage
                            ? __('Background update delayed', 'iarf-network')
                            : __('Request timed out', 'iarf-network'),
                    },
                );
            } else if (detail.kind === 'session') {
                // In a tab of its own, so that what is being written here stays.
                toast.error(
                    withReference(
                        __(
                            'Sign in again in a new tab, then come back and carry on. What you have written here stays.',
                            'iarf-network',
                        ),
                    ),
                    {
                        id: 'api-session',
                        title: __('Session expired', 'iarf-network'),
                        action: {
                            label: __('Sign in', 'iarf-network'),
                            onClick: () => {
                                window.open(
                                    window.IARF_Settings?.login_url || '/wp-login.php',
                                    '_blank',
                                    'noopener',
                                );
                            },
                        },
                    },
                );
            } else if (detail.kind === 'approval') {
                toast.error(
                    __(
                        'Your account access has changed. Reloading will show the current status.',
                        'iarf-network',
                    ),
                    {
                        id: 'api-approval',
                        title: __('Access changed', 'iarf-network'),
                        action: {
                            label: __('Reload', 'iarf-network'),
                            onClick: () => window.location.reload(),
                        },
                    },
                );
            }
        };

        window.addEventListener('iarf-api-failure', handleFailure);
        return () => window.removeEventListener('iarf-api-failure', handleFailure);
    }, []);

    return null;
}

function RealtimeStatus({ inset }: { inset: boolean }) {
    const { realtimeStatus } = useSocket();

    if (realtimeStatus !== 'reconnecting' && realtimeStatus !== 'degraded') return null;

    const degraded = realtimeStatus === 'degraded';
    return (
        <div
            className={`mb-3 rounded-lg border px-4 py-3 text-sm ${inset ? 'mx-3 mt-3' : ''} ${
                degraded
                    ? 'border-amber-300 bg-amber-50 text-amber-950'
                    : 'border-blue-200 bg-blue-50 text-blue-950'
            }`}
            role="status"
            aria-live="polite"
        >
            <strong>
                {degraded
                    ? __('Realtime updates are delayed.', 'iarf-network')
                    : __('Reconnecting realtime updates…', 'iarf-network')}
            </strong>{' '}
            {degraded
                ? __(
                      'Messages and presence may be stale; ordinary page actions still use the server.',
                      'iarf-network',
                  )
                : __('Live messages and presence will resume automatically.', 'iarf-network')}
        </div>
    );
}

export default function Layout({ children }: { children: React.ReactNode }): React.ReactElement {
    const drawer = useSidebarDrawer();
    const location = useLocation();
    const contentRef = useRef<HTMLDivElement | null>(null);
    // The route canvas is an owned v1 boundary bound to the app owner, so it
    // follows the shared palette in Theme-host and neutral-theme standalone
    // installs alike. No document watching; focus/form/scroll untouched.
    useAppearanceDescendant(contentRef);

    const settings = window.IARF_Settings || {};
    const ROOT = settings.app_root || '/network';
    const isLoggedIn = Number(settings.user_id) > 0;
    const isApproved = settings.approval_status === 'approved';

    // Treat /network, /groups, and /register as app pages for route-level layout.
    const isAppPage =
        location.pathname.startsWith(ROOT) ||
        location.pathname.startsWith('/groups/') ||
        location.pathname.startsWith('/register');

    // Detect Messages Page (Exact or with query params)
    const isMessagesPage = location.pathname.startsWith(`${ROOT}/messages`);
    const isCourseCataloguePage = Boolean(matchPath(`${ROOT}/courses`, location.pathname));
    const isCourseItemPage = [
        `${ROOT}/courses/:id`,
        `${ROOT}/courses/:id/:tab`,
        `${ROOT}/courses/:id/content/:session`,
        `${ROOT}/courses/:id/content/:session/text/:text`,
    ].some((pattern) => {
        const match = matchPath(pattern, location.pathname);
        return Boolean(
            match &&
            match.params.id !== 'create' &&
            !['edit', 'manage', 'work'].includes(match.params.tab || ''),
        );
    });

    // Pages that run across the whole window and keep their own margins.
    const wideFrame = isCourseItemPage
        ? 'iarf-course-item-frame'
        : isCourseCataloguePage
          ? 'iarf-catalogue-frame'
          : matchPath(`${ROOT}/members/:slug/*`, location.pathname)
            ? 'iarf-member-frame'
            : null;

    useRouteScrollPosition(ROOT, isAppPage);

    return (
        <>
            <PageTitle
                path={
                    location.pathname.startsWith(ROOT) ? location.pathname.slice(ROOT.length) : null
                }
            />
            {isLoggedIn && <StandaloneNavigationToggle />}
            {isLoggedIn && (
                <SilentErrorBoundary>
                    <Sidebar drawer={drawer} />
                </SilentErrorBoundary>
            )}

            {!isLoggedIn && (
                <div className="network-anonymous-appearance">
                    <AppearanceControl />
                </div>
            )}
            {isLoggedIn && isApproved && !isMessagesPage && (
                <SilentErrorBoundary>
                    <QuickMessagesShellLauncher />
                </SilentErrorBoundary>
            )}
            <PWAUpdateToast />
            <ApiFailureToastBridge />
            <BrowserCapabilityNoticeDialog />

            <div
                ref={contentRef}
                className="iarf-app-content relative w-full"
                data-iarf-appearance="v1"
                data-iarf-product="network"
                data-iarf-slot={isAppPage ? 'primary-content' : 'embed-content'}
            >
                {/* Messages and immersive learning pages own their canvas spacing. */}
                {isMessagesPage ? (
                    <div className="w-full h-full">{children}</div>
                ) : (
                    <div
                        className={`iarf-app-frame w-full ${wideFrame ?? 'max-w-[1400px] mx-auto px-2.5 sm:px-6 lg:px-8 py-3 sm:py-8'}`}
                    >
                        <RealtimeStatus inset={wideFrame !== null} />
                        {children}
                    </div>
                )}
            </div>
        </>
    );
}
