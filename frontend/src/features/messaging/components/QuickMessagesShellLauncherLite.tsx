import React, { Suspense, useCallback, useEffect } from 'react';
import UniversalFloatingActionLauncher from './UniversalFloatingActionLauncher';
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

type QuickMessagesWidgetShellHostProps = {
    initialThreadId?: number | string | null;
    initialNewToId?: string | null;
    onClose?: () => void;
    onReady?: () => void;
};

const createQuickMessagesWidgetShellHost = (): React.LazyExoticComponent<
    React.ComponentType<QuickMessagesWidgetShellHostProps>
> => React.lazy(() => loadChunkWithRecovery(() => import('./QuickMessagesWidgetShellHost')));

type QuickMessagesShellLauncherLiteProps = {
    unreadCount?: number;
};

export default function QuickMessagesShellLauncherLite({
    unreadCount = 0,
}: QuickMessagesShellLauncherLiteProps) {
    const {
        openRequest,
        loadState,
        Widget: QuickMessagesWidgetShellHost,
        requestOpen,
        close,
        closeFromWidget,
        handleLoadFailure,
        markReady,
        isActive,
        isLoading,
        isReady,
        chunkRecoveryRequired,
    } = useQuickMessagesWidgetLoader(createQuickMessagesWidgetShellHost);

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
                        <QuickMessagesWidgetShellHost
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
