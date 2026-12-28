import React, { useState, useCallback, useRef, useEffect } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import api from '@/api';
import Icon from '../../../shared/components/Icon';
import { Button, HeaderRow, IconButton, TextField } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { setQuickMessageState } from '@/shared/realtime/quickMessageState';
import '@/index.css';
import type { Thread } from '@/types';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { __ } from '@/shared/i18n/wordpress';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { pollingInterval, useSocketConnected } from '@/shared/realtime/socketPolling';

const ChatArea = React.lazy(() => loadChunkWithRecovery(() => import('./ChatArea')));
const ThreadItem = React.lazy(() => loadChunkWithRecovery(() => import('./ThreadItem')));
const UserSearchModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/shared/members/UserSearchModal')),
);

interface QuickMessagesWidgetProps {
    initialThreadId?: number | string | null;
    initialNewToId?: string | null;
    onClose?: () => void;
    onReady?: () => void;
}

interface WidgetPosition {
    right: number;
}

interface OpenQuickMessageDetail {
    userId?: number | string;
    threadId?: number | string;
}

const defaultPosition: WidgetPosition = { right: 24 };

const readSavedPosition = (): WidgetPosition => {
    try {
        const value: unknown = JSON.parse(localStorage.getItem('iarf_widget_pos') || 'null');
        if (
            value &&
            typeof value === 'object' &&
            'right' in value &&
            Number.isFinite(Number(value.right))
        ) {
            return { right: Number(value.right) };
        }
    } catch {
        // Ignore malformed or unavailable browser storage.
    }
    return defaultPosition;
};

