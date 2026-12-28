import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getAdminStatsActivity, type AdminStatsActivity } from '@/api';
import { Button } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { timeLabel } from './statsFormat';
import { useExcludedUsers, useStatsSettings } from './statsQueries';

const eventLabel = (type: string) => {
    if (type === 'course_enrollment') return __('enrolled in a course', 'iarf-network');
    if (type === 'lesson_complete') return __('completed a lesson', 'iarf-network');
    if (type === 'post_created') return __('published a post', 'iarf-network');
    if (type === 'post_deleted') return __('deleted a post', 'iarf-network');
    if (type === 'register') return __('joined', 'iarf-network');
    return type.replaceAll('_', ' ');
};

const referenceLabel = ({ event_type, reference_id, reference_label }: AdminStatsActivity) => {
    if (reference_label) return reference_label;
    if (reference_id <= 0) return null;
    return event_type === 'course_enrollment'
        ? sprintf(
              /* translators: %d: number that identifies a course. */
              __('Course %d, no longer available', 'iarf-network'),
              reference_id,
          )
        : sprintf(
              /* translators: %d: number that identifies what the entry is about. */
              __('Reference %d', 'iarf-network'),
              reference_id,
          );
};

export default function LogTab() {
    const [page, setPage] = useState(1);
    const { data: settings } = useStatsSettings();
    const { data: excluded } = useExcludedUsers();
    const { data, error, isPending } = useQuery({
        queryKey: ['admin-stats-logs', page],
        queryFn: () => getAdminStatsActivity(page),
        placeholderData: keepPreviousData,
        staleTime: NETWORK_QUERY_STALE_TIME.live,
        gcTime: NETWORK_QUERY_GC_TIME.short,
    });

    return (
        <div className="analytics-panel animate-fade-in">
            <p className="flex flex-wrap justify-between gap-2 p-4 text-sm text-gray-500">
                <span>
                    {settings &&
                        sprintf(
                            /* translators: %d: number of days. */
                            _n(
                                'Entries are kept for %d day.',
                                'Entries are kept for %d days.',
                                settings.raw_retention_days,
                                'iarf-network',
                            ),
                            settings.raw_retention_days,
                        )}
                </span>
                {Boolean(excluded?.length) && (
                    <span>{__('Excluded users are left out.', 'iarf-network')}</span>
                )}
            </p>
            <ul className="analytics-log">
                {data?.items.map((entry) => {
                    const reference = referenceLabel(entry);
                    return (
                        <li key={entry.id}>
                            <img loading="lazy" decoding="async" src={entry.user_avatar} alt="" />
                            <div>
                                <strong>{entry.user_name}</strong> {eventLabel(entry.event_type)}
                                {reference && <p>{reference}</p>}
                                {entry.meta !== undefined && entry.meta !== null && (
                                    <details>
                                        <summary>{__('Details', 'iarf-network')}</summary>
                                        <pre>{JSON.stringify(entry.meta, null, 2)}</pre>
                                    </details>
                                )}
                            </div>
                            <time>{timeLabel(entry.created_at)}</time>
                        </li>
                    );
                })}
            </ul>
            {isPending && (
                <p role="status" className="p-8">
                    {__('Loading activity…', 'iarf-network')}
                </p>
            )}
            {error && (
                <p role="alert" className="p-8">
                    {getApiErrorMessage(
                        error,
                        __('Could not load activity. Please try again.', 'iarf-network'),
                    )}
                </p>
            )}
            {data?.items.length === 0 && (
                <p className="p-8 text-center text-gray-500">
                    {__('No recent activity.', 'iarf-network')}
                </p>
            )}
            <nav
                aria-label={__('Activity log pages', 'iarf-network')}
                className="flex items-center justify-between gap-3 p-4"
            >
                <Button
                    label={__('Previous', 'iarf-network')}
                    disabled={page === 1}
                    onClick={() => setPage(page - 1)}
                />
                <span className="text-sm text-gray-500">
                    {sprintf(
                        /* translators: %d: page number. */
                        __('Page %d', 'iarf-network'),
                        page,
                    )}
                </span>
                <Button
                    label={__('Next', 'iarf-network')}
                    disabled={!data?.has_more}
                    onClick={() => setPage(page + 1)}
                />
            </nav>
        </div>
    );
}
