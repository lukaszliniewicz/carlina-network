import React, { useState, useMemo } from 'react';
import { useOutletContext, useSearchParams } from 'react-router';
import { useQuery, useMutation, useQueryClient, useInfiniteQuery } from '@tanstack/react-query';
import api, { getMeetingTypes, getPinnedActivity, getSharedGroupTopicThread } from '@/api';
import ActivityItem from '@/features/activity/components/ActivityItem';
import useHighlightScroll from '@/features/activity/hooks/useHighlightScroll';
import {
    listHoldsActivity,
    uniqueActivities,
    withPostFirst,
} from '@/features/activity/utils/activityList';
import CompactActivityCard from '@/features/activity/components/CompactActivityCard';
import TopicGuestPanel from '@/features/activity/components/TopicGuestPanel';
import { askGuestAccess, refreshTopicGuests } from '@/features/activity/utils/guestAccess.ts';
import ExpandedPostCollapseButton from '@/features/activity/components/ExpandedPostCollapseButton';
import PostUpdateModal from '@/shared/components/LazyPostUpdateModal';
import ForumSidebar from '@/features/activity/components/ForumSidebar';
import ForumBreadcrumbs from '@/features/activity/components/ForumBreadcrumbs';
import TopicList from '@/features/activity/components/TopicList';
import CollapsibleActivitySidebar from '@/features/activity/components/CollapsibleActivitySidebar';
import {
    postGroupTopic,
    type GroupPostInput,
} from '@/features/activity/utils/activityCreateRequest';
import { RouteLoading } from '@/shared/components/RouteLoading';
import {
    NETWORK_QUERY_STALE_TIME,
    NETWORK_QUERY_GC_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import type { Activity } from '@/types';
import type { GroupOutletContext } from './groupOutletContext';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import ComposerPrompt from '@/features/activity/components/ComposerPrompt';
import FeedToolbar, {
    FeedPhoneBar,
    type FeedFilters,
    type FeedLayout,
    type FeedScope,
} from '@/features/activity/components/FeedToolbar';

const settings = window.IARF_Settings || { user_id: 0 };
const PollCreateModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/features/polls/components/PollCreateModal')),
);
const MeetingFormModal = React.lazy(() =>
    loadChunkWithRecovery(() =>
        import('@/features/groups/components/meetings/MeetingFormModal').then((module) => ({
            default: module.MeetingFormModal,
        })),
    ),
);

type GroupPostType =
    | 'text'
    | 'image'
    | 'video'
    | 'link'
    | 'recommend'
    | 'recommend-article'
    | 'recommend-video'
    | 'poll';

