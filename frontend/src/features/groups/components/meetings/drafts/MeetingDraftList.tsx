import { useEffect, useState } from 'react';
import { isAxiosError } from 'axios';
import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query';
import {
    deleteMeetingDraft,
    listMeetingDrafts,
    type MeetingDraftSummary,
} from '@/api/meetingDrafts';
import { confirmDialog } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { formatDisplayDate } from '@/shared/utils/displayDate';
import { getApiErrorMessage } from '@/shared/utils/errors';

export function MeetingDraftList({
    groupId,
    refresh,
    onOpen,
}: {
    groupId: number;
    refresh: number;
    onOpen: (draftId: number) => void;
}) {
    const queryClient = useQueryClient();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [accessLost, setAccessLost] = useState(false);
    const queryKey = ['private-meeting-drafts', window.IARF_Settings?.user_id, groupId, refresh];
    const query = useInfiniteQuery({
        queryKey,
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => listMeetingDrafts(groupId, pageParam, signal),
        getNextPageParam: (page) => (page.has_more ? page.page + 1 : undefined),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        enabled: !accessLost,
        meta: { private: true },
    });
    useEffect(() => {
        const clearPrivateState = () => {
            setAccessLost(true);
            const filter = { queryKey: ['private-meeting-drafts'] };
            void queryClient.cancelQueries(filter);
            queryClient.removeQueries(filter);
        };
        if (isAxiosError(query.error) && [401, 403].includes(query.error.response?.status || 0))
            clearPrivateState();
        const clear = (event: Event) => {
            if ((event as CustomEvent<{ kind: string }>).detail?.kind === 'session')
                clearPrivateState();
        };
        window.addEventListener('iarf-api-failure', clear);
        return () => window.removeEventListener('iarf-api-failure', clear);
    }, [query.error, queryClient, groupId]);
    // What was read stays on the page when a later page or a refresh fails.
    const items = accessLost ? [] : query.data?.pages.flatMap((page) => page.items) || [];
    const remove = async (item: MeetingDraftSummary) => {
        if (
            !(await confirmDialog({
                title: __('Discard saved draft?', 'iarf-network'),
                message: __(
                    'This removes the saved meeting draft. Linked documents are kept.',
                    'iarf-network',
                ),
                confirmLabel: __('Discard draft', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        setBusy(true);
        setError('');
        try {
            await deleteMeetingDraft(groupId, item.id, item.revision);
            await queryClient.invalidateQueries({ queryKey });
        } catch (cause) {
            setError(getApiErrorMessage(cause, __('Could not discard the draft.', 'iarf-network')));
        } finally {
            setBusy(false);
        }
    };
    if (accessLost)
        return (
            <p role="status">
                {__('You no longer have access to meeting drafts.', 'iarf-network')}
            </p>
        );
    return (
        <section
            className="rounded-xl border border-border bg-white p-5 space-y-3"
            aria-labelledby="meeting-drafts-heading"
        >
            <div>
                <h3 id="meeting-drafts-heading" className="font-bold text-primary">
                    {__('Draft meetings', 'iarf-network')}
                </h3>
                <p className="text-sm text-gray-500">
                    {__(
                        'Shared with group admins and moderators. Saving a draft sends no invitations.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {(error || query.error) && (
                <p role="alert" className="text-sm text-red-700">
                    {error ||
                        getApiErrorMessage(
                            query.error,
                            __('Could not load meeting drafts.', 'iarf-network'),
                        )}{' '}
                    <button
                        type="button"
                        onClick={() => void query.refetch()}
                        className="underline"
                    >
                        {__('Retry', 'iarf-network')}
                    </button>
                </p>
            )}
            {!items.length && (query.isPending || query.isSuccess) && (
                <p className="text-sm text-gray-500" role="status">
                    {query.isPending
                        ? __('Loading drafts…', 'iarf-network')
                        : __('No saved drafts yet.', 'iarf-network')}
                </p>
            )}
            <ul className="divide-y divide-border">
                {items.map((item) => (
                    <li key={item.id} className="flex items-center gap-3 py-3">
                        <button
                            type="button"
                            onClick={() => onOpen(item.id)}
                            className="min-w-0 flex-1 text-left"
                        >
                            <span className="block font-bold text-gray-800 break-words">
                                {item.title || __('Untitled meeting', 'iarf-network')}
                            </span>
                            <span className="text-xs text-gray-500">
                                {item.stopped ? (
                                    <span className="font-bold text-red-700">
                                        {__(
                                            'Publishing stopped: open it to see why',
                                            'iarf-network',
                                        )}
                                    </span>
                                ) : (
                                    item.state === 'publishing' && __('Publishing', 'iarf-network')
                                )}
                                {item.state === 'publishing' && ' · '}
                                {item.schedule_mode === 'undecided'
                                    ? __('Date undecided', 'iarf-network')
                                    : item.schedule_mode === 'poll'
                                      ? __('Scheduling poll', 'iarf-network')
                                      : (formatDisplayDate(item.start_at, item.timezone)?.full ??
                                        __('Date selected', 'iarf-network'))}{' '}
                                {'· '}
                                {sprintf(
                                    /* translators: %s: formatted date and time of the last save. */
                                    __('Updated %s', 'iarf-network'),
                                    new Date(item.updated_at).toLocaleString(displayLocale()),
                                )}
                            </span>
                        </button>
                        {item.state === 'draft' && (
                            <button
                                type="button"
                                disabled={busy || query.isFetching}
                                onClick={() => void remove(item)}
                                className="p-2 text-xs font-bold text-gray-500 hover:text-red-700"
                            >
                                {__('Discard', 'iarf-network')}
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {query.hasNextPage && (
                <button
                    type="button"
                    disabled={busy || query.isFetching}
                    onClick={() => void query.fetchNextPage()}
                    className="text-sm font-bold text-primary"
                >
                    {query.isFetching
                        ? __('Loading…', 'iarf-network')
                        : __('Load more drafts', 'iarf-network')}
                </button>
            )}
        </section>
    );
}
