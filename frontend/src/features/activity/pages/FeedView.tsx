import { __, sprintf } from '@/shared/i18n/wordpress';
import useActivityTranslationLanguage from '@/features/activity/hooks/useActivityTranslationLanguage';
import React, { useState, useMemo } from 'react';
import { useSearchParams } from 'react-router';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { uniqueActivities } from '@/features/activity/utils/activityList';
import { LoadFailed } from '@/shared/components/ui';
import api from '@/api';
import { useQuery } from '@tanstack/react-query';
import ActivityItem from '../components/ActivityItem';
import ForumSidebar from '../components/ForumSidebar';
import ComposerPrompt from '../components/ComposerPrompt';
import { FeedPhoneBar } from '../components/FeedToolbar';
import ForumBreadcrumbs from '../components/ForumBreadcrumbs';
import TopicList from '../components/TopicList';
import CollapsibleActivitySidebar from '../components/CollapsibleActivitySidebar';
import {
    NETWORK_QUERY_GC_TIME,
    NETWORK_QUERY_STALE_TIME,
    keepPreviousRouteData,
} from '@/shared/query/networkQueryPolicy';
import type { Activity, Theme } from '@/types';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import { useUndo } from '@/shared/context/undoContextState';
import { postActivityFromFeed, type FeedPostInput } from '../utils/activityCreateRequest';

const settings = window.IARF_Settings || { user_id: 0 };
const PostUpdateModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/shared/components/PostUpdateModal')),
);

type FeedPostType =
    | 'text'
    | 'image'
    | 'video'
    | 'link'
    | 'recommend'
    | 'recommend-article'
    | 'recommend-video'
    | 'poll';

interface FeedViewProps {
    tag?: string;
}

interface GlobalActivitySettings {
    forum_themes?: Theme[];
}