export default function GroupDiscussion() {
    const { group, accessMode, sharedTopicContext } = useOutletContext<GroupOutletContext>();
    const id = group.id;
    const isTopicGuest = accessMode === 'topic_guest';

    const [searchParams, setSearchParams] = useSearchParams();

    // State from URL
    const activeTheme = searchParams.get('theme') || null;
    const activeTopic = searchParams.get('topic') || null;
    const highlightId = parseInt(searchParams.get('highlight') || '', 10);
    const rootFromUrl = parseInt(searchParams.get('root') || '', 10);
    const sharedRootId =
        sharedTopicContext?.root_id || (Number.isNaN(rootFromUrl) ? 0 : rootFromUrl);

    const [feedScope, setFeedScope] = useState<FeedScope>('all');
    const [feedLayout, setFeedLayout] = useState<FeedLayout>('compact');
    const [expandedActivityId, setExpandedActivityId] = useState<number | null>(null);
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [postType, setPostType] = useState<GroupPostType>('text');
    const [schedulingPollOpen, setSchedulingPollOpen] = useState(false);
    const [meetingFormOpen, setMeetingFormOpen] = useState(false);

    const queryClient = useQueryClient();

    const navSlugs = useMemo(
        () => new Set((group.nav_items || []).map((item) => item.slug)),
        [group.nav_items],
    );
    const canCreateGroupResource = Boolean(
        group.user_status?.is_member ||
        group.user_status?.is_admin ||
        group.user_status?.is_mod ||
        settings.is_site_admin,
    );
    const canCreateSchedulingPoll = navSlugs.has('polls') && canCreateGroupResource;
    const canCreateMeeting =
        navSlugs.has('meetings') &&
        Boolean(group.user_status?.is_admin || group.user_status?.is_mod || settings.is_site_admin);
    // Group admins, moderators and site admins may see and remove a discussion's guests.
    const canManageTopicGuests = Boolean(
        group.user_status?.is_admin || group.user_status?.is_mod || settings.is_site_admin,
    );

    const { data: meetingTypes = [], isLoading: meetingTypesLoading } = useQuery({
        queryKey: ['group-meeting-types', group.id],
        queryFn: () => getMeetingTypes(group.id),
        enabled: meetingFormOpen && canCreateMeeting,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const handleNavigate = (theme: string | null, topic: string | null) => {
        if (isTopicGuest) return;
        const newParams = new URLSearchParams(searchParams);
        if (theme) newParams.set('theme', theme);
        else newParams.delete('theme');
        if (topic) newParams.set('topic', topic);
        else newParams.delete('topic');
        setSearchParams(newParams);
        setMobileMenuOpen(false);
    };

    // Determine View State
    const viewState = isTopicGuest
        ? 'thread'
        : activeTopic
          ? 'thread'
          : activeTheme
            ? 'topics'
            : 'feed';

    // Themes & Labels
    const themes = group.iarf_settings?.forum_themes || [];
    const activeThemeObj = themes.find((t) => t.slug === activeTheme);
    const themeLabel =
        activeTheme === 'general'
            ? _x('General', 'forums', 'iarf-network')
            : activeThemeObj?.label || __('All Activity', 'iarf-network');

    let postPlaceholder = __('Post an update...', 'iarf-network');
    if (viewState === 'topics')
        postPlaceholder = sprintf(
            /* translators: %s: forum theme name. */
            __('Start a new discussion in %s...', 'iarf-network'),
            themeLabel,
        );

    // Fetch Activity Feed (Infinite)
    const { data: pinnedActivity } = useQuery({
        queryKey: ['pinned-activity', 'group', id],
        queryFn: () => getPinnedActivity('group', id),
        enabled: viewState === 'feed' && !isTopicGuest,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const {
        data: sharedThreadData,
        isLoading: isSharedThreadLoading,
        isError: isSharedThreadError,
    } = useQuery({
        queryKey: ['shared-topic-thread', id, activeTopic, sharedRootId],
        queryFn: () => getSharedGroupTopicThread(id, activeTopic || '', sharedRootId || undefined),
        enabled: isTopicGuest && !!activeTopic,
        retry: false,
        initialData: isTopicGuest ? sharedTopicContext : undefined,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const showPinned = !isTopicGuest && pinnedActivity && viewState === 'feed';

    const activityInvalidationKey = isTopicGuest
        ? ['shared-topic-thread', id, activeTopic, sharedRootId]
        : ['group-activity', id];

    const {
        data: activityData,
        fetchNextPage: fetchNextActivity,
        hasNextPage: hasNextActivity,
        isFetchingNextPage: isFetchingNextActivity,
        isLoading: isActivityLoading,
    } = useInfiniteQuery({
        queryKey: ['group-activity', id, activeTheme, activeTopic, feedScope],
        queryFn: ({ pageParam }) =>
            api
                .get<Activity[]>('buddypress/v1/activity', {
                    params: {
                        component: 'groups',
                        primary_id: id,
                        display_comments: 'threaded',
                        per_page: 20,
                        page: pageParam,
                        theme: activeTheme || undefined,
                        iarf_topic_title: activeTopic || undefined,
                        display_scope: feedScope === 'discussion' ? 'discussion' : undefined,
                    },
                })
                .then((res) => res.data),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages) => {
            return lastPage.length === 20 ? allPages.length + 1 : undefined;
        },
        enabled: viewState !== 'topics' && !isTopicGuest,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: keepPreviousRouteData,
    });

    const highlightIdValid = !Number.isNaN(highlightId) && highlightId > 0;
    const highlightRootId = Number.isNaN(rootFromUrl) || rootFromUrl <= 0 ? 0 : rootFromUrl;
    // A post past the first page is not in the feed yet, so the thread it belongs to is fetched by its root.
    const needsHighlightRoot =
        !isTopicGuest &&
        viewState !== 'topics' &&
        highlightIdValid &&
        highlightRootId > 0 &&
        activityData !== undefined &&
        !listHoldsActivity(uniqueActivities(activityData.pages), highlightId);
    const { data: highlightRoot } = useQuery({
        queryKey: ['group-highlight-root', id, highlightRootId],
        queryFn: () =>
            api
                .get<Activity[]>('buddypress/v1/activity', {
                    params: {
                        component: 'groups',
                        primary_id: id,
                        include: highlightRootId,
                        display_comments: 'threaded',
                    },
                })
                .then((res) => (Array.isArray(res.data) ? (res.data[0] ?? null) : null)),
        enabled: needsHighlightRoot,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const activity = useMemo(
        () =>
            isTopicGuest
                ? sharedThreadData?.activity
                    ? [sharedThreadData.activity]
                    : []
                : withPostFirst(uniqueActivities(activityData?.pages ?? []), highlightRoot),
        [activityData, highlightRoot, isTopicGuest, sharedThreadData],
    );

    useHighlightScroll(highlightIdValid ? highlightId : undefined, activity.length > 0);

    // Create Topic Mutation
    const createTopicMutation = useMutation<unknown, unknown, GroupPostInput>({
        // The post modal reports the failure and keeps the draft.
        meta: { showsOwnError: true },
        mutationFn: (data) => postGroupTopic(api, data, { groupId: id, activeTopic, activeTheme }),
        onSuccess: (_response, variables) => {
            if (activeTheme) {
                queryClient.invalidateQueries({ queryKey: ['group-topics', id, activeTheme] });
            }
            queryClient.invalidateQueries({ queryKey: ['group-activity', id] });

            // UX Improvement: Auto-navigate into the newly created topic
            const newTopicTitle = variables.title || activeTopic;
            if (newTopicTitle && viewState === 'topics') {
                handleNavigate(variables.theme || activeTheme, newTopicTitle);
            }
        },
    });

    // Mentioning someone who is neither a member nor a guest asks the author first, in private groups only.
    const handleDiscussionPost = async (data: GroupPostInput) => {
        const topic = (data.title || activeTopic || '').trim();
        const grantGuestAccess = await askGuestAccess({
            groupId: id,
            topic,
            html: data.content,
            // A new discussion has no thread yet, so the page's own check of the viewer's role decides.
            canGrant: canManageTopicGuests && group.status !== 'public',
        });
        const result = await createTopicMutation.mutateAsync({
            ...data,
            grant_guest_access: grantGuestAccess,
        });
        if (grantGuestAccess) refreshTopicGuests(queryClient, id, topic);
        return result;
    };

    const filters: FeedFilters = {
        layout: feedLayout,
        onLayout: setFeedLayout,
        scope: feedScope,
        onScope: setFeedScope,
    };

    return (
        <div className="flex flex-col lg:flex-row lg:gap-8 relative items-start">
            {!isTopicGuest && (
                <FeedPhoneBar
                    view={activeTopic || themeLabel}
                    onBrowse={() => setMobileMenuOpen(true)}
                    filters={viewState === 'feed' && filters}
                />
            )}

            {/* Sidebar */}
            {!isTopicGuest && (
                <CollapsibleActivitySidebar>
                    <ForumSidebar
                        group={group}
                        activeTheme={activeTheme}
                        onSelect={(theme: string | null) => handleNavigate(theme, null)}
                        isOpen={mobileMenuOpen}
                        onClose={() => setMobileMenuOpen(false)}
                    />
                </CollapsibleActivitySidebar>
            )}

            {/* Main Content Area */}
            <div className="flex-1 w-full min-w-0">
                {/* Breadcrumbs */}
                <ForumBreadcrumbs
                    activeTheme={activeTheme}
                    activeTopic={activeTopic}
                    themes={themes}
                    onNavigate={handleNavigate}
                    rootLabel={
                        isTopicGuest
                            ? __('Shared Discussion', 'iarf-network')
                            : __('Group Activity', 'iarf-network')
                    }
                />

                {canManageTopicGuests && activeTopic && (
                    <TopicGuestPanel groupId={id} topic={activeTopic} />
                )}

                {isTopicGuest && (
                    <div className="mb-4 lg:mb-6 p-4 bg-blue-50 border border-blue-100 rounded-xl text-sm text-blue-900">
                        <strong className="block font-bold mb-1">
                            {__('Shared topic access', 'iarf-network')}
                        </strong>
                        {__(
                            'You can view and reply in this discussion only. Other group sections stay member-only.',
                            'iarf-network',
                        )}
                    </div>
                )}

                {viewState === 'feed' && <FeedToolbar {...filters} />}

                {/* THEME DESCRIPTION HEADER (Added for Groups) */}
                {viewState === 'topics' && activeThemeObj && (
                    <div className="mb-4 lg:mb-6 p-6 bg-white border border-gray-200 rounded-xl shadow-sm animate-fade-in">
                        <h2 className="text-2xl font-bold text-gray-800 mb-2">
                            {activeThemeObj.label}
                        </h2>
                        {activeThemeObj.description && (
                            <p className="text-gray-600 leading-relaxed">
                                {activeThemeObj.description}
                            </p>
                        )}
                    </div>
                )}

                {viewState !== 'thread' && (
                    <ComposerPrompt
                        prompt={postPlaceholder}
                        onOpen={(kind) => {
                            setPostType(kind);
                            setIsModalOpen(true);
                        }}
                        polls
                        recommendations
                        onSchedulingPoll={
                            canCreateSchedulingPoll ? () => setSchedulingPollOpen(true) : undefined
                        }
                        onMeeting={canCreateMeeting ? () => setMeetingFormOpen(true) : undefined}
                    />
                )}

                {/* VIEW 1: TOPIC LIST */}
                {viewState === 'topics' && (
                    <TopicList
                        theme={activeTheme}
                        groupId={group.id}
                        onSelectTopic={(title: string) => handleNavigate(activeTheme, title)}
                        onNewTopic={() => {
                            setPostType('text');
                            setIsModalOpen(true);
                        }}
                        canAdmin={group.user_status?.is_admin || settings.is_site_admin}
                        themes={themes}
                    />
                )}

                {/* VIEW 2 & 3: FEED or SINGLE THREAD */}
                {viewState !== 'topics' && (
                    <>
                        {isTopicGuest && isSharedThreadLoading && (
                            <RouteLoading
                                label={__('Loading discussion...', 'iarf-network')}
                                compact
                            />
                        )}

                        {isTopicGuest && isSharedThreadError && (
                            <div className="p-10 text-center text-red-500 bg-red-50 border border-red-100 rounded-xl">
                                {__(
                                    'Shared discussion not found or no longer available.',
                                    'iarf-network',
                                )}
                            </div>
                        )}

                        {(!isTopicGuest || (!isSharedThreadLoading && !isSharedThreadError)) && (
                            <div className="space-y-6">
                                {showPinned && (
                                    <div className="border-b-2 border-gray-100 pb-2 mb-4">
                                        <ActivityItem
                                            item={pinnedActivity}
                                            invalidationKey={['pinned-activity', 'group', id]}
                                            viewMode="feed"
                                            showGroupInfo={false}
                                            canPin={
                                                group.user_status?.is_admin ||
                                                settings.is_site_admin
                                            }
                                            isPinned={true}
                                            pinContext={{ type: 'group', groupId: id }}
                                        />
                                    </div>
                                )}

                                {!isTopicGuest &&
                                    isActivityLoading &&
                                    activity.length === 0 &&
                                    (showPinned ? (
                                        <span role="status" aria-live="polite" className="sr-only">
                                            {__('Loading group activity...', 'iarf-network')}
                                        </span>
                                    ) : (
                                        <RouteLoading
                                            label={__('Loading group activity...', 'iarf-network')}
                                            compact
                                        />
                                    ))}

                                {activity
                                    ?.filter((a) => !showPinned || a.id !== pinnedActivity.id)
                                    .map((item) => {
                                        const isStandardPost = item.type === 'activity_update';

                                        if (
                                            viewState === 'feed' &&
                                            feedLayout === 'compact' &&
                                            expandedActivityId !== item.id &&
                                            isStandardPost
                                        ) {
                                            return (
                                                <CompactActivityCard
                                                    key={item.id}
                                                    item={item}
                                                    globalThemes={themes}
                                                    showGroupInfo={false}
                                                    onExpand={() => setExpandedActivityId(item.id)}
                                                />
                                            );
                                        }
                                        return (
                                            <div
                                                key={item.id}
                                                className="group/expanded-post relative"
                                            >
                                                {viewState === 'feed' &&
                                                    feedLayout === 'compact' &&
                                                    expandedActivityId === item.id && (
                                                        <ExpandedPostCollapseButton
                                                            onCollapse={() =>
                                                                setExpandedActivityId(null)
                                                            }
                                                        />
                                                    )}
                                                <ActivityItem
                                                    item={item}
                                                    invalidationKey={activityInvalidationKey}
                                                    viewMode={
                                                        viewState === 'thread' ? 'forum' : 'feed'
                                                    }
                                                    showGroupInfo={false}
                                                    canPin={
                                                        group.user_status?.is_admin ||
                                                        settings.is_site_admin
                                                    }
                                                    pinContext={{ type: 'group', groupId: id }}
                                                    topicLinkMode="relative"
                                                    themes={themes}
                                                />
                                            </div>
                                        );
                                    })}

                                {!isActivityLoading && activity?.length === 0 && !showPinned && (
                                    <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200">
                                        <Icon
                                            name="comments"
                                            className="text-4xl text-gray-300 mb-3"
                                        />
                                        <div className="text-gray-500 font-medium">
                                            {isTopicGuest
                                                ? __(
                                                      'No posts are currently available in this shared discussion.',
                                                      'iarf-network',
                                                  )
                                                : __('No activity found here yet.', 'iarf-network')}
                                        </div>
                                        {!isTopicGuest && (
                                            <div className="text-sm text-gray-500">
                                                {__('Be the first to post!', 'iarf-network')}
                                            </div>
                                        )}
                                    </div>
                                )}

                                {!isTopicGuest && hasNextActivity && (
                                    <button
                                        onClick={() => fetchNextActivity()}
                                        disabled={isFetchingNextActivity}
                                        className="w-full text-center text-sm font-bold text-primary hover:text-primary-dark py-3 border border-dashed border-primary/30 rounded-lg hover:bg-primary-subtle transition-colors"
                                    >
                                        {isFetchingNextActivity
                                            ? __('Loading...', 'iarf-network')
                                            : __('Load More Activity', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        )}
                    </>
                )}
            </div>

            <PostUpdateModal
                groupContext={{
                    id: group.id,
                    name: group.name,
                    canManageLibrary: Boolean(
                        group.user_status?.is_admin ||
                        group.user_status?.is_mod ||
                        settings.is_site_admin,
                    ),
                }}
                isOpen={isModalOpen}
                onClose={() => setIsModalOpen(false)}
                onPost={handleDiscussionPost}
                isPosting={createTopicMutation.isPending}
                type={postType}
                title={
                    viewState === 'topics'
                        ? sprintf(
                              /* translators: %s: forum theme name. */
                              __('New Discussion in %s', 'iarf-network'),
                              themeLabel,
                          )
                        : __('Post to Group', 'iarf-network')
                }
                showTopic={viewState === 'feed' || viewState === 'topics'}
                hideThemeSelector={viewState === 'topics'}
                themes={themes}
                defaultTheme={activeTheme || ''}
                defaultTopic={activeTopic || ''}
                draftPlace={`group:${id}`}
            />
            {meetingFormOpen && canCreateMeeting && meetingTypesLoading && (
                <div className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 p-4">
                    <div className="rounded-xl bg-white px-6 py-4 text-sm font-bold text-gray-700 shadow-xl">
                        <Icon name="spinner" className="mr-2 animate-spin text-primary" />{' '}
                        {__('Loading meeting editor...', 'iarf-network')}
                    </div>
                </div>
            )}
            <React.Suspense
                fallback={
                    <div className="fixed inset-0 z-[10050] flex items-center justify-center bg-black/50 p-4">
                        <div className="rounded-xl bg-white px-6 py-4 text-sm font-bold text-gray-700 shadow-xl">
                            <Icon name="spinner" className="mr-2 animate-spin text-primary" />{' '}
                            {__('Loading editor...', 'iarf-network')}
                        </div>
                    </div>
                }
            >
                {schedulingPollOpen && (
                    <PollCreateModal
                        groupId={group.id}
                        onClose={() => setSchedulingPollOpen(false)}
                    />
                )}
                {meetingFormOpen && canCreateMeeting && !meetingTypesLoading && (
                    <MeetingFormModal
                        group={group}
                        types={meetingTypes}
                        onClose={() => setMeetingFormOpen(false)}
                    />
                )}
            </React.Suspense>
        </div>
    );
}
