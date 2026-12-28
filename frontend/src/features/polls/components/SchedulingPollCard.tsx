import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import React from 'react';
import { useQuery } from '@tanstack/react-query';
import { getSchedulerPoll } from '@/api';

import { Link } from 'react-router';
import Icon from '../../../shared/components/Icon';
import PollStatus from './PollStatus';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

interface SchedulingPollCardProps {
    pollId: number;
    groupSlug: string;
}

export default function SchedulingPollCard({ pollId, groupSlug }: SchedulingPollCardProps) {
    const { data: poll, isLoading } = useQuery({
        queryKey: ['scheduler-poll', pollId],
        queryFn: () => getSchedulerPoll(pollId),
        enabled: !!pollId,
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    if (isLoading) {
        return (
            <div className="bg-white border border-gray-100 rounded-xl p-4 mt-3 animate-pulse">
                <div className="flex gap-4">
                    <div className="w-12 h-12 bg-gray-100 rounded-lg"></div>
                    <div className="flex-1 space-y-2 py-1">
                        <div className="h-4 bg-gray-100 rounded w-3/4"></div>
                        <div className="h-3 bg-gray-100 rounded w-1/2"></div>
                    </div>
                </div>
            </div>
        );
    }

    if (!poll) return null;

    const appRoot = window.IARF_Settings?.app_root || '/network';
    const pollUrl = `${appRoot}/groups/${groupSlug}/polls?poll_id=${pollId}`;
    /* translators: Short badge on a meeting or card whose date a scheduling poll is still choosing. */
    const pollBadge = _x('Poll', 'scheduling poll', 'iarf-network');

    return (
        <div className="mt-3 mb-1 group relative not-prose">
            <div className="bg-white border border-gray-200 rounded-xl overflow-hidden shadow-sm hover:shadow-md transition-all duration-300 flex flex-col sm:flex-row">
                <div className="bg-blue-50/50 border-b sm:border-b-0 sm:border-r border-gray-100 p-5 flex flex-col items-center justify-center min-w-[100px] text-center">
                    <div className="w-12 h-12 bg-white rounded-xl border border-blue-100 flex items-center justify-center text-primary shadow-sm mb-2 group-hover:scale-110 transition-transform duration-300">
                        <Icon name="calendar-check" className="text-2xl" />
                    </div>
                    <span className="text-[11px] font-bold uppercase tracking-wider text-blue-400">
                        {pollBadge}
                    </span>
                </div>

                <div className="p-5 flex-1 flex flex-col justify-center">
                    <h3 className="font-heading font-bold text-lg text-gray-900 mb-1 leading-tight group-hover:text-primary transition-colors">
                        <Link to={pollUrl} className="text-inherit no-underline">
                            {poll.title || __('Untitled Poll', 'iarf-network')}
                        </Link>
                    </h3>

                    {poll.description && (
                        <p className="text-sm text-gray-500 mb-3 line-clamp-2 leading-relaxed">
                            {poll.description}
                        </p>
                    )}

                    <div className="flex items-center justify-between mt-auto pt-2">
                        <div className="flex items-center gap-3 text-xs text-gray-500">
                            {poll.response_count !== undefined && (
                                <span className="flex items-center gap-1.5">
                                    <Icon name="users" />{' '}
                                    {sprintf(
                                        /* translators: %d: number of members who answered the poll. */
                                        _n(
                                            '%d Voted',
                                            '%d Voted',
                                            poll.response_count,
                                            'iarf-network',
                                        ),
                                        poll.response_count,
                                    )}
                                </span>
                            )}
                            <PollStatus poll={poll} />
                        </div>

                        <Link
                            to={pollUrl}
                            className="bg-white border border-gray-200 text-gray-700 hover:text-primary hover:border-primary px-4 py-1.5 rounded-lg text-xs font-bold transition-all shadow-sm flex items-center gap-2 no-underline"
                        >
                            {poll.status === 'open'
                                ? __('Vote Now', 'iarf-network')
                                : __('View results', 'iarf-network')}{' '}
                            <Icon name="arrow-right" />
                        </Link>
                    </div>
                </div>
            </div>
        </div>
    );
}
