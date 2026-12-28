import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import React, { useState } from 'react';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    deleteTopic,
    getActivityTopics,
    moveTopicToTheme,
    toggleTopicNotifyAll,
    type ActivityTopicSummary,
} from '@/api';
import Icon from '../../../shared/components/Icon';
import { topicDeleteGroupId } from '../utils/topicDelete';
import SafeHtml from '@/shared/components/SafeHtml';
import { Button, HeaderRow } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import type { Theme } from '@/types';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

const PER_PAGE = 50;

/** Two groups can each have a discussion of the same name. */
const topicKey = (topic: ActivityTopicSummary) => `${topic.group_id ?? ''}:${topic.title}`;

interface TopicListProps {
    theme: string | null;
    groupId?: number | null;
    onSelectTopic: (title: string) => void;
    onNewTopic: () => void;
    canAdmin?: boolean;
    themes?: Theme[];
}

interface NotifyTopicVariables {
    title: string;
    enabled: boolean;
}

interface MoveTopicVariables {
    topic: string;
    newTheme: string;
}

interface RelativeTimeRange {
    limit: number;
    divisor: number;
    unit: Intl.RelativeTimeFormatUnit;
}

const formatTimeSince = (value: string | number | Date | undefined): string => {
    try {
        if (value === undefined) return __('recently', 'iarf-network');
        const date = value instanceof Date ? value : new Date(value);
        if (Number.isNaN(date.getTime())) return __('recently', 'iarf-network');
        const diffSeconds = Math.round((date.getTime() - Date.now()) / 1000);
        const formatter = new Intl.RelativeTimeFormat(displayLocale(), { numeric: 'auto' });
        const ranges: RelativeTimeRange[] = [
            { limit: 60, divisor: 1, unit: 'second' },
            { limit: 3600, divisor: 60, unit: 'minute' },
            { limit: 86400, divisor: 3600, unit: 'hour' },
            { limit: 604800, divisor: 86400, unit: 'day' },
            { limit: 2592000, divisor: 604800, unit: 'week' },
            { limit: 31536000, divisor: 2592000, unit: 'month' },
            { limit: Infinity, divisor: 31536000, unit: 'year' },
        ];

        for (const range of ranges) {
            if (Math.abs(diffSeconds) < range.limit) {
                return formatter.format(Math.round(diffSeconds / range.divisor), range.unit);
            }
        }
    } catch {
        return __('recently', 'iarf-network');
    }

    return __('recently', 'iarf-network');
};

