import { type ComponentType, type LazyExoticComponent, useCallback, useState } from 'react';

export type QuickMessageOpenRequest = {
    threadId?: number | string | null;
    userId?: number | string | null;
};

type QuickMessagesWidgetLoadState = 'idle' | 'loading' | 'ready';

/**
 * Keeps the universal launcher available until the lazy message widget has
 * committed, rather than treating a requested chunk as an already-open widget.
 */
type RetryableWidget<TProps extends object> = LazyExoticComponent<ComponentType<TProps>>;

export function useQuickMessagesWidgetLoader<TProps extends object>(
    createWidget: () => RetryableWidget<TProps>,
) {
    const [openRequest, setOpenRequest] = useState<QuickMessageOpenRequest | null>(null);
    const [loadState, setLoadState] = useState<QuickMessagesWidgetLoadState>('idle');
    const [attemptId, setAttemptId] = useState(0);
    const [Widget, setWidget] = useState<RetryableWidget<TProps>>(() => createWidget());
    const [chunkRecoveryRequired, setChunkRecoveryRequired] = useState(false);

    const requestOpen = useCallback(
        (request: QuickMessageOpenRequest) => {
            if (chunkRecoveryRequired) return;
            setOpenRequest(request);
            setLoadState('loading');
            setAttemptId((current) => current + 1);
            setWidget(() => createWidget());
        },
        [chunkRecoveryRequired, createWidget],
    );

    const close = useCallback(() => {
        setOpenRequest(null);
        setLoadState('idle');
    }, []);

    const closeFromWidget = useCallback(() => {
        close();
        window.requestAnimationFrame(() => {
            document.getElementById('iarf-universal-action-button')?.focus({ preventScroll: true });
        });
    }, [close]);

    const handleLoadFailure = useCallback((requiresChunkRecovery: boolean) => {
        setOpenRequest(null);
        setLoadState('idle');
        setChunkRecoveryRequired(requiresChunkRecovery);
    }, []);

    const markReady = useCallback(() => {
        setLoadState((current) => (current === 'loading' ? 'ready' : current));
    }, []);

    return {
        openRequest,
        loadState,
        attemptId,
        Widget,
        chunkRecoveryRequired,
        requestOpen,
        close,
        closeFromWidget,
        handleLoadFailure,
        markReady,
        isActive: loadState !== 'idle',
        isLoading: loadState === 'loading',
        isReady: loadState === 'ready',
    };
}
