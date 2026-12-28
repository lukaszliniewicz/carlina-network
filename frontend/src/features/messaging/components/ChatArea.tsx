import { toast } from '@/shared/feedback';
import React, { useCallback, useEffect, useRef, useState, useLayoutEffect, useMemo } from 'react';
import {
    useQuery,
    useInfiniteQuery,
    useQueryClient,
    type InfiniteData,
    type QueryClient,
} from '@tanstack/react-query';
import api from '@/api';
import { getThreadPage, postThreadRead } from '@/api/messagingRequests';
import { useSocket } from '@/shared/context/socketContextState';
import type { Thread, Message, User } from '@/types';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { navigateNetworkPath } from '@/shared/navigation/navigateNetworkPath';
import { chatDraftScope, chatDraftStoreForMember } from '../chatDraftStore';
import { useChatMessageCommands } from '../useChatMessageCommands';
import { nextThreadPageParam } from '../chatThreadPages';
import { cancelNewestThreadRefresh, refreshNewestThreadPage } from '../chatThreadRefresh';
import ChatMessageHistory from './ChatMessageHistory';
import ChatComposer from './ChatComposer';
import ChatConversationHeader from './ChatConversationHeader';
import { isChatThreadReadBlocked } from '../useChatConversationCommands';
import { useChatCalendarDay } from '../useChatCalendarDay';
import { __ } from '@/shared/i18n/wordpress';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { isRefused } from '@/shared/utils/isRefused';

interface ChatAreaProps {
    threadId?: string | number | null;
    newToId?: string | null;
    onThreadCreated?: (id: number) => void;
    onDraftChange?: (ids: string | null) => void;
    onThreadDeleted?: () => void;
    onBack?: () => void;
    isQuickMode?: boolean;
}

type ThreadPages = InfiniteData<Thread>;

const settings = window.IARF_Settings || { user_id: 0 };
const ROOT = settings.app_root || '/network';
const CURRENT_USER_ID = parseInt(String(settings.user_id), 10);

/** A conversation is in view when its tab is showing and the window has the focus. */
const isThreadInView = () => document.visibilityState === 'visible' && document.hasFocus();

/** The newest message the server has numbered. A read mark names it, so a conversation is marked
 * once for each newest message. */
const newestSavedMessageId = (pages: ThreadPages | undefined): number | null => {
    const ids = (pages?.pages[0]?.messages ?? [])
        .map((message) => Number(message.id))
        .filter((id) => Number.isFinite(id));
    return ids.length ? Math.max(...ids) : null;
};

/** Names a conversation's newest saved message, so the read is sent once for each one. */
const readMarkOf = (queryClient: QueryClient, threadId: number | string): string | null => {
    const newest = newestSavedMessageId(
        queryClient.getQueryData<ThreadPages>(['messages', threadId]),
    );
    return newest === null ? null : `${threadId}:${newest}`;
};

