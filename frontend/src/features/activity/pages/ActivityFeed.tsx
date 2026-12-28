import { __, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import useActivityTranslationLanguage from '@/features/activity/hooks/useActivityTranslationLanguage';
import React, { useState, useMemo } from 'react';
import { useSearchParams } from 'react-router';
import { useInfiniteQuery, useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { uniqueActivities } from '@/features/activity/utils/activityList';
import api, { getPinnedActivity, getGlobalSettings } from '@/api';
import ActivityItem from '../components/ActivityItem';
import CompactActivityCard from '../components/CompactActivityCard';
import ForumSidebar from '../components/ForumSidebar';
import TopicList from '../components/TopicList';
import ForumBreadcrumbs from '../components/ForumBreadcrumbs';
import ComposerPrompt, { type PostKind } from '../components/ComposerPrompt';
import FeedToolbar, {
    FeedPhoneBar,
    type FeedFilters,
    type FeedLayout,
    type FeedScope,
} from '../components/FeedToolbar';
import FirstSteps from '../components/FirstSteps';
import NetworkDigestWidget from '../components/NetworkDigestWidget';
import NetworkDigestSignupModal from '../components/NetworkDigestSignupModal';
import ExpandedPostCollapseButton from '../components/ExpandedPostCollapseButton';
import CollapsibleActivitySidebar from '../components/CollapsibleActivitySidebar';
import type { Activity, ActivityPostPayload, Theme } from '@/types';
import Icon from '../../../shared/components/Icon';
import { Button, Heading } from '@/shared/components/ui';
import { RouteLoading } from '@/shared/components/RouteLoading';
import {
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { useUndo } from '@/shared/context/undoContextState';
import { groupDailyLibraryActivities } from '../utils/libraryActivityGrouping';
import { feedAddressForTheme } from '../utils/feedAddress';
import ActivityTagNotice from '../components/ActivityTagNotice';
import { postActivityFromComposer } from '../utils/activityCreateRequest';

const settings = window.IARF_Settings || { user_id: 0 };
const PostUpdateModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/shared/components/PostUpdateModal')),
);

export default function ActivityFeed({ isEmbedded = false }: { isEmbedded?: boolean }) {
    const translationLanguage = useActivityTranslationLanguage();
    const [feedScope, setFeedScope] = useState<FeedScope>('all');
    // Feed first: the Topics layout only folds plain posts, so with the hub's mix of shares,
    // meetings and polls a Topics default looked like the Feed while saying otherwise.
    const [feedLayout, setFeedLayout] = useState<FeedLayout>('feed');
    const [expandedActivityId, setExpandedActivityId] = useState<number | null>(null);
    const [isPostModalOpen, setIsPostModalOpen] = useState<boolean>(false);
    const [postType, setPostType] = useState<string>('text');
    const [preSelectedTheme, setPreSelectedTheme] = useState<string | null>(null);
    const [mobileMenuOpen, setMobileMenuOpen] = useState<boolean>(false);
    const { restoredDraft } = useUndo();

    const queryClient = useQueryClient();
    const [searchParams, setSearchParams] = useSearchParams();

    const tagParam = searchParams.get('tag');
    const themeParam = searchParams.get('theme');
    const topicParam = searchParams.get('topic');
    const showDigestSignup = !isEmbedded && searchParams.get('digest') === 'signup';
    // "Post" in the menu leads here with the composer open.
    const askedToPost = searchParams.get('focus_post') === '1';
    const isComposerOpen = isPostModalOpen || askedToPost;

    // VIEW STATE LOGIC:
    // 1. Topic Selected -> Thread View
    // 2. Theme Selected (but no Topic) -> Topic List View (Forum Mode)
    // 3. No Theme -> Main Feed
    const viewState = topicParam ? 'thread' : themeParam ? 'topics' : 'feed';

    const createMutation = useMutation({
        // The post modal reports the failure and keeps the draft.
        meta: { showsOwnError: true },
        mutationFn: (data: ActivityPostPayload) => postActivityFromComposer(api, data),
        onSuccess: () => {
            // Invalidate appropriate queries
            if (themeParam) {
                queryClient.invalidateQueries({
                    queryKey: ['global-topics', 'global', themeParam],
                });
            }
            queryClient.invalidateQueries({ queryKey: ['activity'] });
        },
    });

    const { data: globalSettings } = useQuery<{ forum_themes?: Theme[] }, Error>({
        queryKey: ['global-settings'],
        queryFn: () => getGlobalSettings(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    const globalThemes: Theme[] = globalSettings?.forum_themes || [];
    const activeThemeObj = globalThemes.find((t: Theme) => t.slug === themeParam);
    const activeThemeLabel =
        themeParam === 'general'
            ? __('General', 'iarf-network')
            : activeThemeObj?.label || __('All Activity', 'iarf-network');

    // Dynamic Placeholder
    let postPlaceholder = settings.user_name
        ? sprintf(
              /* translators: %s: member name. */
              __("What's on your mind, %s?", 'iarf-network'),
              settings.user_name,
          )
        : __("What's on your mind?", 'iarf-network');
    if (viewState === 'topics')
        postPlaceholder = sprintf(
            /* translators: %s: name of the discussion theme. */
            __('Start a new discussion in %s...', 'iarf-network'),
            activeThemeLabel,
        );
    if (viewState === 'thread')
        postPlaceholder = sprintf(
            /* translators: %s: title of the discussion topic. */
            __('Reply to "%s"...', 'iarf-network'),
            topicParam,
        );

    const { data: pinnedActivity } = useQuery({
        queryKey: ['pinned-activity', 'site', translationLanguage],
        queryFn: () => getPinnedActivity('site', undefined, translationLanguage),
        enabled: viewState === 'feed',
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    // Only fetch activity feed if NOT in topic list mode
    const {
        data,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isLoading,
        isError,
        isFetching,
        refetch,
    } = useInfiniteQuery({
        queryKey: ['activity', tagParam, themeParam, topicParam, feedScope, translationLanguage],
        queryFn: ({ pageParam = 1, signal }) =>
            api
                .get<Activity[]>('buddypress/v1/activity', {
                    signal,
                    params: {
                        translation_language: translationLanguage,
                        display_comments: 'threaded',
                        per_page: 20,
                        page: pageParam,
                        tag: tagParam || null,
                        theme: themeParam || null,
                        iarf_topic_title: topicParam || null,
                        display_scope: feedScope === 'discussion' ? 'discussion' : undefined,
                    },
                })
                .then((res) => ({
                    items: res.data,
                    totalPages: Number(res.headers['x-wp-totalpages']) || null,
                })),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages, lastPageParam) => {
            if (lastPage.totalPages !== null) {
                return lastPageParam < lastPage.totalPages ? lastPageParam + 1 : undefined;
            }
            return lastPage.items.length === 20 ? allPages.length + 1 : undefined;
        },
        enabled: viewState !== 'topics',
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: keepPreviousRouteData,
    });

    const activities = useMemo(
        () => uniqueActivities(data?.pages.map((page) => page.items) ?? []),
        [data],
    );
    const activityGroups = useMemo(() => {
        const unpinnedActivities = activities.filter(
            (activity) => !pinnedActivity || activity.id !== pinnedActivity.id,
        );
        return viewState === 'feed'
            ? groupDailyLibraryActivities(unpinnedActivities)
            : unpinnedActivities.map((activity) => ({
                  key: `activity:${activity.id}`,
                  activities: [activity],
                  isLibraryGroup: false,
              }));
    }, [activities, pinnedActivity, viewState]);

    const handleThemeSelect = (theme: string | null, topic: string | null) => {
        setSearchParams(feedAddressForTheme(searchParams, theme, topic));
        setMobileMenuOpen(false);
    };

    const clearTag = () => {
        const params = new URLSearchParams(searchParams);
        params.delete('tag');
        setSearchParams(params);
    };

    const dropFromAddress = (name: string) => {
        setSearchParams(
            (prev) => {
                const next = new URLSearchParams(prev);
                next.delete(name);
                return next;
            },
            { replace: true },
        );
    };

    const currentViewLabel = topicParam || activeThemeLabel;
    const digestAfter =
        isEmbedded || viewState !== 'feed' ? -1 : Math.min(1, activityGroups.length - 1);
    const filters: FeedFilters = {
        layout: feedLayout,
        onLayout: setFeedLayout,
        scope: feedScope,
        onScope: setFeedScope,
    };
    const openComposer = (kind: PostKind) => {
        if (kind === 'text') setPreSelectedTheme(themeParam);
        setPostType(kind);
        setIsPostModalOpen(true);
    };

    return (
        <div className="max-w-[1200px] mx-auto pb-12 px-1.5 sm:px-4">
            <div className="flex flex-col lg:flex-row lg:gap-8 items-start relative mt-4">
                <FeedPhoneBar
                    view={currentViewLabel}
                    onBrowse={() => setMobileMenuOpen(true)}
                    filters={viewState === 'feed' && filters}
                />

                {/* Left Sidebar */}
                <CollapsibleActivitySidebar size="wide">
                    <div className="hidden lg:block">{!isEmbedded && <NetworkDigestWidget />}</div>
                    <ForumSidebar
                        contextType="global"
                        globalThemes={globalThemes}
                        activeTheme={themeParam}
                        onSelect={(theme) => handleThemeSelect(theme, null)}
                        isOpen={mobileMenuOpen}
                        onClose={() => setMobileMenuOpen(false)}
                    />
                </CollapsibleActivitySidebar>

                {/* Main Feed */}
                <div className="flex-1 w-full min-w-0">
                    {/* 1. NETWORK HUB HEADER (Desktop) - Only show on main unfiltered feed */}
                    {!isEmbedded && viewState === 'feed' && !activeThemeObj && !tagParam && (
                        <div className="mb-6 hidden lg:block">
                            <Heading as="h1" size="section" className="text-gray-900">
                                {__('Network Hub', 'iarf-network')}
                            </Heading>
                            <p className="mt-1 text-gray-600">
                                {sprintf(
                                    /* translators: %s: short name of the organisation. */
                                    __(
                                        'Courses, your groups, %s news and posts from fellow members, all in one place.',
                                        'iarf-network',
                                    ),
                                    networkShortName(),
                                )}
                            </p>
                        </div>
                    )}

                    {/* Forum Breadcrumbs (Visible if theme is selected) */}
                    <ForumBreadcrumbs
                        activeTheme={themeParam}
                        activeTopic={topicParam}
                        themes={globalThemes}
                        onNavigate={(t, tp) => handleThemeSelect(t, tp)}
                        rootLabel={__('Network Hub', 'iarf-network')}
                    />

                    {!isEmbedded && viewState === 'feed' && !tagParam && settings.first_steps && (
                        <FirstSteps />
                    )}

                    {tagParam && viewState === 'feed' && (
                        <ActivityTagNotice tag={tagParam} onClear={clearTag} />
                    )}
                    {viewState === 'feed' && <FeedToolbar {...filters} />}

                    {/* THEME DESCRIPTION HEADER */}
                    {viewState === 'topics' && activeThemeObj && (
                        <div className="mb-6 p-6 bg-white border border-gray-200 rounded-xl shadow-sm">
                            <Heading as="h2" size="section" className="text-gray-800 mb-2">
                                {activeThemeObj.label}
                            </Heading>
                            {activeThemeObj.description && (
                                <p className="text-gray-600 leading-relaxed">
                                    {activeThemeObj.description}
                                </p>
                            )}
                        </div>
                    )}

                    <ComposerPrompt
                        prompt={postPlaceholder}
                        onOpen={openComposer}
                        polls
                        recommendations
                    />

                    {/* VIEW 1: TOPIC LIST (Forum View) */}
                    {viewState === 'topics' && (
                        <TopicList
                            theme={themeParam}
                            onSelectTopic={(title) => handleThemeSelect(themeParam, title)}
                            onNewTopic={() => {
                                setPreSelectedTheme(themeParam);
                                setPostType('text');
                                setIsPostModalOpen(true);
                            }}
                        />
                    )}

                    {/* VIEW 2 & 3: FEED or SINGLE THREAD */}
                    {viewState !== 'topics' && (
                        <div className="space-y-6">
                            {isError && (
                                <div
                                    role="alert"
                                    className="rounded-xl border border-red-200 bg-red-50 p-4 text-red-900"
                                >
                                    <p className="font-semibold">
                                        {__('Could not load the activity feed', 'iarf-network')}
                                    </p>
                                    <p className="mt-1 text-sm">
                                        {__('Please wait a moment and try again.', 'iarf-network')}
                                    </p>
                                    <Button
                                        className="mt-3"
                                        size="sm"
                                        disabled={isFetching}
                                        onClick={() => void refetch()}
                                    >
                                        {__('Try again', 'iarf-network')}
                                    </Button>
                                </div>
                            )}
                            {pinnedActivity && viewState === 'feed' && (
                                <div className="border-b-2 border-gray-100 pb-2 mb-4">
                                    <ActivityItem
                                        item={pinnedActivity}
                                        invalidationKey={[
                                            'pinned-activity',
                                            'site',
                                            translationLanguage,
                                        ]}
                                        showGroupInfo={true}
                                        canPin={settings.is_site_admin}
                                        isPinned={true}
                                        pinContext={{ type: 'site' }}
                                    />
                                </div>
                            )}

                            {isLoading &&
                                activities.length === 0 &&
                                (pinnedActivity && viewState === 'feed' ? (
                                    <span role="status" aria-live="polite" className="sr-only">
                                        {__('Loading activity...', 'iarf-network')}
                                    </span>
                                ) : (
                                    <RouteLoading
                                        label={__('Loading activity...', 'iarf-network')}
                                    />
                                ))}

                            {activityGroups.map((group, index) => {
                                const item = group.activities[0];
                                const isExpanded = expandedActivityId === item.id;
                                const isCompact =
                                    viewState === 'feed' &&
                                    feedLayout === 'compact' &&
                                    item.type === 'activity_update';
                                return (
                                    <React.Fragment key={group.key}>
                                        {isCompact && !isExpanded ? (
                                            <CompactActivityCard
                                                item={item}
                                                globalThemes={globalThemes}
                                                showGroupInfo={true}
                                                onExpand={() => setExpandedActivityId(item.id)}
                                            />
                                        ) : (
                                            <div className="group/expanded-post relative">
                                                {isCompact && (
                                                    <ExpandedPostCollapseButton
                                                        onCollapse={() =>
                                                            setExpandedActivityId(null)
                                                        }
                                                    />
                                                )}
                                                <ActivityItem
                                                    item={item}
                                                    invalidationKey={['activity', tagParam]}
                                                    libraryActivityGroup={
                                                        group.isLibraryGroup
                                                            ? group.activities
                                                            : undefined
                                                    }
                                                    showGroupInfo={true}
                                                    canPin={settings.is_site_admin}
                                                    pinContext={{ type: 'site' }}
                                                    viewMode={
                                                        viewState === 'thread' ? 'forum' : 'feed'
                                                    }
                                                    topicLinkMode="relative"
                                                    themes={globalThemes}
                                                />
                                            </div>
                                        )}
                                        {/* On a phone the posts come first. */}
                                        {index === digestAfter && (
                                            <div className="lg:hidden">
                                                <NetworkDigestWidget />
                                            </div>
                                        )}
                                    </React.Fragment>
                                );
                            })}

                            {!isLoading &&
                                !isError &&
                                activities.length === 0 &&
                                !pinnedActivity && (
                                    <div className="bg-white border-2 border-dashed border-border rounded-xl p-12 text-center text-gray-500">
                                        <Icon name="stream" className="text-4xl mb-4 opacity-50" />
                                        <p className="text-lg font-medium text-gray-600">
                                            {__('No activity found.', 'iarf-network')}
                                        </p>
                                        <p className="text-sm">
                                            {__(
                                                'Try changing your filters or checking back later.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>
                                )}

                            {hasNextPage && (
                                <div className="mt-8 text-center">
                                    <Button
                                        onClick={() => fetchNextPage()}
                                        disabled={isFetchingNextPage}
                                        className="shadow-sm"
                                        variant="ghost"
                                        size="md"
                                        label={
                                            isFetchingNextPage
                                                ? __('Loading...', 'iarf-network')
                                                : __('Load More', 'iarf-network')
                                        }
                                    />
                                </div>
                            )}
                        </div>
                    )}

                    {(isComposerOpen || Boolean(restoredDraft)) && (
                        <React.Suspense fallback={null}>
                            <PostUpdateModal
                                onRestore={() => setIsPostModalOpen(true)}
                                isOpen={isComposerOpen}
                                onClose={() => {
                                    setIsPostModalOpen(false);
                                    setPreSelectedTheme(null);
                                    if (askedToPost) dropFromAddress('focus_post');
                                }}
                                onPost={createMutation.mutateAsync}
                                draftPlace="feed"
                                isPosting={createMutation.isPending}
                                type={askedToPost ? 'text' : postType}
                                showTopic={true}
                                hideThemeSelector={viewState === 'topics'}
                                themes={globalThemes}
                                defaultTheme={preSelectedTheme || themeParam || ''}
                                defaultTopic={topicParam || ''}
                                title={
                                    viewState === 'thread'
                                        ? sprintf(
                                              /* translators: %s: title of the discussion topic. */
                                              __('Post in "%s"', 'iarf-network'),
                                              topicParam,
                                          )
                                        : viewState === 'topics'
                                          ? sprintf(
                                                /* translators: %s: name of the discussion theme. */
                                                __('New Discussion in %s', 'iarf-network'),
                                                activeThemeLabel,
                                            )
                                          : __('Post Update', 'iarf-network')
                                }
                            />
                        </React.Suspense>
                    )}
                    <NetworkDigestSignupModal
                        isOpen={showDigestSignup}
                        onClose={() => dropFromAddress('digest')}
                    />
                </div>
            </div>
        </div>
    );
}
