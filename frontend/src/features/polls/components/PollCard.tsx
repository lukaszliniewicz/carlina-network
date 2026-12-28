import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatPercent } from '@/shared/i18n/locale';
import { toast } from '@/shared/feedback';
import React, { useId, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getActivityPoll, voteActivityPoll } from '@/api';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';

interface PollCardProps {
    pollId: number;
    link?: string;
    /** No voting, for a course reader who may not take part. */
    readOnly?: boolean;
}

export default function PollCard({ pollId, link, readOnly = false }: PollCardProps) {
    const queryClient = useQueryClient();
    const [selected, setSelected] = useState<number[]>([]);
    const [updateMode, setUpdateMode] = useState(false);
    const pollGroupId = useId();

    const { data: poll, isLoading } = useQuery({
        queryKey: ['activity-poll', pollId],
        queryFn: () => getActivityPoll(pollId),
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const voteMutation = useMutation({
        mutationFn: () => voteActivityPoll(pollId, selected),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['activity-poll', pollId] });
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Vote failed', 'iarf-network'))),
    });

    const handleSelect = (optId: number) => {
        if (!poll) return;
        if (poll.is_multiple) {
            if (selected.includes(optId)) {
                setSelected(selected.filter((id) => id !== optId));
            } else {
                const max = poll.max_choices || 0;
                if (max > 0 && selected.length >= max) return; // cap reached
                setSelected([...selected, optId]);
            }
        } else {
            setSelected([optId]);
        }
    };

    if (isLoading)
        return (
            <div className="p-4 text-gray-500 text-xs">{__('Loading poll...', 'iarf-network')}</div>
        );
    if (!poll) return null;

    const selectionCount = poll.selection_count ?? poll.total_votes ?? 0;
    const respondentCount = poll.respondent_count ?? selectionCount;
    const maxChoices = poll.max_choices || 0;

    // Anonymous ballots are intentionally final: the backend does not retain
    // the identity-to-choice link required to reconstruct and edit one.
    const canUpdateVote =
        !readOnly && !poll.is_anonymous && poll.has_voted && poll.allow_vote_change;
    const showVoting = !readOnly && (!poll.has_voted || canUpdateVote);
    const showResults = poll.has_voted && !updateMode;

    return (
        <div className="bg-gray-50 border border-gray-200 rounded-lg overflow-hidden mt-3 mb-2">
            <div className="p-4 border-b border-gray-200 bg-white">
                <h4 className="font-bold text-gray-900 text-lg mb-1">{poll.question}</h4>
                <div className="flex gap-2 text-[11px] uppercase font-bold text-gray-500">
                    {poll.is_anonymous && (
                        <span className="inline-flex items-center gap-1 text-orange-500">
                            <Icon name="user-secret" /> {__('Anonymous', 'iarf-network')}
                        </span>
                    )}
                    {poll.is_multiple && (
                        <span className="inline-flex items-center gap-1">
                            <Icon name="check-double" /> {__('Multiple Choice', 'iarf-network')}
                            {maxChoices > 0 && (
                                <span className="normal-case font-normal text-gray-500 ml-1">
                                    {sprintf(
                                        /* translators: %d: maximum number of choices a member may select. */
                                        __('(up to %d)', 'iarf-network'),
                                        maxChoices,
                                    )}
                                </span>
                            )}
                        </span>
                    )}
                    {!poll.is_anonymous && poll.allow_vote_change && (
                        <span className="inline-flex items-center gap-1 text-blue-400">
                            <Icon name="pen-to-square" /> {__('Editable', 'iarf-network')}
                        </span>
                    )}
                    <span>
                        {sprintf(
                            /* translators: %d: number of members who answered the poll. */
                            _n('%d Respondent', '%d Respondents', respondentCount, 'iarf-network'),
                            respondentCount,
                        )}
                    </span>
                    {poll.is_multiple && (
                        <span>
                            {sprintf(
                                /* translators: %d: number of selections cast across all responses. */
                                _n('%d Selection', '%d Selections', selectionCount, 'iarf-network'),
                                selectionCount,
                            )}
                        </span>
                    )}
                </div>
                {link && (
                    <button
                        onClick={(e) => {
                            e.stopPropagation();
                            navigator.clipboard
                                .writeText(link)
                                .then(() => toast.success(__('Poll link copied!', 'iarf-network')));
                        }}
                        className="text-gray-500 hover:text-primary transition-colors ml-auto"
                        title={__('Copy Poll Link', 'iarf-network')}
                    >
                        <Icon name="link" className="text-xs" />
                    </button>
                )}
            </div>

            <fieldset
                disabled={!showVoting || showResults}
                className="m-0 min-w-0 border-0 p-4 space-y-3"
            >
                <legend className="sr-only">{poll.question}</legend>
                {poll.options.map((opt) => {
                    const isSelected = selected.includes(opt.id);
                    const isVoted = poll.user_selection?.includes(opt.id);
                    const percentage =
                        respondentCount > 0
                            ? Math.round((opt.vote_count / respondentCount) * 100)
                            : 0;

                    // Disable unselected options if max cap reached
                    const capReached =
                        poll.is_multiple &&
                        maxChoices > 0 &&
                        selected.length >= maxChoices &&
                        !isSelected;
                    const isClickable = showVoting && !showResults && !capReached;

                    return (
                        <label
                            key={opt.id}
                            className={`relative block border rounded-lg p-3 transition-all ${
                                showResults
                                    ? 'border-transparent bg-gray-100 cursor-default'
                                    : capReached
                                      ? 'border-gray-100 bg-white opacity-50 cursor-not-allowed'
                                      : isSelected
                                        ? 'border-primary bg-blue-50 ring-1 ring-primary cursor-pointer'
                                        : 'border-gray-200 bg-white hover:border-blue-300 cursor-pointer'
                            }`}
                        >
                            {/* Progress Bar Background */}
                            {showResults && (
                                <div
                                    className="absolute left-0 top-0 bottom-0 bg-blue-100 rounded-lg transition-all duration-500"
                                    style={{ width: `${percentage}%`, opacity: 0.5 }}
                                />
                            )}

                            <div className="relative flex justify-between items-center z-10">
                                <div className="flex items-center gap-3">
                                    <input
                                        type={poll.is_multiple ? 'checkbox' : 'radio'}
                                        name={pollGroupId}
                                        value={opt.id}
                                        checked={showResults ? Boolean(isVoted) : isSelected}
                                        disabled={!isClickable}
                                        onChange={() => handleSelect(opt.id)}
                                        className="peer sr-only"
                                    />
                                    {!showResults && (
                                        <span
                                            aria-hidden="true"
                                            className={`w-4 h-4 border flex items-center justify-center peer-focus-visible:ring-2 peer-focus-visible:ring-primary ${
                                                poll.is_multiple ? 'rounded' : 'rounded-full'
                                            } ${isSelected ? 'bg-primary border-primary text-white' : 'border-gray-400'}`}
                                        >
                                            {isSelected && (
                                                <Icon name="check" className="text-[10px]" />
                                            )}
                                        </span>
                                    )}
                                    <span
                                        className={`text-sm font-medium ${isVoted && !updateMode ? 'text-primary font-bold' : 'text-gray-700'}`}
                                    >
                                        {opt.text}{' '}
                                        {isVoted && !updateMode && __('(You)', 'iarf-network')}
                                    </span>
                                </div>
                                {showResults && (
                                    <span className="text-xs font-bold text-gray-500">
                                        {formatPercent(percentage)}
                                    </span>
                                )}
                            </div>

                            {/* Voters Preview (Only for non-anon) */}
                            {showResults && !poll.is_anonymous && opt.voters?.length > 0 && (
                                <div className="relative mt-2 flex -space-x-1 pl-7">
                                    {opt.voters.map((v) => (
                                        <img
                                            loading="lazy"
                                            decoding="async"
                                            key={v.id}
                                            src={v.avatar}
                                            title={v.name}
                                            className="w-5 h-5 rounded-full border border-white"
                                            alt=""
                                        />
                                    ))}
                                </div>
                            )}
                        </label>
                    );
                })}
            </fieldset>

            {showVoting && !updateMode && !poll.has_voted && (
                <div className="p-3 bg-gray-50 border-t border-gray-200 flex justify-end">
                    <button
                        onClick={() => voteMutation.mutate()}
                        disabled={selected.length === 0 || voteMutation.isPending}
                        className="bg-primary text-white px-6 py-1.5 rounded-lg font-bold text-sm hover:opacity-90 disabled:opacity-50 transition-opacity"
                    >
                        {voteMutation.isPending
                            ? __('Voting...', 'iarf-network')
                            : __('Vote', 'iarf-network')}
                    </button>
                </div>
            )}

            {canUpdateVote && !updateMode && (
                <div className="p-3 bg-gray-50 border-t border-gray-200 flex justify-end">
                    <button
                        onClick={() => {
                            // Pre-fill selection with previous votes
                            setSelected(poll.user_selection || []);
                            setUpdateMode(true);
                        }}
                        className="inline-flex items-center justify-center gap-1.5 rounded-lg border border-primary px-5 py-1.5 text-sm font-bold text-primary transition-colors hover:bg-blue-50"
                    >
                        <Icon name="pen-to-square" /> {__('Change Vote', 'iarf-network')}
                    </button>
                </div>
            )}

            {updateMode && (
                <div className="p-3 bg-blue-50 border-t border-blue-200 flex justify-end gap-2">
                    <button
                        onClick={() => {
                            setUpdateMode(false);
                            setSelected([]);
                        }}
                        className="border border-gray-300 text-gray-600 px-4 py-1.5 rounded-lg font-bold text-sm hover:bg-gray-100 transition-colors"
                    >
                        {__('Cancel', 'iarf-network')}
                    </button>
                    <button
                        onClick={() =>
                            voteMutation.mutate(undefined, {
                                onSuccess: () => setUpdateMode(false),
                            })
                        }
                        disabled={selected.length === 0 || voteMutation.isPending}
                        className="bg-primary text-white px-6 py-1.5 rounded-lg font-bold text-sm hover:opacity-90 disabled:opacity-50 transition-opacity"
                    >
                        {voteMutation.isPending
                            ? __('Saving...', 'iarf-network')
                            : __('Update Vote', 'iarf-network')}
                    </button>
                </div>
            )}
        </div>
    );
}
