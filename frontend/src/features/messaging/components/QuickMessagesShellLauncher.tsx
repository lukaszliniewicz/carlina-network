import React, { Suspense, useCallback, useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import api from '@/api/client';
import UniversalFloatingActionLauncher from './UniversalFloatingActionLauncher';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import {
    isChunkLoadError,
    loadChunkWithRecovery,
    requestUserInitiatedChunkRecovery,
} from '@/shared/utils/chunkRecovery';
import QuickMessagesWidgetLoaderBoundary from './QuickMessagesWidgetLoaderBoundary';
import {
    useQuickMessagesWidgetLoader,
    type QuickMessageOpenRequest,
} from './useQuickMessagesWidgetLoader';
import { pollingInterval, useSocketConnected } from '@/shared/realtime/socketPolling';

type QuickMessagesWidgetProps = {
    initialThreadId?: number | string | null;
    initialNewToId?: string | null;
    onClose?: () => void;
    onReady?: () => void;
};

const createQuickMessagesWidget = (): React.LazyExoticComponent<
    React.ComponentType<QuickMessagesWidgetProps>
> => React.lazy(() => loadChunkWithRecovery(() => import('./QuickMessagesWidget')));

export default function QuickMessagesShellLauncher() {
    const {
        openRequest,
        loadState,
        Widget: QuickMessagesWidget,
        requestOpen,
        close,
        closeFromWidget,
        handleLoadFailure,
        markReady,
        isActive,
        isLoading,
        isReady,
        chunkRecoveryRequired,
    } = useQuickMessagesWidgetLoader(createQuickMessagesWidget);

    const connected = useSocketConnected();
    const { data: inboxData } = useQuery({
        queryKey: ['inbox-info'],
        queryFn: () => api.get('iarf/v1/messages/unread-count').then((res) => res.data),
        enabled: !isActive,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchInterval: pollingInterval(connected, 60000),
        refetchOnWindowFocus: true,
    });

    useEffect(() => {
        const handleOpenEvent = (event: Event) => {
            if (isActive) return;

            const detail = (event as CustomEvent<QuickMessageOpenRequest>).detail || {};
            requestOpen({
                threadId: detail.threadId ?? null,
                userId: detail.userId ?? null,
            });
        };

        window.addEventListener('open-quick-message', handleOpenEvent);
        return () => window.removeEventListener('open-quick-message', handleOpenEvent);
    }, [isActive, requestOpen]);

    const handleOpen = useCallback(() => {
        requestOpen({ threadId: null, userId: null });
    }, [requestOpen]);

    const handleWidgetError = useCallback(
        (error: Error, componentStack: string) => {
            handleLoadFailure(isChunkLoadError(error, componentStack));
        },
        [handleLoadFailure],
    );

    const handleMessageRecovery = useCallback(() => {
        requestUserInitiatedChunkRecovery();
    }, []);

    const unreadCount = Number(inboxData?.count || 0);

    return (
        <>
            <UniversalFloatingActionLauncher
                unreadCount={unreadCount}
                messagesOpen={isReady}
                messagesLoading={isLoading}
                messagesRecoveryRequired={chunkRecoveryRequired}
                onOpenMessages={handleOpen}
                onRecoverMessages={handleMessageRecovery}
                onRequestCloseMessages={close}
            />
            {loadState !== 'idle' && (
                <QuickMessagesWidgetLoaderBoundary onError={handleWidgetError}>
                    <Suspense fallback={null}>
                        <QuickMessagesWidget
                            initialThreadId={openRequest?.threadId ?? null}
                            initialNewToId={
                                openRequest?.userId != null ? String(openRequest.userId) : null
                            }
                            onClose={closeFromWidget}
                            onReady={markReady}
                        />
                    </Suspense>
                </QuickMessagesWidgetLoaderBoundary>
            )}
        </>
    );
}