export default function QuickMessagesWidget({
    initialThreadId = null,
    initialNewToId = null,
    onClose,
    onReady,
}: QuickMessagesWidgetProps = {}) {
    const queryClient = useQueryClient();

    const [activeThreadId, setActiveThreadId] = useState<number | string | null>(initialThreadId);
    const [activeNewToId, setActiveNewToId] = useState<string | null>(initialNewToId);
    const [isSearchOpen, setIsSearchOpen] = useState(false);
    const [threadSearch, setThreadSearch] = useState('');

    // 1. Persistence & Position state
    const [position, setPosition] = useState<WidgetPosition>(readSavedPosition);

    const [isDesktop, setIsDesktop] = useState(
        typeof window !== 'undefined' ? window.innerWidth >= 640 : false,
    );
    const [isMaximized, setIsMaximized] = useState(false);

    const widgetRef = useRef<HTMLDivElement>(null);
    const dragRef = useRef({ startX: 0, startY: 0, initialRight: 24 });
    const dragThresholdRef = useRef(false);

    useEffect(() => {
        onReady?.();
    }, [onReady]);

    // Responsive constraint enforcer
    useEffect(() => {
        const handleResize = () => {
            setIsDesktop(window.innerWidth >= 640);

            if (window.innerWidth >= 640 && !isMaximized && widgetRef.current) {
                const wW = widgetRef.current.offsetWidth;
                setPosition((prev) => ({
                    right: Math.max(10, Math.min(window.innerWidth - wW - 10, prev.right)),
                }));
            }
        };
        handleResize();
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [isMaximized]);

    // 2. Event Listener logic
    useEffect(() => {
        const handleOpenEvent = (event: Event) => {
            const { userId, threadId } =
                (event as CustomEvent<OpenQuickMessageDetail>).detail || {};

            if (threadId) {
                setActiveThreadId(threadId);
                setActiveNewToId(null);
            } else if (userId) {
                setActiveNewToId(String(userId));
                setActiveThreadId(null);
            }
        };

        window.addEventListener('open-quick-message', handleOpenEvent);
        return () => window.removeEventListener('open-quick-message', handleOpenEvent);
    }, []);

    useEffect(() => {
        setQuickMessageState({
            isOpen: true,
            threadId: activeThreadId,
        });
    }, [activeThreadId]);

    useEffect(
        () => () => {
            setQuickMessageState({ isOpen: false, threadId: null });
        },
        [],
    );

    // 3. Real-time Badge Sync via Socket Context Event
    useEffect(() => {
        const handleRefresh = () => {
            queryClient.invalidateQueries({ queryKey: ['threads'] });
            queryClient.invalidateQueries({ queryKey: ['inbox-info'] });
        };
        window.addEventListener('refresh-messages', handleRefresh);
        return () => window.removeEventListener('refresh-messages', handleRefresh);
    }, [queryClient]);

    const onMouseMove = useCallback(
        (event: MouseEvent | TouchEvent) => {
            if (isMaximized || !isDesktop) return;
            event.preventDefault();
            const touch = 'touches' in event ? event.touches[0] : undefined;
            const clientX = touch?.clientX ?? ('clientX' in event ? event.clientX : 0);
            const clientY = touch?.clientY ?? ('clientY' in event ? event.clientY : 0);

            const deltaX = dragRef.current.startX - clientX;
            const deltaY = dragRef.current.startY - clientY;

            // Click vs Drag threshold logic (friction fix)
            if (!dragThresholdRef.current) {
                const distance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
                if (distance > 3) {
                    dragThresholdRef.current = true;
                } else {
                    return;
                }
            }

            const wW = widgetRef.current ? widgetRef.current.offsetWidth : 400;
            const maxRight = window.innerWidth - wW - 10;

            setPosition({
                right: Math.max(10, Math.min(maxRight, dragRef.current.initialRight + deltaX)),
            });
        },
        [isMaximized, isDesktop],
    );

    const onMouseUp = useCallback(
        function handleMouseUp() {
            dragThresholdRef.current = false;
            document.removeEventListener('mousemove', onMouseMove);
            document.removeEventListener('mouseup', handleMouseUp);
            document.removeEventListener('touchmove', onMouseMove);
            document.removeEventListener('touchend', handleMouseUp);

            setPosition((prev) => {
                localStorage.setItem('iarf_widget_pos', JSON.stringify(prev));
                return prev;
            });
        },
        [onMouseMove],
    );

    const onMouseDown = useCallback(
        (event: React.MouseEvent<HTMLDivElement> | React.TouchEvent<HTMLDivElement>) => {
            if (isMaximized || !isDesktop) return;
            if (event.target instanceof Element && event.target.closest('button')) return;

            const touch = 'touches' in event ? event.touches[0] : undefined;
            const clientX = touch?.clientX ?? ('clientX' in event ? event.clientX : 0);
            const clientY = touch?.clientY ?? ('clientY' in event ? event.clientY : 0);

            dragRef.current = {
                startX: clientX,
                startY: clientY,
                initialRight: position.right,
            };

            document.addEventListener('mousemove', onMouseMove);
            document.addEventListener('mouseup', onMouseUp);
            document.addEventListener('touchmove', onMouseMove, { passive: false });
            document.addEventListener('touchend', onMouseUp);
        },
        [position, onMouseMove, onMouseUp, isMaximized, isDesktop],
    );

    const connected = useSocketConnected();
    const threadsQuery = useQuery({
        queryKey: ['threads'],
        queryFn: () => api.get<Thread[]>('iarf/v1/messages/all').then((res) => res.data),
        enabled: !activeThreadId && !activeNewToId,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchInterval: pollingInterval(connected, 15000),
        refetchOnWindowFocus: true,
    });

    const { data: threads, isLoading } = threadsQuery;

    const filteredThreads = threads?.filter(
        (thread) =>
            thread.recipients?.some((recipient) =>
                recipient.name.toLowerCase().includes(threadSearch.toLowerCase()),
            ) ||
            (typeof thread.excerpt === 'string' ? thread.excerpt : thread.excerpt?.rendered || '')
                .toLowerCase()
                .includes(threadSearch.toLowerCase()) ||
            thread.last_message_preview?.toLowerCase().includes(threadSearch.toLowerCase()),
    );

    const hasActiveConversation = !!(activeThreadId || activeNewToId);
    const occupiesViewport = isMaximized || !isDesktop;

    const handleBackToThreads = useCallback(() => {
        setActiveThreadId(null);
        setActiveNewToId(null);
    }, []);

    const handleClose = useCallback(() => {
        onClose?.();
    }, [onClose]);

    return (
        <div
            className="fixed z-[10050] flex flex-col items-end"
            style={{
                right: occupiesViewport ? 0 : isDesktop ? position.right : 8,
                bottom: occupiesViewport
                    ? 0
                    : isDesktop
                      ? 12
                      : 'calc(env(safe-area-inset-bottom, 0px) + 8px)',
                width: occupiesViewport ? '100vw' : 'auto',
                height: occupiesViewport ? '100dvh' : 'auto',
            }}
        >
            <div
                ref={widgetRef}
                className={`bg-white shadow-2xl border border-gray-200 flex flex-col overflow-hidden origin-bottom-right transition-all duration-300 ease-out ${
                    occupiesViewport
                        ? 'w-full h-full rounded-none'
                        : 'w-[calc(100vw-1rem)] h-[calc(100dvh-1rem)] max-h-[calc(100dvh-1rem)] rounded-2xl sm:w-[400px] sm:h-[calc(100dvh-1.5rem)] sm:max-h-[calc(100dvh-1.5rem)]'
                } scale-100 opacity-100 translate-y-0`}
            >
                <HeaderRow
                    size="sm"
                    onMouseDown={onMouseDown}
                    onTouchStart={onMouseDown}
                    className={`quick-message-widget-header bg-primary p-4 shrink-0 ${isDesktop ? 'cursor-move' : 'cursor-default'}`}
                    titleClassName="min-w-0 gap-2 text-white"
                    actionsClassName="gap-3"
                    actions={
                        <>
                            {isDesktop && (
                                <IconButton
                                    type="button"
                                    onClick={() => setIsMaximized(!isMaximized)}
                                    className="quick-message-header-button iarf-ui-button--round"
                                    variant="header"
                                    size="sm"
                                    icon={isMaximized ? 'compress' : 'expand'}
                                    iconClassName="quick-message-header-button-icon h-3.5 w-3.5"
                                    aria-label={
                                        isMaximized
                                            ? __('Restore', 'iarf-network')
                                            : __('Maximize', 'iarf-network')
                                    }
                                    title={
                                        isMaximized
                                            ? __('Restore', 'iarf-network')
                                            : __('Maximize', 'iarf-network')
                                    }
                                />
                            )}
                            <IconButton
                                type="button"
                                onClick={handleClose}
                                className="quick-message-header-button iarf-ui-button--round"
                                variant="header"
                                size="sm"
                                icon="times"
                                iconClassName="quick-message-header-button-icon h-3.5 w-3.5"
                                aria-label={__('Close', 'iarf-network')}
                                title={__('Close', 'iarf-network')}
                            />
                        </>
                    }
                >
                    {hasActiveConversation && (
                        <Button
                            type="button"
                            onClick={handleBackToThreads}
                            className="quick-message-back-button"
                            variant="header"
                            size="sm"
                            icon="arrow-left"
                            label={__('Back', 'iarf-network')}
                            iconClassName="quick-message-back-button-icon"
                            title={__('Back to conversations', 'iarf-network')}
                        />
                    )}
                    <div className="flex min-w-0 items-center gap-2 pointer-events-none">
                        <Icon name="comments" className="quick-message-header-icon h-4 w-4" />
                        <span className="quick-message-title">
                            {__('Messages', 'iarf-network')}
                        </span>
                    </div>
                </HeaderRow>

                <div className="flex-1 overflow-hidden flex flex-col relative bg-gray-50">
                    {activeThreadId || activeNewToId ? (
                        <div className="flex-1 flex flex-col overflow-hidden bg-white">
                            <React.Suspense
                                fallback={
                                    <div className="flex-1 flex items-center justify-center text-gray-500">
                                        <Icon name="circle-notch" className="animate-spin mr-2" />
                                        <span className="text-sm">
                                            {__('Loading chat...', 'iarf-network')}
                                        </span>
                                    </div>
                                }
                            >
                                <ChatArea
                                    threadId={activeThreadId}
                                    newToId={activeNewToId}
                                    onThreadCreated={(id) => {
                                        setActiveThreadId(id);
                                        setActiveNewToId(null);
                                    }}
                                    onDraftChange={(ids) => {
                                        setActiveNewToId(ids);
                                        setActiveThreadId(null);
                                    }}
                                    onThreadDeleted={() => setActiveThreadId(null)}
                                    onBack={handleBackToThreads}
                                    isQuickMode={true}
                                />
                            </React.Suspense>
                        </div>
                    ) : (
                        <div className="flex-1 flex flex-col overflow-hidden">
                            <div className="p-4 bg-white border-b border-gray-100 flex gap-2 shrink-0">
                                <TextField
                                    icon="search"
                                    value={threadSearch}
                                    onChange={(e) => setThreadSearch(e.target.value)}
                                    placeholder={__('Search conversations...', 'iarf-network')}
                                    shellClassName="flex-1 h-[40px]"
                                />
                                <IconButton
                                    type="button"
                                    onClick={() => setIsSearchOpen(true)}
                                    className="quick-message-new-button"
                                    variant="primary"
                                    size="md"
                                    icon="plus"
                                    iconClassName="quick-message-new-button-icon h-3.5 w-3.5"
                                    aria-label={__('New Message', 'iarf-network')}
                                    title={__('New Message', 'iarf-network')}
                                />
                            </div>

                            <div className="flex-1 overflow-y-auto p-2 space-y-1 custom-scrollbar bg-white">
                                {isLoading ? (
                                    <div className="p-8 text-center text-gray-500">
                                        <Icon name="circle-notch" className="animate-spin mb-2" />
                                        <div className="text-xs">
                                            {__('Loading chats...', 'iarf-network')}
                                        </div>
                                    </div>
                                ) : threadsQuery.isLoadingError ? (
                                    <LoadFailed query={threadsQuery} />
                                ) : filteredThreads?.length === 0 ? (
                                    <div className="p-12 text-center">
                                        <Icon
                                            name="comment-slash"
                                            className="quick-message-empty-icon h-8 w-8"
                                        />
                                        <div className="text-gray-500 text-sm font-medium">
                                            {__('No conversations found', 'iarf-network')}
                                        </div>
                                    </div>
                                ) : (
                                    <React.Suspense
                                        fallback={
                                            <div className="p-8 text-center text-gray-500">
                                                <Icon
                                                    name="circle-notch"
                                                    className="animate-spin mb-2"
                                                />
                                                <div className="text-xs">
                                                    {__('Loading conversations...', 'iarf-network')}
                                                </div>
                                            </div>
                                        }
                                    >
                                        {filteredThreads?.map((thread) => (
                                            <ThreadItem
                                                key={thread.id}
                                                thread={thread}
                                                isActive={false}
                                                onClick={() => setActiveThreadId(thread.id)}
                                            />
                                        ))}
                                    </React.Suspense>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {isSearchOpen && (
                <React.Suspense fallback={null}>
                    <UserSearchModal
                        onClose={() => setIsSearchOpen(false)}
                        onUserSelected={(userId: string) => {
                            setActiveNewToId(String(userId));
                            setActiveThreadId(null);
                            setIsSearchOpen(false);
                        }}
                    />
                </React.Suspense>
            )}
        </div>
    );
}
