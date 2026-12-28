import React, { useEffect, useMemo, useState, useCallback } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { useSearchParams, useNavigate, useLocation } from 'react-router';
import api from '@/api';
import ThreadItem from '@/features/messaging/components/ThreadItem';
import ChatArea from '@/features/messaging/components/ChatArea';
import UserSearchModal from '@/shared/members/UserSearchModal';
import { MessagesLoadingShell, RouteLoading } from '@/shared/components/RouteLoading';
import { HeaderRow, Heading, IconButton, TextField } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { Thread } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { pollingInterval, useSocketConnected } from '@/shared/realtime/socketPolling';

const settings = window.IARF_Settings || { user_id: 0 };
const ROOT = settings.app_root || '/network';

const VIEWPORT_FIT_CLASS = 'iarf-messages-fit';
/** The server answers the inbox fifty conversations at a time, newest first. */
const INBOX_PAGE_SIZE = 50;
const SEARCH_PAUSE_MS = 300;
const NO_THREADS: Thread[] = [];

/** Older conversations already asked for, with the search term they were asked under. */
interface OlderPages {
    term: string;
    threads: Thread[];
    done: boolean;
}

/**
 * On wider screens the inbox fills exactly the viewport below the site header, and the
 * page itself stops scrolling, so the conversation header and the composer stay in view
 * and the site footer never slides under the conversation. The header height differs
 * (admin bar, theme variants), so the frame's own top is measured instead of assumed.
 */
function useDesktopViewportFit() {
    return useCallback((frame: HTMLDivElement | null) => {
        if (!frame) return;
        const desktop = window.matchMedia('(min-width: 768px)');
        const root = document.documentElement;
        const fit = () => {
            if (!desktop.matches) {
                root.classList.remove(VIEWPORT_FIT_CLASS);
                return;
            }
            root.classList.add(VIEWPORT_FIT_CLASS);
            const top = frame.getBoundingClientRect().top + window.scrollY;
            frame.style.setProperty('--iarf-messages-top', `${Math.max(0, Math.round(top))}px`);
        };
        window.scrollTo(0, 0);
        fit();
        window.addEventListener('resize', fit);
        desktop.addEventListener('change', fit);
        return () => {
            window.removeEventListener('resize', fit);
            desktop.removeEventListener('change', fit);
            root.classList.remove(VIEWPORT_FIT_CLASS);
        };
    }, []);
}

