import { confirmDialog, toast } from '@/shared/feedback';
import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Link, useOutletContext, useSearchParams } from 'react-router';
import { getSchedulerPolls, deleteSchedulerPoll } from '@/api';
import PollCreateModal from '@/features/polls/components/PollCreateModal';
import PollStatus from '@/features/polls/components/PollStatus';
import PollVote from '@/features/polls/components/PollVote';
import { pollsByState } from '@/features/polls/pollState';
import Icon, { type IconName } from '@/shared/components/Icon';
import { IconButton } from '@/shared/components/ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { SchedulerPoll } from '@/api';
import type { Group } from '@/types';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { getApiErrorMessage } from '@/shared/utils/errors';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';

interface GroupPollsOutletContext {
    group: Group;
    accessMode?: 'full_group' | 'topic_guest' | 'meeting_guest' | 'poll_guest' | 'none';
    sharedPollContext?: SchedulerPoll | null;
}

function PollAction({
    icon,
    label,
    poll,
    onClick,
}: {
    icon: IconName;
    label: string;
    poll: SchedulerPoll;
    onClick: () => void;
}) {
    return (
        <IconButton
            variant="ghost"
            icon={icon}
            title={label}
            aria-label={`${label}: ${poll.title}`}
            onClick={onClick}
        />
    );
}