const ChatArea: React.FC<ChatAreaProps> = ({
    threadId,
    newToId,
    onThreadCreated,
    onDraftChange,
    onThreadDeleted,
    onBack,
    isQuickMode = false,
}) => {
    const navigate = navigateNetworkPath;
    const queryClient = useQueryClient();
    const scrollContainerRef = useRef<HTMLDivElement>(null);
    const bottomSpacerRef = useRef<HTMLDivElement>(null);
    const [composerStore] = useState(chatDraftStoreForMember);
    const composerScope = chatDraftScope(threadId, newToId);
    const calendarDay = useChatCalendarDay();
    const [userScrolledUp, setUserScrolledUp] = useState(false);
    // Messages from others that arrived while the reader was scrolled up. They are offered as
    // "New messages" instead of moving the reader.
    const [unseenWhileAway, setUnseenWhileAway] = useState(false);
    // The scroll state as the handlers last saw it. The socket handler is attached once, so it
    // cannot read the state of the render it was attached in.
    const scrolledUpRef = useRef(false);
    const [isFullscreen, setIsFullscreen] = useState(false);
    const { socket } = useSocket();
    const dbReadTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    const dbReadControllerRef = useRef<AbortController | null>(null);
    const readMarkRef = useRef<string | null>(null);
    // 1. INSTANT: Tell peers via Socket
    const broadcastReadStatus = useCallback(() => {
        if (!socket || !threadId || isChatThreadReadBlocked(queryClient, threadId)) return;
        const nowISO = new Date().toISOString();

        socket.emit('mark_read', {
            threadId,
            userId: CURRENT_USER_ID,
        });

        // Optimistic Local Update (Updates your own UI instantly)
        queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) => {
            if (!old || !old.pages) return old;
            const newPages = [...old.pages];
            if (newPages.length > 0) {
                const updatedRecipients = newPages[0].recipients.map((r) => {
                    if (r.user_id === CURRENT_USER_ID) {
                        return { ...r, last_read_at: nowISO };
                    }
                    return r;
                });
                newPages[0] = { ...newPages[0], recipients: updatedRecipients };
            }
            return { ...old, pages: newPages };
        });
    }, [queryClient, socket, threadId]);

    const cancelPersistReadStatus = useCallback(() => {
        if (dbReadTimeoutRef.current) clearTimeout(dbReadTimeoutRef.current);
        dbReadTimeoutRef.current = null;
        dbReadControllerRef.current?.abort();
        dbReadControllerRef.current = null;
    }, []);

    // Read persistence owns its timer and transport, including a socketless view. It sends the read
    // once for each newest saved message, so a refresh or a repeated event with nothing new sends nothing.
    const persistReadStatus = useCallback(() => {
        if (!threadId || isChatThreadReadBlocked(queryClient, threadId)) return;
        // The newest message is already marked, or its mark is on its way: nothing to cancel.
        const mark = readMarkOf(queryClient, threadId);
        if (!mark || readMarkRef.current === mark) return;
        cancelPersistReadStatus();
        dbReadTimeoutRef.current = setTimeout(() => {
            dbReadTimeoutRef.current = null;
            if (isChatThreadReadBlocked(queryClient, threadId) || !isThreadInView()) return;
            const current = readMarkOf(queryClient, threadId);
            if (!current || readMarkRef.current === current) return;
            readMarkRef.current = current;
            const controller = new AbortController();
            dbReadControllerRef.current = controller;
            void postThreadRead(api, threadId, controller.signal)
                .catch((error) => {
                    // A read that did not arrive is sent again on the next event.
                    if (readMarkRef.current === current) readMarkRef.current = null;
                    if (!controller.signal.aborted) console.error(error);
                })
                .finally(() => {
                    if (dbReadControllerRef.current === controller)
                        dbReadControllerRef.current = null;
                });
        }, 1000);
    }, [cancelPersistReadStatus, queryClient, threadId]);

    useLayoutEffect(() => cancelPersistReadStatus, [cancelPersistReadStatus, threadId]);

    // Hiding a conversation cancels its reads: the read itself and a refresh of its newest page.
    const cancelReadTransports = useCallback(() => {
        cancelPersistReadStatus();
        if (threadId) cancelNewestThreadRefresh(queryClient, threadId);
    }, [cancelPersistReadStatus, queryClient, threadId]);

    // Any change to this conversation's messages (a refresh, a message from the socket, a send)
    // is a reason to mark it read while it is in view. The timer above decides whether to send.
    useLayoutEffect(
        () =>
            queryClient.getQueryCache().subscribe((event) => {
                if (
                    event.type === 'updated' &&
                    event.action.type === 'success' &&
                    event.query.queryKey[0] === 'messages' &&
                    String(event.query.queryKey[1]) === String(threadId) &&
                    isThreadInView()
                )
                    persistReadStatus();
            }),
        [persistReadStatus, queryClient, threadId],
    );

    // 3. Combined Handler
    const markAsRead = useCallback(() => {
        broadcastReadStatus(); // <--- Fired 0ms
        persistReadStatus(); // Persisted after the one-second throttle
    }, [broadcastReadStatus, persistReadStatus]);

    useEffect(() => {
        const handleChange = () => setIsFullscreen(!!document.fullscreenElement);
        document.addEventListener('fullscreenchange', handleChange);
        return () => document.removeEventListener('fullscreenchange', handleChange);
    }, []);

    // 1. Fetch Messages with Pagination (Infinite Query)
    const messagesQuery = useInfiniteQuery({
        queryKey: ['messages', threadId],
        queryFn: async ({ pageParam = 0, signal, client, queryKey }): Promise<Thread> => {
            if (isChatThreadReadBlocked(client, threadId)) {
                // Cancel the actual retryer, so a read racing removal returns to
                // idle rather than leaving a silent thrown cancellation fetching.
                void client.cancelQueries({ queryKey, exact: true });
                throw new Error('Conversation reads are paused during removal.');
            }
            if (!threadId) throw new Error('No conversation is open.');
            const res = await getThreadPage(api, threadId, { beforeId: pageParam, signal });
            return res.data;
        },
        getNextPageParam: nextThreadPageParam,
        enabled: !!threadId && !isChatThreadReadBlocked(queryClient, threadId),
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // A refetch would load every page again. The newest page is refreshed on its own
        // while the socket is not joined (see the effects below).
        refetchOnMount: false,
        refetchOnReconnect: false,
        refetchOnWindowFocus: false,
        initialPageParam: 0,
    });

    const {
        data: threadDataPages,
        isLoading,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
    } = messagesQuery;
    // A conversation left, removed or never the reader's: nothing can be written to it either.
    const isClosedToReader = messagesQuery.isLoadingError && isRefused(messagesQuery.error);

    // Whether the socket has joined this conversation. While it has, messages arrive over the
    // socket and nothing polls. Without it, the newest page is refreshed every 15 seconds.
    const [joinedThread, setJoinedThread] = useState<string | number | null>(null);
    const joined = joinedThread !== null && String(joinedThread) === String(threadId);
    const catchUpAfterJoinRef = useRef(false);
    useLayoutEffect(() => {
        // History already loaded may have missed messages while the conversation was closed. With a
        // live socket the join catches up; without one the newest page is refreshed now, not on the
        // timer. The read follows the refresh.
        const cached = Boolean(queryClient.getQueryData(['messages', threadId]));
        catchUpAfterJoinRef.current = cached;
        if (!cached || !threadId) return;
        if (!socket?.connected)
            refreshNewestThreadPage(queryClient, threadId).catch(() => undefined);
        if (isThreadInView()) persistReadStatus();
    }, [persistReadStatus, queryClient, socket, threadId]);

    // Extract base metadata from the newest page
    const threadData = threadDataPages?.pages[0] as Thread | undefined;
    const recipients: Thread['recipients'] = threadData?.recipients || [];
    // Once every other member has left, the conversation can be read but not written to.
    const nobodyElseLeft =
        Boolean(threadId) &&
        recipients.length > 0 &&
        recipients.every((recipient) => Number(recipient.user_id) === CURRENT_USER_ID);

    // Flatten and sort messages chronologically
    const messages = useMemo<Message[]>(() => {
        if (!threadDataPages) return [];
        // Pages are appended in order of fetching. pages[0] = newest 20. pages[1] = older 20.
        // We reverse the pages so older pages render first, then flatten, then sort to be 100% sure.
        return threadDataPages.pages
            .slice()
            .reverse()
            .flatMap((page) => page.messages)
            .sort((left, right) => Number(left.id) - Number(right.id));
    }, [threadDataPages]);

    useEffect(() => {
        if (threadData?.id) {
            queryClient.invalidateQueries({ queryKey: ['threads'] });
            queryClient.invalidateQueries({ queryKey: ['inbox-info'] });
        }
    }, [threadData?.id, queryClient]);

    // Check for existing thread with these participants
    useEffect(() => {
        let obsolete = false;
        if (newToId && !threadId) {
            api.get<{ thread_id?: number }>(`iarf/v1/messages/thread-with/${newToId}`)
                .then((res) => {
                    if (
                        !obsolete &&
                        composerStore.getBusyScope() !== composerScope &&
                        res.data.thread_id &&
                        composerStore.adoptThread(composerScope, chatDraftScope(res.data.thread_id))
                    ) {
                        // Found existing! Switch context immediately
                        if (onThreadCreated) {
                            onThreadCreated(res.data.thread_id);
                        } else {
                            // Fallback navigation
                            navigate(`${ROOT}/messages?thread_id=${res.data.thread_id}`, {
                                replace: true,
                            });
                        }
                    }
                })
                .catch(() => {});
        }
        return () => {
            obsolete = true;
        };
    }, [newToId, threadId, onThreadCreated, navigate, composerStore, composerScope]);

    // Fetch Multiple Recipients (Draft Mode) Bulk Optimized
    const { data: draftRecipients } = useQuery<User[]>({
        queryKey: ['draft-recipients', newToId],
        queryFn: async () => {
            if (!newToId) return [];
            const ids = String(newToId).split(',').filter(Boolean);
            if (ids.length === 0) return [];

            // Bulk fetch using BP REST 'include' parameter to avoid N+1 requests
            const res = await api.get('buddypress/v1/members', {
                params: {
                    include: ids.join(','),
                    per_page: ids.length > 100 ? ids.length : 100,
                    // The default list leaves out people who have never been active.
                    type: 'alphabetical',
                },
            });

            // Ensure the array matches the order of selection or just returns the data
            return res.data;
        },
        enabled: !!newToId && !threadId,
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const otherNames = threadData
        ? recipients
              .filter((person) => Number(person.user_id) !== CURRENT_USER_ID)
              .map((person) => person.name)
        : (draftRecipients ?? []).map((person) => person.name);
    const conversationName =
        threadData?.subject || otherNames.join(', ') || __('Conversation', 'iarf-network');
    const messageCommands = useChatMessageCommands({
        store: composerStore,
        scope: composerScope,
        threadId,
        newToId,
        conversationName,
        onThreadCreated,
    });

    // WebSocket Listeners
    useLayoutEffect(() => {
        if (!socket || !threadId) return;
        const openThreadId: string | number = threadId;

        let active = true;
        let authorizationErrorShown = false;
        const showAuthorizationError = () => {
            if (authorizationErrorShown) return;
            authorizationErrorShown = true;
            toast.error(
                __('Realtime updates are unavailable for this conversation.', 'iarf-network'),
            );
        };
        const joinThread = () => {
            socket.emit('join_thread', threadId, ({ ok }: { ok?: boolean } = { ok: false }) => {
                if (!active || isChatThreadReadBlocked(queryClient, threadId)) return;
                if (ok) {
                    authorizationErrorShown = false;
                    setJoinedThread(openThreadId);
                    if (catchUpAfterJoinRef.current) {
                        catchUpAfterJoinRef.current = false;
                        refreshNewestThreadPage(queryClient, openThreadId).catch(() => undefined);
                    }
                    if (isThreadInView()) markAsRead();
                    return;
                }
                showAuthorizationError();
            });
        };

        const handleThreadAuthorizationError = ({
            threadId: rejectedThreadId,
        }: {
            threadId: number | string;
        }) => {
            if (!active || isChatThreadReadBlocked(queryClient, threadId)) return;
            if (Number(rejectedThreadId) !== Number(threadId)) return;
            queryClient.invalidateQueries({ queryKey: ['messages', threadId] });
            queryClient.invalidateQueries({ queryKey: ['threads'] });
            showAuthorizationError();
        };

        const handleNewMessage = (msg: Message) => {
            if (Number(msg.thread_id) !== Number(threadId)) return;

            if (msg.type === 'system') {
                refreshNewestThreadPage(queryClient, openThreadId).catch(() => undefined);
                queryClient.invalidateQueries({ queryKey: ['threads'] });
                return;
            }

            if (Number(msg.sender_id) === CURRENT_USER_ID) return;

            // 1. Optimistic UI Update
            queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) => {
                if (!old || !old.pages) return old;
                // Check if message already exists across all pages
                const exists = old.pages.some((p) => p.messages.find((m) => m.id === msg.id));
                if (exists) return old;

                const newPages = [...old.pages];
                if (newPages.length > 0) {
                    newPages[0] = {
                        ...newPages[0],
                        messages: [...newPages[0].messages, msg],
                    };
                }
                return { ...old, pages: newPages };
            });
            if (msg.has_attachment) {
                refreshNewestThreadPage(queryClient, openThreadId).catch(() => undefined);
            }
            // A reader who is not at the end keeps their place; the message is offered instead.
            if (scrolledUpRef.current) setUnseenWhileAway(true);

            // 2. Hybrid Read Receipt
            if (isThreadInView()) {
                markAsRead();
            }
        };

        const handleReadReceipt = ({ userId, time }: { userId: number | string; time: string }) => {
            // Immediate cache update for smooth UI using the InfiniteQuery 'pages' structure
            queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) => {
                if (!old || !old.pages || old.pages.length === 0) return old;

                const newPages = [...old.pages];

                // Recipients list is attached to the newest page (pages[0])
                const updatedRecipients = newPages[0].recipients.map((r) => {
                    if (r.user_id === Number(userId)) {
                        const dateObj = new Date(time);
                        return { ...r, last_read_at: dateObj.toISOString() };
                    }
                    return r;
                });

                newPages[0] = {
                    ...newPages[0],
                    recipients: updatedRecipients,
                };

                return { ...old, pages: newPages };
            });
        };

        const handleReadSync = ({ threadId: syncedThreadId }: { threadId: number | string }) => {
            if (Number(syncedThreadId) === Number(threadId)) {
                // Update local cache for current user's read status to break the refetch loop
                queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) => {
                    if (!old || !old.pages) return old;
                    const newPages = [...old.pages];
                    if (newPages.length > 0) {
                        const updatedRecipients = newPages[0].recipients.map((r) => {
                            if (r.user_id === CURRENT_USER_ID) {
                                return { ...r, last_read_at: new Date().toISOString() };
                            }
                            return r;
                        });
                        newPages[0] = { ...newPages[0], recipients: updatedRecipients };
                    }
                    return { ...old, pages: newPages };
                });
            } else {
                queryClient.invalidateQueries({ queryKey: ['threads'] });
                queryClient.invalidateQueries({ queryKey: ['inbox-info'] });
            }
        };

        const handleMessageDeleted = ({ messageId }: { messageId: number | string }) => {
            queryClient.setQueryData<ThreadPages>(['messages', threadId], (old) => {
                if (!old || !old.pages) return old;

                // Loop through all pages and filter out the deleted message
                const newPages = old.pages.map((page) => ({
                    ...page,
                    messages: page.messages.filter(
                        (message) => Number(message.id) !== Number(messageId),
                    ),
                }));

                return { ...old, pages: newPages };
            });

            // Refresh sidebar inbox
            queryClient.invalidateQueries({ queryKey: ['threads'] });
        };

        socket.on('new_message', handleNewMessage);
        socket.on('message_read', handleReadReceipt);
        socket.on('thread_read_sync', handleReadSync);
        socket.on('message_deleted', handleMessageDeleted);
        socket.on('thread_authorization_error', handleThreadAuthorizationError);
        const handleDisconnect = () => {
            setJoinedThread(null);
            catchUpAfterJoinRef.current = true;
        };
        socket.on('connect', joinThread);
        socket.on('disconnect', handleDisconnect);

        if (socket.connected) joinThread();

        return () => {
            active = false;
            socket.emit('leave_thread', threadId);
            socket.off('connect', joinThread);
            socket.off('disconnect', handleDisconnect);
            socket.off('new_message', handleNewMessage);
            socket.off('message_read', handleReadReceipt);
            socket.off('thread_read_sync', handleReadSync);
            socket.off('message_deleted', handleMessageDeleted);
            socket.off('thread_authorization_error', handleThreadAuthorizationError);

            cancelPersistReadStatus();
        };
    }, [cancelPersistReadStatus, markAsRead, queryClient, socket, threadId]);

    // Window Focus Logic
    useLayoutEffect(() => {
        const onFocus = () => {
            if (threadId && isThreadInView()) markAsRead();
        };
        window.addEventListener('focus', onFocus);
        document.addEventListener('visibilitychange', onFocus);
        return () => {
            window.removeEventListener('focus', onFocus);
            document.removeEventListener('visibilitychange', onFocus);
        };
    }, [markAsRead, threadId]);

    // Without a live connection, the newest page is refreshed every 15 seconds while the tab is
    // visible, and again when the tab or window comes back. Older pages are not loaded again.
    useLayoutEffect(() => {
        if (!threadId || joined) return;
        const openThreadId: string | number = threadId;
        const refresh = () => {
            if (document.visibilityState !== 'visible') return;
            refreshNewestThreadPage(queryClient, openThreadId).catch(() => undefined);
        };
        const timer = window.setInterval(refresh, 15000);
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('focus', refresh);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('focus', refresh);
        };
    }, [joined, queryClient, threadId]);

    // Determine "Read" vs "Sent" status
    const isNewConversation = !!newToId && !threadId;

    // --- SMART SCROLL & PAGINATION LOGIC ---
    const prevScrollHeightRef = useRef(0);
    const prevScrollTopRef = useRef(0);

    const handleScroll = async (e: React.UIEvent<HTMLDivElement>) => {
        const target = e.target as HTMLDivElement;
        const { scrollTop, scrollHeight, clientHeight } = target;

        // Check if user has scrolled up from the bottom
        const isAtBottom = Math.abs(scrollHeight - clientHeight - scrollTop) < 50;
        scrolledUpRef.current = !isAtBottom;
        setUserScrolledUp(!isAtBottom);
        if (isAtBottom) setUnseenWhileAway(false);

        // Trigger pagination when hitting the top
        if (scrollTop === 0 && hasNextPage && !isFetchingNextPage) {
            // Save scroll state before adding elements to the top of the DOM
            prevScrollHeightRef.current = scrollHeight;
            prevScrollTopRef.current = scrollTop;
            const older = await fetchNextPage();
            // An empty page adds no messages, so the layout effect does not run to clear the saved
            // height. Left set, it would move the reader at the next message that arrives.
            const fetched = older.data?.pages[older.data.pages.length - 1];
            if ((fetched?.messages?.length ?? 0) === 0) prevScrollHeightRef.current = 0;
        }
    };

    // The button takes the reader to the newest message. Clearing the flag runs the layout effect,
    // which scrolls to the end.
    const jumpToNewest = () => {
        scrolledUpRef.current = false;
        setUnseenWhileAway(false);
        setUserScrolledUp(false);
    };

    // The scroll state belongs to one conversation. The chat area stays mounted between conversations,
    // so a reader who had scrolled back in one would open the next above its newest message. The flags
    // are reset while the new conversation renders, so its first scroll already sees them cleared.
    const [scrollScope, setScrollScope] = useState(composerScope);
    if (scrollScope !== composerScope) {
        setScrollScope(composerScope);
        setUserScrolledUp(false);
        setUnseenWhileAway(false);
    }

    useLayoutEffect(() => {
        scrolledUpRef.current = false;
        prevScrollHeightRef.current = 0;
        prevScrollTopRef.current = 0;
    }, [composerScope]);

    // A change of conversation scrolls too, even when both hold the same number of messages.
    useLayoutEffect(() => {
        if (scrollContainerRef.current) {
            if (prevScrollHeightRef.current > 0) {
                // Restore scroll position after loading older messages
                const newScrollHeight = scrollContainerRef.current.scrollHeight;
                scrollContainerRef.current.scrollTop =
                    newScrollHeight - prevScrollHeightRef.current + prevScrollTopRef.current;
                prevScrollHeightRef.current = 0; // Reset
            } else if (!userScrolledUp) {
                // Auto-scroll to bottom on initial load or new message
                scrollContainerRef.current.scrollTop = scrollContainerRef.current.scrollHeight;
            }
        }
    }, [messages.length, isFullscreen, userScrolledUp, composerScope]);

    if (!threadId && !newToId) {
        return (
            <div className="chat-empty-state h-full flex flex-col items-center justify-center">
                <Icon name="comments" className="chat-empty-state-icon text-4xl mb-4" />
                <p>{__('Select a conversation', 'iarf-network')}</p>
            </div>
        );
    }

    const showLoading = isLoading && !messages.length;
    const yesterday = new Date(calendarDay);
    yesterday.setDate(yesterday.getDate() - 1);

    return (
        <div className="flex flex-col h-full bg-white relative">
            <div
                className={`min-h-[3.5rem] border-b border-gray-100 flex items-center px-4 bg-white shrink-0 z-10 shadow-sm py-2 ${isQuickMode ? 'quick-message-chat-header' : ''}`}
            >
                <ChatConversationHeader
                    key={composerScope}
                    scope={composerScope}
                    store={composerStore}
                    threadId={threadId}
                    newToId={newToId}
                    threadData={threadData}
                    draftRecipients={draftRecipients || []}
                    recipients={recipients}
                    onDraftChange={onDraftChange}
                    onThreadDeleted={onThreadDeleted}
                    onBack={onBack}
                    isQuickMode={isQuickMode}
                    cancelRead={cancelReadTransports}
                />
            </div>

            <div className="flex-1 min-h-0 relative bg-gray-50">
                <style>{`
            @supports not selector(::-webkit-scrollbar) {
                .modern-scrollbar {
                    scrollbar-width: thin;
                    scrollbar-color: #cbd5e1 transparent;
                }
            }
            .modern-scrollbar::-webkit-scrollbar-button {
                display: none;
            }
            .modern-scrollbar::-webkit-scrollbar {
                width: 6px;
                height: 6px;
            }
            .modern-scrollbar::-webkit-scrollbar-track {
                background: transparent;
            }
            .modern-scrollbar::-webkit-scrollbar-thumb {
                background-color: #cbd5e1;
                border-radius: 20px;
                border: 2px solid transparent;
                background-clip: content-box;
            }
            .modern-scrollbar::-webkit-scrollbar-thumb:hover {
                background-color: #94a3b8;
            }
        `}</style>
                <div
                    ref={scrollContainerRef}
                    onScroll={handleScroll}
                    className="absolute inset-0 overflow-y-auto overflow-x-hidden p-2 md:p-4 modern-scrollbar"
                >
                    {showLoading && (
                        <div className="flex justify-center py-10">
                            <div className="animate-spin rounded-full h-8 w-8 border-2 border-gray-200 border-t-blue-600"></div>
                        </div>
                    )}

                    {messagesQuery.isLoadingError && (
                        <LoadFailed
                            query={messagesQuery}
                            message={__('The messages could not be loaded.', 'iarf-network')}
                            refused={__(
                                'This conversation is not open to you, or it no longer exists.',
                                'iarf-network',
                            )}
                        />
                    )}

                    {isNewConversation && (
                        <div className="text-center py-10 opacity-70">
                            <p className="text-gray-500 text-sm">
                                {__('Start a new conversation', 'iarf-network')}
                            </p>
                        </div>
                    )}

                    <div className="flex flex-col space-y-2">
                        {!showLoading && (
                            <ChatMessageHistory
                                key={`history:${composerScope}`}
                                messages={messages}
                                recipients={recipients}
                                store={composerStore}
                                scope={composerScope}
                                threadId={threadId}
                                isQuickMode={isQuickMode}
                                calendarDay={calendarDay}
                                previousDay={yesterday.toDateString()}
                                onResend={messageCommands.resend}
                                onPutBack={messageCommands.putBack}
                                onDiscard={messageCommands.discard}
                            />
                        )}
                        <div ref={bottomSpacerRef} className="h-px" />
                    </div>
                </div>
                {userScrolledUp && unseenWhileAway && (
                    <button
                        type="button"
                        onClick={jumpToNewest}
                        className="absolute bottom-3 left-1/2 -translate-x-1/2 z-10 rounded-full bg-primary px-4 py-2 text-sm font-bold text-white shadow-md hover:opacity-90"
                    >
                        {__('New messages', 'iarf-network')}
                    </button>
                )}
            </div>

            {!isClosedToReader && nobodyElseLeft && (
                <div
                    role="status"
                    className="p-3 md:p-4 bg-white border-t border-gray-100 shrink-0 text-center text-sm text-gray-500"
                >
                    {__(
                        'Nobody else is left in this conversation. You can read it, but not reply.',
                        'iarf-network',
                    )}
                </div>
            )}
            {!isClosedToReader && !nobodyElseLeft && (
                <ChatComposer
                    key={composerScope}
                    scope={composerScope}
                    store={composerStore}
                    onSubmit={() => {
                        if (!composerStore.getBusyScope()) jumpToNewest();
                        messageCommands.submit();
                    }}
                />
            )}
        </div>
    );
};

export default ChatArea;