export default function FeedView({ tag }: FeedViewProps) {
    const translationLanguage = useActivityTranslationLanguage();
    const [searchParams, setSearchParams] = useSearchParams();

    const activeTheme = searchParams.get('theme') || null;
    const activeTopic = searchParams.get('topic') || null;
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

    const [isModalOpen, setIsModalOpen] = useState(false);
    const [postType, setPostType] = useState<FeedPostType>('text');
    const { restoredDraft } = useUndo();
    const queryClient = useQueryClient();

    const handleNavigate = (theme: string | null, topic: string | null) => {
        const newParams = new URLSearchParams(searchParams);
        if (theme) newParams.set('theme', theme);
        else newParams.delete('theme');
        if (topic) newParams.set('topic', topic);
        else newParams.delete('topic');
        setSearchParams(newParams);
    };

    const { data: globalSettings } = useQuery({
        queryKey: ['global-settings'],
        queryFn: () => api.get<GlobalActivitySettings>('iarf/v1/settings').then((res) => res.data),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    const globalThemes = globalSettings?.forum_themes || [];

    const viewState = activeTopic ? 'thread' : activeTheme ? 'topics' : 'feed';

    const {
        data: activityData,
        error: activityError,
        fetchNextPage: fetchNextActivity,
        hasNextPage: hasNextActivity,
        isFetching: isFetchingActivity,
        isFetchingNextPage: isFetchingNextActivity,
        isLoading: isLoadingActivity,
        isLoadingError: activityLoadFailed,
        refetch: refetchActivity,
    } = useInfiniteQuery({
        queryKey: ['tagged-activity', tag, activeTheme, activeTopic, translationLanguage],
        queryFn: ({ pageParam }) =>
            api
                .get<Activity[]>('buddypress/v1/activity', {
                    params: {
                        translation_language: translationLanguage,
                        tag: tag,
                        display_comments: 'threaded',
                        per_page: 20,
                        page: pageParam,
                        theme: activeTheme || undefined,
                        iarf_topic_title: activeTopic || undefined,
                    },
                })
                .then((res) => res.data),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages) =>
            lastPage.length === 20 ? allPages.length + 1 : undefined,
        enabled: !!tag && viewState !== 'topics',
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        placeholderData: keepPreviousRouteData,
    });

    // Memoize to prevent modal reset on parent re-renders
    const defaultTags = useMemo(() => (tag ? [tag] : []), [tag]);

    const createMutation = useMutation({
        // The post modal reports the failure and keeps the draft.
        meta: { showsOwnError: true },
        mutationFn: (data: FeedPostInput) =>
            postActivityFromFeed(api, data, { tag, activeTopic, activeTheme }),
        onSuccess: (_response, variables) => {
            if (activeTheme) {
                queryClient.invalidateQueries({
                    queryKey: ['global-topics', 'global', activeTheme],
                });
            }
            queryClient.invalidateQueries({ queryKey: ['activity'] });
            if (tag) {
                queryClient.invalidateQueries({ queryKey: ['tagged-activity', tag] });
            }

            // UX Improvement: Auto-navigate into the newly created topic
            const newTopicTitle = variables.title || activeTopic;
            if (newTopicTitle && viewState === 'topics') {
                handleNavigate(variables.theme || activeTheme, newTopicTitle);
            }
        },
    });

    const filteredActivity = useMemo(() => {
        const activity = uniqueActivities(activityData?.pages ?? []);
        if (!activeTopic) {
            return activity;
        }
        return activity.filter((item) => item.iarf_topic_title === activeTopic);
    }, [activeTopic, activityData]);

    if (!tag) {
        return (
            <div className="p-8 text-center text-red-500 bg-red-50 rounded-lg border border-red-200">
                {__('Error: No tag specified for this feed.', 'iarf-network')}
            </div>
        );
    }

    const activeThemeObj = globalThemes.find((t) => t.slug === activeTheme);
    const themeLabel =
        activeTheme === 'general'
            ? __('General', 'iarf-network')
            : activeThemeObj?.label || __('All Activity', 'iarf-network');

    let postPlaceholder = __('Post an update...', 'iarf-network');
    if (viewState === 'topics')
        postPlaceholder = sprintf(
            /* translators: %s: name of the discussion theme. */
            __('Start a new discussion in %s...', 'iarf-network'),
            themeLabel,
        );
    if (viewState === 'thread')
        postPlaceholder = sprintf(
            /* translators: %s: title of the discussion topic. */
            __('Reply to "%s"...', 'iarf-network'),
            activeTopic,
        );

    return (
        <div className="flex flex-col lg:flex-row lg:gap-8 relative items-start">
            <FeedPhoneBar
                view={activeTopic || themeLabel}
                onBrowse={() => setMobileMenuOpen(true)}
            />

            {/* Sidebar */}
            <CollapsibleActivitySidebar>
                <ForumSidebar
                    contextType="global"
                    globalThemes={globalThemes}
                    activeTheme={activeTheme}
                    onSelect={(theme) => handleNavigate(theme, null)}
                    isOpen={mobileMenuOpen}
                    onClose={() => setMobileMenuOpen(false)}
                />
            </CollapsibleActivitySidebar>

            {/* Main Content Area */}
            <div className="flex-1 w-full min-w-0">
                <ForumBreadcrumbs
                    activeTheme={activeTheme}
                    activeTopic={activeTopic}
                    themes={globalThemes}
                    onNavigate={handleNavigate}
                    rootLabel={__('Global Activity', 'iarf-network')}
                />

                {viewState !== 'thread' && (
                    <ComposerPrompt
                        prompt={postPlaceholder}
                        onOpen={(kind) => {
                            setPostType(kind);
                            setIsModalOpen(true);
                        }}
                        polls
                        recommendations
                    />
                )}

                {/* VIEW 1: TOPIC LIST */}
                {viewState === 'topics' && (
                    <TopicList
                        theme={activeTheme}
                        onSelectTopic={(title) => handleNavigate(activeTheme, title)}
                        onNewTopic={() => {
                            setPostType('text');
                            setIsModalOpen(true);
                        }}
                        canAdmin={settings.is_site_admin}
                        themes={globalThemes}
                    />
                )}

                {/* VIEW 2 & 3: FEED or SINGLE THREAD */}
                {viewState !== 'topics' && (
                    <div className="space-y-6">
                        {isLoadingActivity && (
                            <div className="flex justify-center py-10">
                                <div className="animate-spin rounded-full h-8 w-8 border-2 border-gray-200 border-t-blue-600"></div>
                            </div>
                        )}
                        {filteredActivity.map((item) => {
                            return (
                                <ActivityItem
                                    key={item.id}
                                    item={item}
                                    invalidationKey={['tagged-activity', tag]}
                                    viewMode={viewState === 'thread' ? 'forum' : 'feed'}
                                    showGroupInfo={false}
                                    topicLinkMode="relative"
                                />
                            );
                        })}
                        {activityLoadFailed && (
                            <LoadFailed
                                query={{
                                    error: activityError,
                                    isFetching: isFetchingActivity,
                                    refetch: refetchActivity,
                                }}
                            />
                        )}
                        {activeTopic &&
                            filteredActivity.length === 0 &&
                            !isLoadingActivity &&
                            !activityLoadFailed && (
                                <div className="text-center py-16 bg-gray-50 rounded-xl border-2 border-dashed border-gray-200 text-gray-500">
                                    {__('No posts in this topic yet.', 'iarf-network')}
                                </div>
                            )}
                        {hasNextActivity && (
                            <button
                                type="button"
                                onClick={() => fetchNextActivity()}
                                disabled={isFetchingNextActivity}
                                className="w-full text-center py-4 font-bold text-primary"
                            >
                                {__('Load More', 'iarf-network')}
                            </button>
                        )}
                    </div>
                )}
            </div>

            {(isModalOpen || Boolean(restoredDraft)) && (
                <React.Suspense fallback={null}>
                    <PostUpdateModal
                        onRestore={() => setIsModalOpen(true)}
                        isOpen={isModalOpen}
                        onClose={() => setIsModalOpen(false)}
                        onPost={(data: FeedPostInput) => createMutation.mutateAsync(data)}
                        draftPlace={tag ? `tag:${tag}` : 'feed'}
                        isPosting={createMutation.isPending}
                        type={postType}
                        title={
                            viewState === 'thread'
                                ? sprintf(
                                      /* translators: %s: title of the discussion topic. */
                                      __('Post in "%s"', 'iarf-network'),
                                      activeTopic || '',
                                  )
                                : viewState === 'topics'
                                  ? sprintf(
                                        /* translators: %s: name of the discussion theme. */
                                        __('New Discussion in %s', 'iarf-network'),
                                        themeLabel,
                                    )
                                  : __('Post Update', 'iarf-network')
                        }
                        showTopic={viewState === 'feed' || viewState === 'topics'}
                        hideThemeSelector={viewState === 'topics'}
                        defaultTags={defaultTags}
                        defaultTheme={activeTheme || ''}
                        defaultTopic={activeTopic || ''}
                        themes={globalThemes}
                    />
                </React.Suspense>
            )}
        </div>
    );
}