export default function TopicList({
    theme,
    groupId = null,
    onSelectTopic,
    onNewTopic,
    canAdmin = false,
    themes = [],
}: TopicListProps) {
    const queryClient = useQueryClient();
    const [movingTopic, setMovingTopic] = useState<string | null>(null);

    const queryKey = groupId
        ? ['group-topics', groupId, theme]
        : ['global-topics', 'global', theme];

    const { data, isLoading, hasNextPage, isFetchingNextPage, fetchNextPage } = useInfiniteQuery({
        queryKey,
        queryFn: ({ pageParam }) =>
            getActivityTopics(theme || 'general', groupId, PER_PAGE, pageParam),
        initialPageParam: 1,
        getNextPageParam: (last, pages) =>
            last.length === PER_PAGE ? pages.length + 1 : undefined,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // A discussion that got a post between two pages moves up, so it can arrive on both.
    const seen = new Set<string>();
    const topics = (data?.pages.flat() ?? []).filter(
        (topic) => !seen.has(topicKey(topic)) && seen.add(topicKey(topic)),
    );

    const deleteMutation = useMutation({
        mutationFn: ({ title, topicGroupId }: { title: string; topicGroupId: number | null }) =>
            deleteTopic(title, topicGroupId),
        onSuccess: () => queryClient.invalidateQueries({ queryKey }),
    });

    const notifyMutation = useMutation({
        mutationFn: ({ title, enabled }: NotifyTopicVariables) => {
            if (groupId === null)
                throw new Error('A group is required to update topic notifications.');
            return toggleTopicNotifyAll(groupId, title, enabled);
        },
        onSuccess: () => queryClient.invalidateQueries({ queryKey }),
    });

    const moveMutation = useMutation({
        mutationFn: ({ topic, newTheme }: MoveTopicVariables) => {
            if (groupId === null) throw new Error('A group is required to move a topic.');
            return moveTopicToTheme(groupId, topic, newTheme);
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey });
            if (groupId) queryClient.invalidateQueries({ queryKey: ['group-topics', groupId] });
            setMovingTopic(null);
        },
    });

    if (isLoading)
        return (
            <div className="p-12 text-center text-gray-500">
                <Icon name="circle-notch" className="animate-spin text-2xl" />
            </div>
        );

    if (topics.length === 0) {
        return (
            <div className="text-center py-20 bg-white rounded-xl border border-dashed border-gray-200">
                <div className="w-16 h-16 bg-gray-50 rounded-full flex items-center justify-center mx-auto mb-4 text-gray-500">
                    <Icon name="comments" className="text-2xl" />
                </div>
                <h3 className="text-lg font-bold text-gray-700">
                    {__('No topics yet', 'iarf-network')}
                </h3>
                <p className="text-sm text-gray-500 mb-6">
                    {__('Be the first to start a discussion in this theme.', 'iarf-network')}
                </p>
                <button
                    onClick={onNewTopic}
                    className="bg-primary text-white px-6 py-2.5 rounded-lg font-bold shadow-sm hover:opacity-90 transition-all"
                >
                    {__('Start Discussion', 'iarf-network')}
                </button>
            </div>
        );
    }

    return (
        <div className="space-y-3 animate-fade-in">
            <div className="flex justify-between items-center mb-2 px-2">
                <span className="text-xs font-bold text-gray-500 uppercase tracking-wider">
                    {hasNextPage
                        ? sprintf(
                              /* translators: %d: how many discussions the list shows so far; there are more. */
                              __('The %d latest discussions', 'iarf-network'),
                              topics.length,
                          )
                        : sprintf(
                              /* translators: %d: number of discussion topics. */
                              _n('%d Discussion', '%d Discussions', topics.length, 'iarf-network'),
                              topics.length,
                          )}
                </span>
            </div>

            <div className="space-y-4">
                {topics.map((topic) => (
                    <div key={topicKey(topic)} className="relative group/admin">
                        <div
                            onClick={() => onSelectTopic(topic.title)}
                            className="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 hover:shadow-md transition-all cursor-pointer group flex flex-col"
                        >
                            {/* Header Row: Title + Actions */}
                            <HeaderRow
                                size="xs"
                                className="mb-2 sm:mb-2.5"
                                titleClassName="min-w-0"
                                actions={
                                    <div className="flex-shrink-0 flex items-center gap-1.5 text-gray-500 bg-gray-50 px-2 py-0.5 rounded-md border border-gray-100 group-hover:border-primary/20 group-hover:bg-primary-subtle group-hover:text-primary transition-colors">
                                        <Icon name="comments" className="text-xs" />
                                        <span className="text-xs font-bold">
                                            {topic.post_count || 1}
                                        </span>
                                    </div>
                                }
                            >
                                <h3 className="flex-1 min-w-0 text-[15px] sm:text-base font-bold text-gray-900 group-hover:text-primary transition-colors leading-snug line-clamp-2">
                                    <button
                                        type="button"
                                        onClick={(event) => {
                                            event.stopPropagation();
                                            onSelectTopic(topic.title);
                                        }}
                                        className="w-full cursor-pointer text-left line-clamp-2"
                                    >
                                        {topic.title}
                                        {topic.is_notify_all && (
                                            <span
                                                className="ml-2 text-xs bg-yellow-100 text-yellow-800 px-1.5 py-0.5 rounded-full align-middle"
                                                title={__('Notify All active', 'iarf-network')}
                                            >
                                                <Icon name="bell" />
                                            </span>
                                        )}
                                    </button>
                                </h3>
                            </HeaderRow>

                            {/* Meta Row */}
                            <div className="flex flex-wrap items-center gap-x-2 sm:gap-x-3 gap-y-1.5 text-xs  text-gray-500 font-medium mb-3">
                                <span className="flex max-w-full items-center gap-1.5 min-w-0">
                                    <img
                                        loading="lazy"
                                        decoding="async"
                                        src={topic.author_avatar?.thumb}
                                        className="w-5 h-5 rounded-full border border-gray-100 object-cover bg-gray-50 flex-shrink-0"
                                        alt=""
                                    />
                                    <span className="truncate">
                                        {sprintf(
                                            /* translators: %s: member name. */
                                            __('Started by %s', 'iarf-network'),
                                            topic.author_name,
                                        )}
                                    </span>
                                </span>
                                <span className="w-1 h-1 rounded-full bg-gray-300 hidden sm:block"></span>
                                <span className="flex items-center gap-1.5">
                                    <Icon name="clock" /> {formatTimeSince(topic.last_active_iso)}
                                </span>

                                {topic.group_name && !groupId && (
                                    <>
                                        <span className="w-1 h-1 rounded-full bg-gray-300 hidden sm:block"></span>
                                        <span className="px-2 py-0.5 rounded-md font-bold text-[11px] uppercase tracking-wider bg-gray-100 text-gray-600 border border-gray-200 flex items-center gap-1.5 mt-1 sm:mt-0">
                                            <Icon name="users" className="text-gray-400" />{' '}
                                            <SafeHtml html={topic.group_name} policy="inline" />
                                        </span>
                                    </>
                                )}
                            </div>

                            {/* Preview Row: Full Width */}
                            <div className="w-full space-y-3">
                                {topic.root_excerpt && (
                                    <p className="text-sm text-gray-600 line-clamp-2 leading-relaxed">
                                        {topic.root_excerpt}
                                    </p>
                                )}

                                {topic.post_count > 1 && topic.latest_content && (
                                    <div className="topic-latest-strip bg-gray-50/80 rounded-lg p-2.5 sm:px-3 sm:py-2 border border-gray-100 flex items-center gap-2 sm:gap-3 overflow-hidden">
                                        {topic.is_reply && (
                                            <Icon
                                                name="reply"
                                                className="scale-x-[-1] text-gray-300 text-[10px] flex-shrink-0 mt-0.5"
                                            />
                                        )}
                                        <img
                                            loading="lazy"
                                            decoding="async"
                                            src={topic.latest_avatar || topic.author_avatar?.thumb}
                                            className="w-5 h-5 rounded-full object-cover flex-shrink-0 border border-white shadow-sm bg-gray-100"
                                            alt=""
                                        />
                                        <div className="flex-1 min-w-0 text-xs text-gray-600 truncate">
                                            <span className="topic-latest-name font-bold text-gray-800">
                                                {topic.latest_user_name}
                                            </span>
                                            <span className="text-gray-500 mx-1">
                                                {topic.is_reply
                                                    ? sprintf(
                                                          /* translators: %s: how long ago the reply was posted, for example "2 hours ago". */
                                                          __('replied %s:', 'iarf-network'),
                                                          formatTimeSince(topic.latest_date),
                                                      )
                                                    : sprintf(
                                                          /* translators: %s: how long ago the post was published, for example "2 hours ago". */
                                                          __('posted %s:', 'iarf-network'),
                                                          formatTimeSince(topic.latest_date),
                                                      )}
                                            </span>
                                            <span className="italic">"{topic.latest_content}"</span>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {canAdmin && (
                                <div
                                    className="absolute top-4 right-4 reveal-on-hover group-hover/admin:opacity-100 transition-opacity flex gap-1 z-10"
                                    onClick={(e) => e.stopPropagation()}
                                >
                                    {groupId && (
                                        <>
                                            <button
                                                onClick={() =>
                                                    notifyMutation.mutate({
                                                        title: topic.title,
                                                        enabled: !topic.is_notify_all,
                                                    })
                                                }
                                                className={`w-7 h-7 rounded-full flex items-center justify-center transition-colors shadow-sm ${topic.is_notify_all ? 'bg-yellow-100 text-yellow-700 hover:bg-yellow-200' : 'bg-white border border-gray-200 text-gray-500 hover:text-yellow-600'}`}
                                                title={
                                                    topic.is_notify_all
                                                        ? __('Disable Notify All', 'iarf-network')
                                                        : __('Enable Notify All', 'iarf-network')
                                                }
                                                aria-label={sprintf(
                                                    /* translators: %s: title of the discussion topic. */
                                                    __(
                                                        'Notify everyone about new posts in "%s"',
                                                        'iarf-network',
                                                    ),
                                                    topic.title,
                                                )}
                                                aria-pressed={topic.is_notify_all}
                                            >
                                                <Icon name="bell" className="text-[10px]" />
                                            </button>
                                            <button
                                                onClick={() =>
                                                    setMovingTopic(
                                                        movingTopic === topic.title
                                                            ? null
                                                            : topic.title,
                                                    )
                                                }
                                                className="w-7 h-7 rounded-full bg-white border border-gray-200 text-gray-500 hover:text-primary flex items-center justify-center shadow-sm"
                                                title={__('Change Theme', 'iarf-network')}
                                                aria-label={sprintf(
                                                    /* translators: %s: title of the discussion topic. */
                                                    __('Change the theme of "%s"', 'iarf-network'),
                                                    topic.title,
                                                )}
                                                aria-expanded={movingTopic === topic.title}
                                            >
                                                <Icon name="folder-tree" className="text-[10px]" />
                                            </button>
                                        </>
                                    )}
                                    <button
                                        onClick={async () => {
                                            if (
                                                await confirmDialog({
                                                    title: __('Delete topic?', 'iarf-network'),
                                                    message: sprintf(
                                                        /* translators: %s: title of the discussion topic. */
                                                        __(
                                                            'Delete the entire topic "%s"?',
                                                            'iarf-network',
                                                        ),
                                                        topic.title,
                                                    ),
                                                    confirmLabel: __(
                                                        'Delete topic',
                                                        'iarf-network',
                                                    ),
                                                    tone: 'danger',
                                                })
                                            )
                                                deleteMutation.mutate({
                                                    title: topic.title,
                                                    topicGroupId: topicDeleteGroupId(
                                                        topic,
                                                        groupId,
                                                    ),
                                                });
                                        }}
                                        className="w-7 h-7 rounded-full bg-white border border-gray-200 text-gray-500 hover:text-red-500 flex items-center justify-center shadow-sm"
                                        title={__('Delete Topic', 'iarf-network')}
                                        aria-label={sprintf(
                                            /* translators: %s: title of the discussion topic. */
                                            __('Delete the topic "%s"', 'iarf-network'),
                                            topic.title,
                                        )}
                                    >
                                        <Icon name="trash" className="text-[10px]" />
                                    </button>
                                </div>
                            )}
                        </div>

                        {movingTopic === topic.title && (
                            <div className="p-3 bg-blue-50 border-t border-blue-100 flex items-center gap-3 rounded-b-xl -mt-2 relative z-0">
                                <span className="text-xs font-bold text-blue-900">
                                    <Icon name="level-up-alt" className="rotate-90 mr-1" />{' '}
                                    {__('Move to Theme:', 'iarf-network')}
                                </span>
                                <select
                                    className="p-1.5 text-xs rounded border border-blue-200 bg-white"
                                    onChange={(e) =>
                                        moveMutation.mutate({
                                            topic: topic.title,
                                            newTheme: e.target.value,
                                        })
                                    }
                                    disabled={moveMutation.isPending}
                                >
                                    <option value="">
                                        {__('Select Theme...', 'iarf-network')}
                                    </option>
                                    <option value="general">
                                        {__('General (No Theme)', 'iarf-network')}
                                    </option>
                                    {themes?.map((t) => (
                                        <option key={t.slug} value={t.slug}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                                <button
                                    onClick={() => setMovingTopic(null)}
                                    className="text-xs text-blue-600 hover:underline bg-transparent border-none outline-none"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                            </div>
                        )}
                    </div>
                ))}
            </div>
            {hasNextPage && (
                <div className="pt-4 text-center">
                    <Button
                        label={
                            isFetchingNextPage
                                ? __('Loading...', 'iarf-network')
                                : __('Load More', 'iarf-network')
                        }
                        disabled={isFetchingNextPage}
                        onClick={() => void fetchNextPage()}
                    />
                </div>
            )}
        </div>
    );
}