// --- MAIN PAGE COMPONENT ---
export default function Messages() {
    const navigate = useNavigate();
    const location = useLocation();
    const [searchParams] = useSearchParams();
    const threadId = searchParams.get('thread_id');
    const newToId = searchParams.get('new_to');
    const showChat = !!(threadId || newToId);
    const [threadSearch, setThreadSearch] = useState('');
    const fitFrame = useDesktopViewportFit();

    const connected = useSocketConnected();
    const threadsQuery = useQuery({
        queryKey: ['threads'],
        queryFn: () => api.get<Thread[]>('iarf/v1/messages/all').then((res) => res.data),
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        refetchInterval: pollingInterval(connected, 30000),
    });

    const { data: threads, isLoading } = threadsQuery;

    // Search goes to the server once typing pauses. Each term keeps its own first page.
    const [searchTerm, setSearchTerm] = useState('');
    useEffect(() => {
        const pause = window.setTimeout(() => setSearchTerm(threadSearch.trim()), SEARCH_PAUSE_MS);
        return () => window.clearTimeout(pause);
    }, [threadSearch]);
    const searchQuery = useQuery({
        queryKey: ['threads', 'search', searchTerm],
        queryFn: () =>
            api
                .get<Thread[]>('iarf/v1/messages/all', { params: { search: searchTerm } })
                .then((res) => res.data),
        enabled: searchTerm !== '',
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // Conversations older than the first page are added as the member asks for them. They belong
    // to the search term they were asked for, so a new term starts again from its first page.
    const [olderPages, setOlderPages] = useState<OlderPages>({
        term: '',
        threads: [],
        done: false,
    });
    const olderLoaded = olderPages.term === searchTerm;
    const older = olderLoaded ? olderPages.threads : NO_THREADS;
    const olderDone = olderLoaded && olderPages.done;
    const [loadingOlder, setLoadingOlder] = useState(false);
    const firstPage = searchTerm ? searchQuery.data : threads;
    const listed = useMemo(() => {
        const seen = new Set<number>();
        return [...(firstPage ?? []), ...older].filter((thread) => {
            if (seen.has(thread.id)) return false;
            seen.add(thread.id);
            return true;
        });
    }, [firstPage, older]);
    const canShowOlder = !olderDone && (firstPage?.length ?? 0) >= INBOX_PAGE_SIZE;

    const loadOlder = async () => {
        const last = listed[listed.length - 1];
        if (!last?.updated_at || loadingOlder) return;
        setLoadingOlder(true);
        const term = searchTerm;
        try {
            const { data } = await api.get<Thread[]>('iarf/v1/messages/all', {
                params: { before: `${last.updated_at}|${last.id}`, search: term },
            });
            setOlderPages((previous) => {
                const listedSoFar = previous.term === term ? previous.threads : [];
                return {
                    term,
                    threads: listedSoFar.concat(data),
                    done: data.length < INBOX_PAGE_SIZE,
                };
            });
        } catch (error) {
            toast.error(
                getApiErrorMessage(error, __('Could not load older conversations', 'iarf-network')),
            );
        } finally {
            setLoadingOlder(false);
        }
    };

    const [isSearchOpen, setIsSearchOpen] = useState(false);

    // The draft in the composer lives in the chat store, so refetching keeps it, where a reload would not.
    const queryClient = useQueryClient();
    const refreshInbox = () => {
        void queryClient.invalidateQueries({ queryKey: ['threads'] });
        void queryClient.invalidateQueries({ queryKey: ['messages'] });
    };

    const handleBack = () => {
        if (location.state?.fromList && window.history.length > 1) {
            navigate(-1);
        } else {
            navigate(`${ROOT}/messages`, { replace: true });
        }
    };

    const handleUserSelect = (userId: string) => {
        // If drafting a new message, append user. Otherwise start fresh.
        if (newToId) {
            const currentIds = newToId.split(',');
            if (!currentIds.includes(String(userId))) {
                navigate(`${ROOT}/messages?new_to=${currentIds.join(',')},${userId}`);
            }
        } else {
            navigate(`${ROOT}/messages?new_to=${userId}`);
        }
        setIsSearchOpen(false);
    };

    const handleThreadCreated = useCallback(
        (newId: number) => {
            navigate(`${ROOT}/messages?thread_id=${newId}`, { replace: true });
        },
        [navigate],
    );

    // The suspense fallback uses this identical shell, so the first response
    // does not collapse from a route skeleton into a different inbox loader.
    if (isLoading && !threads) {
        return (
            <MessagesLoadingShell>
                <RouteLoading
                    label={__('Loading messages...', 'iarf-network')}
                    variant="messages"
                    compact
                    suppressRecent={false}
                />
            </MessagesLoadingShell>
        );
    }

    return (
        <>
            {/*
          LAYOUT:
          1. Mobile: fixed inset-0 ensures full viewport coverage.
          2. Desktop (md): the frame fills the viewport below its measured top, leaving
             a 1rem gutter under it (see useDesktopViewportFit).
      */}
            <div
                ref={fitFrame}
                className="fixed inset-0 z-[10020] h-[100dvh] pt-[env(safe-area-inset-top)] md:relative md:z-auto md:inset-auto md:h-[calc(100dvh-var(--iarf-messages-top,152px)-1rem)] md:pt-0 w-full md:max-w-[1400px] md:mx-auto md:my-4 md:px-4 md:border md:border-gray-200 md:rounded-xl bg-white overflow-hidden md:shadow-sm flex"
            >
                {/* Sidebar */}
                <div
                    className={`w-full md:w-80 border-r border-gray-100 flex flex-col bg-white shrink-0 h-full ${showChat ? 'hidden md:flex' : 'flex'}`}
                >
                    <HeaderRow
                        size="sm"
                        className="message-sidebar-header"
                        titleClassName="message-sidebar-title-group"
                        actionsClassName="message-sidebar-actions"
                        actions={
                            <>
                                <IconButton
                                    type="button"
                                    onClick={refreshInbox}
                                    className="message-sidebar-icon-button"
                                    variant="ghost"
                                    size="xs"
                                    icon="sync-alt"
                                    iconClassName="h-3.5 w-3.5"
                                    aria-label={__('Refresh', 'iarf-network')}
                                    title={__('Refresh', 'iarf-network')}
                                />
                                <IconButton
                                    type="button"
                                    onClick={() => setIsSearchOpen(true)}
                                    className="message-sidebar-icon-button message-sidebar-icon-button--primary"
                                    variant="primary"
                                    size="xs"
                                    icon="plus"
                                    iconClassName="h-3.5 w-3.5"
                                    aria-label={__('New Message', 'iarf-network')}
                                    title={__('New Message', 'iarf-network')}
                                />
                            </>
                        }
                    >
                        <IconButton
                            type="button"
                            onClick={() =>
                                window.history.length > 1
                                    ? navigate(-1)
                                    : navigate(`${ROOT}/activity`)
                            }
                            className="message-sidebar-icon-button md:hidden -ml-2"
                            variant="ghost"
                            size="xs"
                            icon="arrow-left"
                            iconClassName="h-4 w-4"
                            aria-label={__('Back', 'iarf-network')}
                        />
                        <Heading as="h3" size="widget" className="message-list-title">
                            {__('Inbox', 'iarf-network')}
                        </Heading>
                    </HeaderRow>

                    <div className="message-search-shell">
                        <TextField
                            icon="search"
                            placeholder={__('Search messages...', 'iarf-network')}
                            shellClassName="message-search-field"
                            className="message-search-input"
                            value={threadSearch}
                            onChange={(e) => setThreadSearch(e.target.value)}
                        />
                    </div>

                    <div className="message-sidebar-scrollbar hover-scrollbar overflow-y-auto flex-1 bg-gray-50">
                        {threadsQuery.isLoadingError && <LoadFailed query={threadsQuery} />}
                        {searchTerm && searchQuery.isLoadingError && (
                            <LoadFailed query={searchQuery} />
                        )}
                        {!isLoading &&
                            !(searchTerm && searchQuery.isPending) &&
                            listed.length === 0 && (
                                <div className="p-10 text-center text-gray-500">
                                    {searchTerm
                                        ? __('No conversations match.', 'iarf-network')
                                        : __('No conversations yet.', 'iarf-network')}
                                </div>
                            )}
                        {listed.map((thread) => (
                            <ThreadItem
                                key={thread.id}
                                thread={thread}
                                isActive={String(threadId) === String(thread.id)}
                                onClick={() =>
                                    navigate(`${ROOT}/messages?thread_id=${thread.id}`, {
                                        state: { fromList: true },
                                    })
                                }
                            />
                        ))}
                        {canShowOlder && (
                            <button
                                type="button"
                                onClick={() => void loadOlder()}
                                disabled={loadingOlder}
                                className="w-full p-3 text-sm font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                            >
                                {loadingOlder
                                    ? __('Loading...', 'iarf-network')
                                    : __('Show older conversations', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>

                {/* Chat Area Container - Added min-w-0 to prevent flex item from growing beyond container */}
                <div
                    className={`flex-1 h-full bg-white relative min-w-0 ${!showChat ? 'hidden md:block' : 'block'}`}
                >
                    <ChatArea
                        threadId={threadId}
                        newToId={newToId}
                        onThreadCreated={handleThreadCreated}
                        onThreadDeleted={() => navigate(`${ROOT}/messages`)}
                        onBack={handleBack}
                    />
                </div>
            </div>

            {isSearchOpen && (
                <UserSearchModal
                    onClose={() => setIsSearchOpen(false)}
                    onUserSelected={handleUserSelect}
                />
            )}
        </>
    );
}
