import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import api, { getCourseActivity } from '@/api';
import type { ActivityAttachment } from '@/types';
import type { NotificationAudience } from '@/shared/components/RichTextEditor';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';

import { idempotencyHeaders } from '@/features/activity/utils/activityCreateRequest';

interface CourseDiscussionPostInput {
    content: string;
    tags?: string[];
    postTypeTag?: string;
    attachments?: ActivityAttachment[];
    title?: string;
    notification_subject?: string;
    notification_audience?: Pick<NotificationAudience, 'mode' | 'user_ids'>;
    idempotencyKey?: string;
}

interface DiscussionTarget {
    courseId: string | number;
    tag: string;
    queryKey: ['course-activity', string | number, string];
}

// The route owns this hook's course lifetime. Prepared posts carry their target
// explicitly so deferred execution never reads another course's mutation options.
export function useCourseDiscussion({
    courseId,
    enabled,
}: {
    courseId: string | number;
    enabled: boolean;
}) {
    const queryClient = useQueryClient();
    const [discussionFilter, setDiscussionFilter] = useState('all');
    const [isPostModalOpen, setIsPostModalOpen] = useState(false);
    const activeRef = useRef(false);
    useEffect(() => {
        activeRef.current = true;
        return () => {
            activeRef.current = false;
        };
    }, []);
    const target = useMemo<DiscussionTarget>(
        () => ({
            courseId,
            tag: `course-${courseId}`,
            queryKey: ['course-activity', courseId, `course-${courseId}`],
        }),
        [courseId],
    );

    const { mutateAsync, isPending: isPosting } = useMutation({
        mutationFn: ({
            data,
            target: commandTarget,
        }: {
            data: CourseDiscussionPostInput;
            target: DiscussionTarget;
        }) => {
            const tags = data.tags ? [...data.tags] : [];
            tags.push(commandTarget.tag);
            tags.push(data.postTypeTag || 'type:discussion');
            return api.post(
                'iarf/v1/activity',
                {
                    content: data.content,
                    component: 'activity',
                    type: 'activity_update',
                    tags: tags.join(','),
                    iarf_topic_title: data.title || '',
                    hide_sitewide: true,
                    attachments: data.attachments,
                    notification_subject: data.notification_subject,
                    notification_audience: data.notification_audience,
                },
                idempotencyHeaders(data.idempotencyKey),
            );
        },
        onSuccess: (_response, command) => {
            queryClient.invalidateQueries({ queryKey: command.target.queryKey });
            if (activeRef.current) setIsPostModalOpen(false);
        },
        onError: (error: unknown) => {
            if (activeRef.current)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Failed to post update. Please try again.', 'iarf-network'),
                    ),
                );
        },
    });
    const post = useCallback(
        (data: CourseDiscussionPostInput) => mutateAsync({ data, target }),
        [mutateAsync, target],
    );
    const {
        data: activityData,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isPending,
        isLoadingError,
        isFetching,
        error,
        refetch,
    } = useInfiniteQuery({
        // Each filter has its own pages: the server answers Announcements from all of the course's posts.
        queryKey: ['course-activity', courseId, target.tag, discussionFilter],
        queryFn: ({ pageParam = 1 }) =>
            getCourseActivity(courseId, {
                per_page: 20,
                page: pageParam,
                ...(discussionFilter === 'type:announcement' ? { type: 'announcement' } : {}),
            }),
        initialPageParam: 1,
        // The server says whether a next page exists, even when it dropped posts the reader may not see.
        getNextPageParam: (lastPage, allPages) =>
            lastPage.has_more ? allPages.length + 1 : undefined,
        enabled,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: (previousData, previousQuery) =>
            previousQuery?.queryKey[1] === courseId &&
            previousQuery?.queryKey[3] === discussionFilter
                ? previousData
                : undefined,
    });

    const activity = useMemo(() => {
        const raw = activityData?.pages.flatMap((page) => page.activities) || [];

        return raw.map((item) => {
            const newItem = { ...item };
            if (!newItem.title || typeof newItem.title !== 'object') {
                newItem.title = { rendered: newItem.action ? String(newItem.action) : '' };
            } else {
                newItem.title = {
                    ...newItem.title,
                    rendered: String(newItem.title.rendered || ''),
                };
            }
            if (newItem.content && typeof newItem.content === 'object') {
                newItem.content = {
                    ...newItem.content,
                    rendered: String(newItem.content.rendered || ''),
                };
            }
            return newItem;
        });
    }, [activityData]);

    return {
        activity,
        courseActivityQueryKey: target.queryKey,
        discussionFilter,
        setDiscussionFilter,
        isPostModalOpen,
        setIsPostModalOpen,
        post,
        isPosting,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isPending,
        failed: isLoadingError ? { error, isFetching, refetch } : null,
    };
}
