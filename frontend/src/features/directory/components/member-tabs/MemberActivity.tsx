import React from 'react';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useOutletContext } from 'react-router';
import api from '@/api';
import type { Activity, ActivityPostPayload } from '@/types';
import ActivityItem from '@/features/activity/components/ActivityItem';
import ComposerPrompt, { type PostKind } from '@/features/activity/components/ComposerPrompt';
import PostUpdateModal from '@/shared/components/LazyPostUpdateModal';
import { _x, __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { settings } from './memberModels';
import { idempotencyHeaders } from '@/features/activity/utils/activityCreateRequest';
import type { MemberOutletContext } from './memberModels';
import { groupDailyLibraryActivities } from '@/features/activity/utils/libraryActivityGrouping';
import { uniqueActivities } from '@/features/activity/utils/activityList';
import { Button, LoadFailed } from '@/shared/components/ui';

const PER_PAGE = 20;

export function MemberActivity() {
    const { member, isOwnProfile } = useOutletContext<MemberOutletContext>();
    const [isPostModalOpen, setIsPostModalOpen] = React.useState(false);
    const [postType, setPostType] = React.useState<PostKind>('text');
    const queryClient = useQueryClient();

    const query = useInfiniteQuery({
        queryKey: ['member-activity', member.id],
        queryFn: ({ pageParam }) =>
            api
                .get<Activity[]>('buddypress/v1/activity', {
                    params: {
                        user_id: member.id,
                        display_comments: 'threaded',
                        per_page: PER_PAGE,
                        page: pageParam,
                    },
                })
                .then((res) => ({
                    items: res.data,
                    totalPages: Number(res.headers['x-wp-totalpages']) || 1,
                })),
        initialPageParam: 1,
        getNextPageParam: (last, _pages, page) => (page < last.totalPages ? page + 1 : undefined),
        enabled: !!member.id,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const activity = uniqueActivities(query.data?.pages.map((page) => page.items) ?? []);

    const createMutation = useMutation({
        // The post modal reports the failure and keeps the draft.
        meta: { showsOwnError: true },
        mutationFn: (data: ActivityPostPayload) =>
            api.post<Activity>(
                'iarf/v1/activity',
                {
                    content: data.content,
                    component: 'activity',
                    type: 'activity_update',
                    tags: data.tags,
                    iarf_topic_title: data.title,
                    attachments: data.attachments,
                    notification_subject: data.notification_subject,
                    notification_audience: data.notification_audience,
                },
                idempotencyHeaders(data.idempotencyKey),
            ),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['member-activity', member.id] });
            setIsPostModalOpen(false);
        },
    });

    if (query.isLoading)
        return <div className="p-4">{__('Loading activity...', 'iarf-network')}</div>;

    const activityGroups = groupDailyLibraryActivities(activity);

    return (
        <div className="space-y-4">
            {isOwnProfile && (
                <ComposerPrompt
                    prompt={sprintf(
                        /* translators: %s: the member's own name. */
                        __("What's new, %s?", 'iarf-network'),
                        settings.user_name,
                    )}
                    onOpen={(kind) => {
                        setPostType(kind);
                        setIsPostModalOpen(true);
                    }}
                />
            )}

            {query.isLoadingError && <LoadFailed query={query} />}
            {query.isSuccess && activity.length === 0 && (
                <div className="text-center py-10 text-muted">
                    {__('This member has no recent activity.', 'iarf-network')}
                </div>
            )}
            {activityGroups.map((group) => (
                <ActivityItem
                    key={group.key}
                    item={group.activities[0]}
                    invalidationKey={['member-activity', member.id]}
                    libraryActivityGroup={group.isLibraryGroup ? group.activities : undefined}
                    showGroupInfo={true}
                />
            ))}

            {query.hasNextPage && (
                <div className="pt-4 text-center">
                    <Button
                        label={
                            query.isFetchingNextPage
                                ? __('Loading...', 'iarf-network')
                                : __('Load More', 'iarf-network')
                        }
                        disabled={query.isFetchingNextPage}
                        onClick={() => void query.fetchNextPage()}
                    />
                </div>
            )}

            <PostUpdateModal
                isOpen={isPostModalOpen}
                onClose={() => setIsPostModalOpen(false)}
                onPost={createMutation.mutateAsync}
                draftPlace={`member:${member.id}`}
                isPosting={createMutation.isPending}
                type={postType}
            />
        </div>
    );
}
