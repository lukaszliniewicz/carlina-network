import React from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getSharedGroupTopicThread, revokeTopicGuest, type TopicGuest } from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import { formatDateTime } from '@/shared/i18n';
import { NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { parseUtcDate } from '@/shared/utils/calendarDates';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { topicGuestsQueryKey } from '../utils/guestAccessQuestion.ts';

interface TopicGuestPanelProps {
    groupId: number;
    topic: string;
}

/** The date a guest got access, in the site's own format. The stored time is UTC. */
const sinceLabel = (stored: string): string => {
    const date = parseUtcDate(stored);
    return date ? formatDateTime(date, { dateStyle: 'medium' }) : '';
};

/**
 * Who has guest access to a discussion, with the date each got it, for the group's managers. Members and
 * guests never receive the list, so the panel stays hidden for them.
 */
export default function TopicGuestPanel({ groupId, topic }: TopicGuestPanelProps) {
    const queryClient = useQueryClient();
    const queryKey = topicGuestsQueryKey(groupId, topic);

    // A failed background reload keeps the list already shown.
    const { data: guests = [] } = useQuery({
        queryKey,
        queryFn: async (): Promise<TopicGuest[]> =>
            (await getSharedGroupTopicThread(groupId, topic)).guests ?? [],
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
    });

    const removeGuest = useMutation({
        mutationFn: (guest: TopicGuest) => revokeTopicGuest(groupId, topic, guest.user_id),
        onSuccess: () => queryClient.invalidateQueries({ queryKey }),
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to remove guest', 'iarf-network'))),
    });

    if (guests.length === 0) return null;

    const handleRemove = async (guest: TopicGuest) => {
        const confirmed = await confirmDialog({
            message: sprintf(
                __(
                    '%s will no longer be able to read or reply in this discussion.',
                    'iarf-network',
                ),
                guest.display_name,
            ),
            confirmLabel: __('Remove', 'iarf-network'),
        });
        if (confirmed) removeGuest.mutate(guest);
    };

    return (
        <section className="mb-4 lg:mb-6 p-4 bg-[var(--iarf-appearance-surface)] border border-[var(--iarf-appearance-border)] rounded-xl">
            <h3 className="text-sm font-bold text-[var(--iarf-appearance-text)] mb-2">
                {__('Guests', 'iarf-network')}
            </h3>
            <ul className="m-0 p-0 list-none space-y-2">
                {guests.map((guest) => (
                    <li
                        key={guest.user_id}
                        className="flex items-center justify-between gap-3 text-sm"
                    >
                        <span className="min-w-0 truncate text-[var(--iarf-appearance-text)]">
                            {guest.display_name}
                            <span className="ml-2 text-xs text-[var(--iarf-appearance-muted)]">
                                {sinceLabel(guest.since)}
                            </span>
                        </span>
                        <button
                            type="button"
                            onClick={() => void handleRemove(guest)}
                            disabled={removeGuest.isPending}
                            className="flex-shrink-0 text-xs font-bold text-[var(--iarf-appearance-muted)] hover:text-red-600 disabled:opacity-50"
                        >
                            {__('Remove', 'iarf-network')}
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}