export default function GroupPolls() {
    const { group, accessMode, sharedPollContext } = useOutletContext<GroupPollsOutletContext>();
    const isPollGuest = accessMode === 'poll_guest';
    const queryClient = useQueryClient();
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [isEditOpen, setIsEditOpen] = useState(false);
    const [editPoll, setEditPoll] = useState<SchedulerPoll | null>(null);
    const [searchParams, setSearchParams] = useSearchParams();
    const pollIdParam = searchParams.get('poll_id');
    const canManage = !!(group.user_status?.is_admin || group.user_status?.is_mod);

    const { data: polls, isLoading } = useQuery({
        queryKey: ['group-polls', group.id],
        queryFn: () => getSchedulerPolls(group.id),
        enabled: !isPollGuest,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const selectedPoll = isPollGuest
        ? sharedPollContext && String(sharedPollContext.poll_id) === String(pollIdParam)
            ? sharedPollContext
            : null
        : (polls?.find((poll) => String(poll.poll_id) === String(pollIdParam)) ?? null);

    const deletePollMutation = useMutation({
        mutationFn: (id: number) => deleteSchedulerPoll(id),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['group-polls', group.id] });
            if (selectedPoll) clearSelection();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to delete poll', 'iarf-network'))),
    });

    const clearSelection = () => {
        setSearchParams((params) => {
            const next = new URLSearchParams(params);
            next.delete('poll_id');
            return next;
        });
    };

    const pollSearch = (poll: SchedulerPoll) => {
        const next = new URLSearchParams(searchParams);
        next.set('poll_id', String(poll.poll_id));
        return next.toString();
    };

    const deletePoll = async (poll: SchedulerPoll) => {
        const confirmed = await confirmDialog({
            message: __('Delete this poll?', 'iarf-network'),
            confirmLabel: __('Delete poll', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) deletePollMutation.mutate(poll.poll_id);
    };

    const copyInternalLink = async (poll: SchedulerPoll) => {
        const url = `${window.location.origin}${ROOT}/groups/${group.slug}/polls?poll_id=${poll.poll_id}`;
        try {
            await navigator.clipboard.writeText(url);
            toast.success(__('App link copied!', 'iarf-network'));
        } catch {
            toast.error(__('The app link could not be copied.', 'iarf-network'));
        }
    };

    const getGuestLink = (poll: SchedulerPoll): string | null => {
        if (poll.guest_link) return poll.guest_link;
        if (poll.token && poll.slug)
            return `${window.location.origin}${ROOT}/poll/${poll.slug}/${poll.token}`;
        return null;
    };

    const copyGuestLink = async (poll: SchedulerPoll) => {
        const url = getGuestLink(poll);
        if (url) {
            try {
                await navigator.clipboard.writeText(url);
                toast.success(__('Guest link copied!', 'iarf-network'));
            } catch {
                toast.error(__('The guest link could not be copied.', 'iarf-network'));
            }
        }
    };

    const handleCloseCreate = () => setIsCreateOpen(false);

    // The dialogs belong to the page, not to the list, so Edit works from a poll's own address too.
    const dialogs = (
        <>
            {isCreateOpen && <PollCreateModal groupId={group.id} onClose={handleCloseCreate} />}
            {isEditOpen && editPoll && (
                <PollCreateModal
                    groupId={group.id}
                    poll={editPoll}
                    onClose={() => {
                        setIsEditOpen(false);
                        setEditPoll(null);
                    }}
                />
            )}
        </>
    );

    if (selectedPoll) {
        return (
            <div className="animate-fade-in">
                {!isPollGuest && (
                    <button
                        type="button"
                        onClick={clearSelection}
                        className="mb-4 text-sm font-bold text-gray-500 hover:text-primary flex items-center gap-2"
                    >
                        <Icon name="arrow-left" /> {__('Back to Polls', 'iarf-network')}
                    </button>
                )}

                <div className="flex items-center justify-between gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 mb-4">
                    <span className="min-w-0 flex-1 font-bold text-gray-700">
                        {selectedPoll.title}
                    </span>
                    <div className="flex flex-none gap-1.5 sm:gap-2">
                        {canManage && (
                            <button
                                type="button"
                                onClick={() => {
                                    setEditPoll(selectedPoll);
                                    setIsEditOpen(true);
                                }}
                                className="flex h-9 w-9 items-center justify-center rounded-lg border border-gray-300 bg-white text-xs font-medium text-amber-600 hover:bg-amber-50 sm:h-auto sm:w-auto sm:px-3 sm:py-1.5"
                                aria-label={__('Edit poll', 'iarf-network')}
                                title={__('Edit poll', 'iarf-network')}
                            >
                                <Icon name="pen-to-square" />{' '}
                                <span className="sr-only sm:not-sr-only">
                                    {__('Edit', 'iarf-network')}
                                </span>
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => void copyInternalLink(selectedPoll)}
                            className="flex h-9 w-9 items-center justify-center rounded-lg border border-gray-300 bg-white text-xs text-blue-600 hover:bg-blue-50 sm:h-auto sm:w-auto sm:px-3 sm:py-1.5"
                            aria-label={__('Copy app link', 'iarf-network')}
                            title={__('Copy app link', 'iarf-network')}
                        >
                            <Icon name="link" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('App Link', 'iarf-network')}
                            </span>
                        </button>
                        {selectedPoll.token && (
                            <button
                                type="button"
                                onClick={() => void copyGuestLink(selectedPoll)}
                                className="flex h-9 w-9 items-center justify-center rounded-lg border border-gray-300 bg-white text-xs text-green-600 hover:bg-green-50 sm:h-auto sm:w-auto sm:px-3 sm:py-1.5"
                                aria-label={__('Copy guest link', 'iarf-network')}
                                title={__('Copy guest link', 'iarf-network')}
                            >
                                <Icon name="globe" />{' '}
                                <span className="sr-only sm:not-sr-only">
                                    {__('Guest Link', 'iarf-network')}
                                </span>
                            </button>
                        )}
                    </div>
                </div>

                <PollVote
                    pollId={selectedPoll.poll_id}
                    onVoteSuccess={() => {}}
                    canAdmin={canManage}
                />
                {dialogs}
            </div>
        );
    }

    if (isLoading)
        return (
            <div className="p-8 text-center text-muted">
                {__('Loading polls...', 'iarf-network')}
            </div>
        );

    return (
        <div className="animate-fade-in">
            <div className="flex justify-between items-center mb-6">
                <h2 className="text-2xl font-heading font-bold text-primary">
                    {_x('Polls', 'scheduling poll', 'iarf-network')}
                </h2>
                <button
                    type="button"
                    onClick={() => setIsCreateOpen(true)}
                    className="bg-primary text-white px-4 py-2 rounded-lg font-bold shadow-sm hover:opacity-90 transition-colors flex items-center gap-2"
                >
                    <Icon name="plus" /> {_x('Create Poll', 'scheduling poll', 'iarf-network')}
                </button>
            </div>

            {polls?.length === 0 && (
                <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                    <Icon name="square-poll-vertical" className="text-4xl text-gray-300 mb-3" />
                    <p className="text-gray-500 font-medium">
                        {__('No polls created yet.', 'iarf-network')}
                    </p>
                    <button
                        type="button"
                        onClick={() => setIsCreateOpen(true)}
                        className="text-primary font-bold text-sm mt-2 hover:underline"
                    >
                        {__('Start a poll', 'iarf-network')}
                    </button>
                </div>
            )}

            <ul className="space-y-3">
                {pollsByState(polls || []).map((poll) => (
                    <li
                        key={poll.poll_id}
                        className="group relative flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-4 transition-shadow hover:shadow-md sm:flex-row sm:items-center sm:justify-between sm:p-5"
                    >
                        <div className="min-w-0">
                            <h3 className="text-lg font-bold text-gray-800 group-hover:text-primary">
                                {/* The whole card opens the poll; the buttons lie above it. */}
                                <Link
                                    to={{ search: pollSearch(poll) }}
                                    className="text-inherit no-underline after:absolute after:inset-0 after:rounded-xl"
                                >
                                    {poll.title}
                                </Link>
                            </h3>
                            {poll.description && (
                                <p className="mt-1 line-clamp-2 text-sm text-gray-600">
                                    {poll.description}
                                </p>
                            )}
                            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-gray-500">
                                <PollStatus poll={poll} />
                                <span>
                                    {sprintf(
                                        /* translators: %d: number of members who answered the poll. */
                                        _n(
                                            '%d answer',
                                            '%d answers',
                                            poll.response_count || 0,
                                            'iarf-network',
                                        ),
                                        poll.response_count || 0,
                                    )}
                                </span>
                                {poll.created_at && (
                                    <span>
                                        {sprintf(
                                            /* translators: %s: date the poll was created. */
                                            __('Created %s', 'iarf-network'),
                                            new Date(poll.created_at).toLocaleDateString(
                                                displayLocale(),
                                            ),
                                        )}
                                    </span>
                                )}
                            </div>
                        </div>
                        <div className="relative z-10 flex flex-none gap-1 self-end sm:self-center">
                            <PollAction
                                icon="link"
                                label={__('Copy App Link', 'iarf-network')}
                                poll={poll}
                                onClick={() => void copyInternalLink(poll)}
                            />
                            {poll.token && (
                                <PollAction
                                    icon="globe"
                                    label={__('Copy Guest Link', 'iarf-network')}
                                    poll={poll}
                                    onClick={() => void copyGuestLink(poll)}
                                />
                            )}
                            {canManage && (
                                <PollAction
                                    icon="pen-to-square"
                                    label={_x('Edit Poll', 'scheduling poll', 'iarf-network')}
                                    poll={poll}
                                    onClick={() => {
                                        setEditPoll(poll);
                                        setIsEditOpen(true);
                                    }}
                                />
                            )}
                            {canManage && !poll.meeting_id && (
                                <PollAction
                                    icon="trash"
                                    label={_x('Delete Poll', 'scheduling poll', 'iarf-network')}
                                    poll={poll}
                                    onClick={() => void deletePoll(poll)}
                                />
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            {dialogs}
        </div>
    );
}
