import useReport, { mayReport } from '@/features/reports/useReport';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { interpolate } from '@/shared/i18n/interpolate';
import useActivityTranslationLanguage from '../hooks/useActivityTranslationLanguage';
import useActivityLike from '../hooks/useActivityLike';
import { refreshActivityThread } from '../utils/activityUpdates';
import { isRecentlyBumped } from '../utils/activityRecency';
import { activityTranslatedHtml, activityTranslatedTitle } from '../utils/activityTranslation';
import ActivityTranslationNotice from './ActivityTranslationNotice';
import { extractActivityVideos } from '@/shared/utils/activityVideo';
import { confirmDialog, toast } from '@/shared/feedback';
import React, { useState, useMemo, useRef } from 'react';
import { useMutation, useQueryClient, useQuery } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import api, {
    getActivityPoll,
    getActivityTopics,
    getNotificationPrefs,
    moveFlattenActivity,
    setPinnedActivity,
    toggleActivitySubscription,
    updateNotificationPrefs,
    type ActivityPoll,
} from '@/api';
import { flattenActivityComments, getActivityReplyCount } from '@/shared/utils/flattenThreads';
import Lightbox from '@/shared/components/Lightbox';
import useImpressions from '@/shared/hooks/useImpressions';

import { processContent, rewriteLinks } from './activityUtils';
import { activityActor, activityHeadline } from './activityHeadline';
import ActivityHeader from './ActivityHeader';
import ActivityContent from './ActivityContent';
import ActivityActions from './ActivityActions';
import ActivityActionButton from './ActivityActionButton';
import ActivityThread, { type ActivityCommentViewMode } from './ActivityThread';
import ActivityMoveModal from './ActivityMoveModal';
import useActivityCardAssets from '../hooks/useActivityCardAssets';
import type { Activity, ActivityAttachment, Theme } from '@/types';
import {
    fetchStoredActivityText,
    type ActivityEditBody,
    type ActivityEditFormValues,
} from '../utils/activityEditPayload';
import { hasActivityCardShortcode } from '../utils/activityCardShortcode';
import { storedTextForEditor } from '../utils/storedTextForEditor';
import { postActivityEdit, postActivityReply } from '../utils/activityCreateRequest';
import type { ReplyRequest } from '@/shared/drafts/replyDraft';
import Icon from '../../../shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';

const ActivityEditModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('./ActivityEditModal')),
);
const ActivityReplyForm = React.lazy(() =>
    loadChunkWithRecovery(() => import('./ActivityReplyForm')),
);
const FocusReplyModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/shared/components/FocusReplyModal')),
);
const PostUpdateModal = React.lazy(() =>
    loadChunkWithRecovery(() => import('@/shared/components/PostUpdateModal')),
);
const ShareModal = React.lazy(() => loadChunkWithRecovery(() => import('./ShareModal')));

const ActivityInteractionFallback = () => (
    <div className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-500">
        {__('Loading editor...', 'iarf-network')}
    </div>
);

export interface ActivityItemProps {
    item: Activity;
    invalidationKey: unknown[];
    libraryActivityGroup?: Activity[];
    level?: number;
    viewMode?: 'feed' | 'forum';
    showGroupInfo?: boolean;
    canPin?: boolean;
    isPinned?: boolean;
    pinContext?: { type?: string; groupId?: number };
    topicLinkMode?: 'group' | 'relative';
    rootItem?: Activity | null;
    isFlatView?: boolean;
    themes?: Theme[];
    /** Hides reply, like and poll voting, for a course reader who may not take part. */
    readOnly?: boolean;
}

const settings = window.IARF_Settings || { user_id: 0, user_avatar: '' };
const CURRENT_USER_ID = parseInt(String(settings.user_id), 10);
const ROOT = settings.app_root || '/network';
const MAX_INDENT_LEVEL = 3;

type PollEditData = Activity & { poll: ActivityPoll };

export default function ActivityItem({
    item,
    invalidationKey,
    libraryActivityGroup = [],
    level = 0,
    viewMode = 'feed',
    showGroupInfo = true,
    canPin = false,
    isPinned = false,
    pinContext = {},
    topicLinkMode = 'group',
    rootItem = null,
    isFlatView = false,
    themes = [],
    readOnly = false,
}: ActivityItemProps) {
    const queryClient = useQueryClient();
    const itemRef = useRef<HTMLDivElement>(null);
    const translationLanguage = useActivityTranslationLanguage();
    const [showOriginal, setShowOriginal] = useState(false);

    useImpressions(level === 0 ? itemRef : { current: null }, item.id);
    useActivityCardAssets(item);
    const imageStyle = window.IARF_Settings?.feed_image_style || 'full';
    const [isReplying, setIsReplying] = useState(false);
    const [isShareModalOpen, setIsShareModalOpen] = useState(false);
    const [isBottomReplyOpen, setIsBottomReplyOpen] = useState(false);
    const [isFocusMode, setIsFocusMode] = useState(false);
    const [replyContextItem, setReplyContextItem] = useState<Activity | null>(null);
    const [isEditing, setIsEditing] = useState(false);
    // The body the editor opened with. Null when no body is offered: a card, or someone who is not the author.
    const [editBody, setEditBody] = useState<ActivityEditBody | null>(null);
    const [bodyLocked, setBodyLocked] = useState(false);
    const [pollEditData, setPollEditData] = useState<PollEditData | null>(null);
    const [subscriptionOverride, setSubscriptionOverride] = useState<boolean | null>(null);
    const isSubscribed = subscriptionOverride ?? Boolean(item.is_subscribed);

    const [isMoving, setIsMoving] = useState<boolean>(false);
    const [moveTopic, setMoveTopic] = useState<string>('');

    const handleTopicChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        setMoveTopic(e.target.value);
    };

    const groupId = item.primary_item_id || item.item_id || 0;

    const { data: groupTopics } = useQuery({
        queryKey: ['topics-autocomplete', item.component, groupId],
        queryFn: () =>
            getActivityTopics('all', item.component === 'groups' && groupId ? groupId : null, 100),
        enabled: isMoving && !!item.component,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const topicTitles = useMemo(
        () => [
            ...new Set(Array.isArray(groupTopics) ? groupTopics.map((topic) => topic.title) : []),
        ],
        [groupTopics],
    );

    const { data: prefs } = useQuery({
        queryKey: ['notification-prefs'],
        queryFn: () => getNotificationPrefs(),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        enabled: level === 0,
    });

    const [viewModeOverride, setViewModeOverride] = useState<ActivityCommentViewMode | null>(null);
    const localViewMode = viewModeOverride ?? prefs?.comment_view_mode ?? 'flat';
    // A forum thread is always read flat; the saved Flat or Tree choice applies to feeds.
    const effectiveViewMode: ActivityCommentViewMode =
        viewMode === 'forum' ? 'flat' : localViewMode;

    const prefMutation = useMutation({
        mutationFn: (mode: ActivityCommentViewMode) =>
            updateNotificationPrefs({ comment_view_mode: mode }),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['notification-prefs'] }),
    });

    const handleViewModeChange = (mode: ActivityCommentViewMode) => {
        setViewModeOverride(mode);
        prefMutation.mutate(mode);
    };

    const [lightboxState, setLightboxState] = useState<{
        isOpen: boolean;
        index: number;
        images: ActivityAttachment[];
    }>({ isOpen: false, index: 0, images: [] });

    const commentsToRender = useMemo(() => {
        if (!item.comments || item.comments.length === 0) return [];
        if (effectiveViewMode === 'threaded' && level === 0) {
            return item.comments;
        }
        if (level === 0) {
            return flattenActivityComments(item.comments, {
                name: item.user_name || item.name || 'Member',
                slug: item.user_nicename || item.id,
                id: item.id,
            });
        }
        return item.comments || [];
    }, [
        item.comments,
        effectiveViewMode,
        level,
        item.user_name,
        item.name,
        item.user_nicename,
        item.id,
    ]);
    const replyCount = useMemo(() => getActivityReplyCount(item), [item]);

    const [editAttachments, setEditAttachments] = useState<ActivityAttachment[]>([]);

    let rawContent = '';
    if (item.content && typeof item.content === 'object' && item.content.rendered) {
        rawContent = item.content.rendered;
    } else if (typeof item.content === 'string') {
        rawContent = item.content;
    }

    const translatedHtml = activityTranslatedHtml(item, translationLanguage);
    const displayedHtml =
        translatedHtml !== undefined && !showOriginal ? translatedHtml : rawContent;
    const showingTranslation = translatedHtml !== undefined && !showOriginal;
    const translatedTitle = activityTranslatedTitle(item, translationLanguage);
    const showingTranslatedTitle = translatedTitle !== undefined && !showOriginal;
    const translationNotice =
        translatedHtml !== undefined ? (
            <ActivityTranslationNotice
                showOriginal={showOriginal}
                onToggle={() => setShowOriginal((value) => !value)}
                activityId={Number(item.id) || 0}
                language={translationLanguage ?? ''}
                suggestible={item.content_translation?.suggestible === true}
            />
        ) : null;

    const processedContentBlocks = useMemo(() => {
        const rewritten = rewriteLinks(displayedHtml);
        return processContent(rewritten);
    }, [displayedHtml]);

    const originalDateString = item.iarf_created_at || item.date || item.date_recorded;
    const dateObj = new Date(originalDateString || Number.NaN);
    const bumpedDateString = item.date || item.date_recorded || originalDateString;
    const bumpedDateObj = bumpedDateString ? new Date(bumpedDateString) : dateObj;
    // Read once when the card appears, so that a render does not depend on the clock.
    const [shownAt] = useState(() => Date.now());
    const isBumped = isRecentlyBumped(dateObj.getTime(), bumpedDateObj.getTime(), shownAt);
    const dateFormatted = isNaN(dateObj.getTime())
        ? __('Recently', 'iarf-network')
        : dateObj.toLocaleString(displayLocale(), { dateStyle: 'medium', timeStyle: 'short' });
    const dateShort = isNaN(dateObj.getTime())
        ? __('Recently', 'iarf-network')
        : dateObj.toLocaleString(displayLocale(), { dateStyle: 'short', timeStyle: 'short' });
    const avatarUrl = item.user_avatar?.full || item.user_avatar?.thumb || '';

    const editForm = useForm<ActivityEditFormValues>({
        defaultValues: {
            content: rawContent,
            topic: item.iarf_topic_title || '',
            tags: item.iarf_activity_tags ? item.iarf_activity_tags.join(', ') : '',
        },
    });

    // The editor opens with the stored text, never with the rendered HTML.
    const startEditing = (storedText: string) => {
        const videoDraft = extractActivityVideos(storedTextForEditor(storedText));
        const cardPost = hasActivityCardShortcode(storedText);
        editForm.reset({
            content: videoDraft.content,
            videoUrls: videoDraft.videoUrls,
            topic: item.iarf_topic_title || '',
            tags: item.iarf_activity_tags ? item.iarf_activity_tags.join(', ') : '',
            theme: item.iarf_theme || '',
        });
        setEditBody(
            cardPost ? null : { content: videoDraft.content, videoUrls: videoDraft.videoUrls },
        );
        setBodyLocked(cardPost);
        setEditAttachments(item.iarf_attachments || []);
        setIsEditing(true);
    };

    const isAuthor = Number(item.user_id) === CURRENT_USER_ID;
    const canAdmin = canPin || Boolean(settings.is_site_admin);
    const themeObj = themes?.find((t) => t.slug === item.iarf_theme);
    const canDelete = isAuthor || canAdmin;
    const canEditMeta = isAuthor || (canAdmin && level === 0 && item.type !== 'activity_comment');

    const canShare =
        item.type !== 'activity_comment' &&
        !(item.component === 'groups' && item.hide_sitewide && !isAuthor);

    const isLiked = Boolean(item.favorited);
    const { startReport, reportDialog } = useReport({
        type: 'reply',
        id: item.id,
        inGroup: (rootItem || item).component === 'groups',
    });

    const likeItem = useActivityLike(item, (rootItem || item).id);

    const deleteMutation = useMutation({
        mutationFn: () => api.delete(`buddypress/v1/activity/${item.id}`),
        onSuccess: () =>
            queryClient.invalidateQueries({
                predicate: (query) => /activity|thread|topic/.test(String(query.queryKey[0])),
            }),
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not delete this reply.', 'iarf-network')),
            ),
    });

    const pinMutation = useMutation({
        mutationFn: () =>
            setPinnedActivity(
                isPinned ? 0 : item.id,
                pinContext.type || 'site',
                pinContext.groupId,
            ),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: invalidationKey });
            queryClient.invalidateQueries({ queryKey: ['pinned-activity'] });
        },
        onError: () => toast.error(__('Failed to pin/unpin activity', 'iarf-network')),
    });

    const subscribeMutation = useMutation({
        mutationFn: () => toggleActivitySubscription(item.id),
        onSuccess: (data) => {
            setSubscriptionOverride(Boolean(data.is_subscribed));
        },
        onError: () => toast.error(__('Failed to toggle subscription', 'iarf-network')),
    });

    const moveFlattenMutation = useMutation({
        mutationFn: () => moveFlattenActivity(item.id, moveTopic, true),
        onSuccess: () => {
            setIsMoving(false);
            queryClient.invalidateQueries({ queryKey: ['activity'] });
            queryClient.invalidateQueries({ queryKey: ['group-activity'] });
            queryClient.invalidateQueries({ queryKey: ['group-topics'] });
            queryClient.invalidateQueries({ queryKey: ['global-topics'] });
            queryClient.invalidateQueries({ queryKey: ['single-activity'] });
            queryClient.invalidateQueries({ queryKey: ['activity'], exact: false });
            toast.success(__('Thread moved successfully.', 'iarf-network'));
        },
        onError: (error) =>
            toast.error(
                sprintf(
                    /* translators: %s: the reason the thread could not be moved. */
                    __('Move failed: %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Could not move the thread', 'iarf-network')),
                ),
            ),
    });

    const { data: availableThemes } = useQuery({
        queryKey: ['available-themes', item.component, groupId],
        queryFn: async () => {
            if (item.component === 'groups' && groupId) {
                const res = await api.get(`iarf/v1/groups/${groupId}/settings`);
                return res.data.iarf_settings?.forum_themes || [];
            } else {
                const res = await api.get(`iarf/v1/admin/settings/global`);
                return res.data.forum_themes || [];
            }
        },
        enabled: isMoving || isEditing,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const notifyAllMutation = useMutation({
        mutationFn: () =>
            api.post(`iarf/v1/activity/${item.id}/notify-all`, { enabled: !item.is_notify_all }),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: invalidationKey }),
        onError: () => toast.error(__('Failed to toggle Notify All', 'iarf-network')),
    });

    const removeAttachment = (index: number) => {
        setEditAttachments((previous) =>
            previous.filter((_, attachmentIndex) => attachmentIndex !== index),
        );
    };

    const handleReplySuccess = () => {
        setIsReplying(false);
        setIsBottomReplyOpen(false);
        setIsFocusMode(false);
        setReplyContextItem(null);
    };

    const handleReplyClick = () => {
        setIsReplying(!isReplying);
        setReplyContextItem(item);
    };

    const focusRootItem = rootItem || item;
    const focusReplyMutation = useMutation({
        mutationFn: (request: ReplyRequest & { idempotencyKey: string }) =>
            postActivityReply(api, request),
        onSuccess: (_result, variables) => {
            void refreshActivityThread(api, queryClient, variables.rootId, translationLanguage);
            handleReplySuccess();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to post reply.', 'iarf-network'))),
    });

    const onEdit = (data: ActivityEditFormValues) => {
        return postActivityEdit(api, item.id, {
            data,
            isAuthor,
            isComment: item.type === 'activity_comment',
            initialBody: editBody ?? undefined,
            editAttachments,
            includePoll: Boolean(pollEditData),
            initialTopic: item.iarf_topic_title || '',
        })
            .then(() => {
                setIsEditing(false);
                setPollEditData(null);
                void refreshActivityThread(api, queryClient, focusRootItem.id, translationLanguage);
                if (pollEditData) {
                    queryClient.invalidateQueries({
                        queryKey: ['activity-poll', item.iarf_poll_id],
                    });
                }
            })
            .catch((error: unknown) => {
                if (pollEditData) throw error;
                toast.error(
                    getApiErrorMessage(error, __('Failed to update activity.', 'iarf-network')),
                );
            });
    };

    const handleEditClick = async () => {
        // Only the author edits the text, so only the author's editor opens the stored text.
        let storedText = '';
        if (isAuthor) {
            try {
                storedText = await fetchStoredActivityText(api, item.id);
            } catch (e) {
                console.error(e);
                toast.error(__('Could not open this post for editing.', 'iarf-network'));
                return;
            }
        }
        if (isAuthor && item.type === 'iarf_poll' && item.iarf_poll_id) {
            try {
                const poll = await getActivityPoll(item.iarf_poll_id);
                if (poll.total_votes > 0) {
                    toast.warning(
                        __('Cannot edit poll: Votes have already been cast.', 'iarf-network'),
                    );
                    return;
                }
                setPollEditData({
                    ...item,
                    poll: poll,
                });
                startEditing(storedText);
            } catch (e) {
                console.error(e);
                toast.error(__('Failed to load poll data for editing', 'iarf-network'));
            }
        } else {
            startEditing(storedText);
        }
    };

    const handleCopyLink = () => {
        // Every post has its own page; a reply shape without `link` (older pinned replies)
        // still copies that address rather than doing nothing.
        const link =
            item.link || new URL(`${ROOT}/activity/${item.id}/`, window.location.origin).href;
        if (link) {
            navigator.clipboard
                .writeText(link)
                .then(() => {
                    toast.success(__('Link copied to clipboard', 'iarf-network'));
                })
                .catch((err) => console.error('Failed to copy link', err));
        }
    };

    const handleScrollToContext = (e: React.MouseEvent, contextId: string | number) => {
        e.preventDefault();
        e.stopPropagation();
        const el = document.getElementById(`activity-${contextId}`);
        if (el) {
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            el.classList.add('ring-2', 'ring-primary', 'ring-offset-2');
            setTimeout(() => el.classList.remove('ring-2', 'ring-primary', 'ring-offset-2'), 2000);
        }
    };

    const openLightbox = (images: ActivityAttachment[], index = 0) => {
        setLightboxState({
            isOpen: true,
            images: images,
            index: index,
        });
    };

    const headline = activityHeadline(item, showGroupInfo, ROOT);
    const isLibraryItem = item.type.startsWith('new_library_');
    const isRichType = [
        'new_scheduling_poll',
        'new_course',
        'activity_share',
        'new_group_meeting',
        'new_blog_post',
        'pandatask_board_activity',
    ].includes(item.type);

    // --- ROOT ITEM RENDER ---
    if (level === 0) {
        const showThreadLine = commentsToRender.length > 0 || isReplying || isBottomReplyOpen;

        return (
            <div
                id={`activity-${item.id}`}
                ref={itemRef}
                className={`bg-white border border-gray-200 rounded-xl p-3 sm:p-6 shadow-sm hover:shadow-md transition-all mb-4 sm:mb-6 animate-fade-in group/card activity-type-${item.type} ${isPinned ? 'ring-2 ring-primary/20 bg-blue-50/10' : ''} relative isolate`}
            >
                <div>
                    {showThreadLine && effectiveViewMode === 'flat' && (
                        <div
                            className="hidden md:block absolute left-[2.25rem] sm:left-[3rem] top-[2.5rem] sm:top-[3rem] bottom-6 w-0.5 bg-gray-200 z-0"
                            aria-hidden="true"
                        ></div>
                    )}

                    <ActivityHeader
                        item={item}
                        avatarUrl={avatarUrl}
                        themeObj={themeObj}
                        topicTitle={showingTranslatedTitle ? translatedTitle : undefined}
                        topicTitleLanguage={
                            showingTranslatedTitle ? item.content_translation?.language : undefined
                        }
                        topicLinkMode={topicLinkMode}
                        headline={headline}
                        dateFormatted={dateFormatted}
                        isBumped={isBumped}
                        showGroupInfo={showGroupInfo}
                        isPinned={isPinned}
                        libraryActivityCount={libraryActivityGroup.length}
                        ROOT={ROOT}
                    />

                    <div className={viewMode === 'forum' ? 'mt-3 sm:pl-16' : 'mt-2 sm:pl-16'}>
                        {isEditing && !pollEditData ? (
                            <React.Suspense fallback={<ActivityInteractionFallback />}>
                                <ActivityEditModal
                                    item={item}
                                    editForm={editForm}
                                    onEdit={onEdit}
                                    setIsEditing={setIsEditing}
                                    canAdmin={canAdmin}
                                    isAuthor={isAuthor}
                                    availableThemes={availableThemes}
                                    editAttachments={editAttachments}
                                    setEditAttachments={setEditAttachments}
                                    removeAttachment={removeAttachment}
                                    bodyLocked={bodyLocked}
                                    isComment={false}
                                />
                            </React.Suspense>
                        ) : (
                            !isEditing && (
                                <div>
                                    {translationNotice}
                                    <ActivityContent
                                        item={item}
                                        isLibraryItem={isLibraryItem}
                                        libraryActivityGroup={libraryActivityGroup}
                                        isRichType={isRichType}
                                        bodyLanguage={
                                            showingTranslation
                                                ? item.content_translation?.language
                                                : undefined
                                        }
                                        processedContentBlocks={processedContentBlocks}
                                        openLightbox={openLightbox}
                                        imageStyle={imageStyle}
                                        ROOT={ROOT}
                                        readOnly={readOnly}
                                    />
                                </div>
                            )
                        )}

                        <ActivityActions
                            item={item}
                            readOnly={readOnly}
                            isLiked={isLiked}
                            isSubscribed={isSubscribed}
                            isPinned={isPinned}
                            canEditMeta={canEditMeta}
                            canPin={canPin}
                            canDelete={canDelete}
                            canMove={Boolean(item.iarf_can_move)}
                            canShare={canShare}
                            commentCount={replyCount}
                            level={level}
                            onLike={likeItem}
                            subscribeMutation={subscribeMutation}
                            pinMutation={pinMutation}
                            notifyAllMutation={notifyAllMutation}
                            deleteMutation={deleteMutation}
                            handleReplyClick={handleReplyClick}
                            handleCopyLink={handleCopyLink}
                            handleEditClick={handleEditClick}
                            onShareClick={() => setIsShareModalOpen(true)}
                            setIsMoving={setIsMoving}
                            isMoving={isMoving}
                        />

                        {isMoving && (
                            <ActivityMoveModal
                                onClose={() => setIsMoving(false)}
                                topic={moveTopic}
                                onTopicChange={handleTopicChange}
                                topics={topicTitles}
                                move={moveFlattenMutation}
                            />
                        )}

                        {isShareModalOpen && (
                            <React.Suspense fallback={null}>
                                <ShareModal
                                    originalId={item.id}
                                    onClose={() => setIsShareModalOpen(false)}
                                />
                            </React.Suspense>
                        )}
                    </div>
                    <ActivityThread
                        item={item}
                        readOnly={readOnly}
                        commentsToRender={commentsToRender}
                        localViewMode={effectiveViewMode}
                        viewMode={viewMode}
                        handleViewModeChange={handleViewModeChange}
                        isReplying={isReplying}
                        replyContextItem={replyContextItem}
                        setIsFocusMode={setIsFocusMode}
                        isFocusMode={isFocusMode}
                        handleReplySuccess={handleReplySuccess}
                        setIsReplying={setIsReplying}
                        isBottomReplyOpen={isBottomReplyOpen}
                        setIsBottomReplyOpen={setIsBottomReplyOpen}
                        settings={settings}
                        renderComment={(comment: Activity) => (
                            <ActivityItem
                                canPin={canAdmin}
                                key={comment.id}
                                item={comment}
                                invalidationKey={invalidationKey}
                                level={1}
                                showGroupInfo={showGroupInfo}
                                rootItem={item}
                                isFlatView={effectiveViewMode === 'flat'}
                                themes={themes}
                                viewMode={viewMode}
                                readOnly={readOnly}
                            />
                        )}
                    />

                    {pollEditData && (
                        <React.Suspense fallback={null}>
                            <PostUpdateModal
                                isOpen={isEditing && !!pollEditData}
                                onClose={() => {
                                    setIsEditing(false);
                                    setPollEditData(null);
                                }}
                                onPost={onEdit}
                                title={__('Edit Poll', 'iarf-network')}
                                type="poll"
                                showTopic={true}
                                themes={availableThemes}
                                initialData={pollEditData}
                            />
                        </React.Suspense>
                    )}
                </div>
                {lightboxState.isOpen && (
                    <Lightbox
                        images={lightboxState.images}
                        initialIndex={lightboxState.index}
                        onClose={() => setLightboxState({ ...lightboxState, isOpen: false })}
                    />
                )}
                {isFocusMode && (
                    <React.Suspense fallback={null}>
                        <FocusReplyModal
                            canModerate={canAdmin}
                            isOpen={true}
                            onClose={() => setIsFocusMode(false)}
                            rootItem={focusRootItem}
                            replyingToItem={null}
                            onReplySubmit={(request) => focusReplyMutation.mutateAsync(request)}
                            isSending={focusReplyMutation.isPending}
                        />
                    </React.Suspense>
                )}
            </div>
        );
    }

    // --- COMMENT ITEM RENDER ---
    const isDeep = level > MAX_INDENT_LEVEL;
    const indentClass =
        !isFlatView && level > 1
            ? isDeep
                ? 'mt-3 pt-3 border-t border-gray-100/50'
                : 'ml-4 sm:ml-8 border-l-2 border-gray-100 pl-4'
            : '';

    const containerClass = isFlatView
        ? 'flex flex-col gap-0 w-full border-b border-gray-50 last:border-0 pt-4 pb-4 activity-thread-flat'
        : `flex flex-col gap-2 w-full pt-2 pb-2 ${indentClass}`;

    const avatarSizeClass = isFlatView ? 'w-12 h-12' : 'w-8 h-8';
    const iconSizeClass = isFlatView ? 'text-xl' : 'text-xs';

    return (
        <div className={containerClass} id={`activity-${item.id}`}>
            {isFlatView && item.reply_context && item.reply_context.id !== rootItem?.id && (
                <div
                    className={`activity-reply-context flex items-center gap-1.5 text-xs text-gray-500 mb-2 ${viewMode === 'forum' ? 'sm:ml-0' : 'sm:ml-[4rem]'} bg-gray-50 p-2 rounded-lg border border-gray-200`}
                >
                    <Icon name="share" className="scale-y-[-1] text-[10px] text-gray-400" />
                    <span>
                        {interpolate(__('Replying to <name/>', 'iarf-network'), {
                            name: <strong>{item.reply_context.name}</strong>,
                        })}
                    </span>
                    {item.reply_context.snippet && (
                        <span className="text-gray-500 italic truncate max-w-xs block sm:inline">
                            "{item.reply_context.snippet}"
                        </span>
                    )}
                    <button
                        onClick={(event) => {
                            if (item.reply_context) {
                                handleScrollToContext(event, item.reply_context.id);
                            }
                        }}
                        className="ml-auto text-xs font-bold text-primary hover:underline bg-transparent border-none p-0 cursor-pointer"
                    >
                        {__('View', 'iarf-network')}
                    </button>
                </div>
            )}

            <div className="group/comment relative z-10 w-full">
                <div className="flex items-center gap-3 mb-2 sm:hidden">
                    <div className="flex-shrink-0">
                        {avatarUrl && !avatarUrl.includes('mystery-man') ? (
                            <img
                                src={avatarUrl}
                                className={`${avatarSizeClass} rounded-full border border-gray-200 bg-white object-cover`}
                                alt=""
                            />
                        ) : (
                            <div
                                className={`${avatarSizeClass} rounded-full border border-gray-200 bg-gray-100 flex items-center justify-center text-gray-600`}
                            >
                                <Icon name="user" className={`${iconSizeClass}`} />
                            </div>
                        )}
                    </div>
                    <div className="flex-1 flex flex-col justify-center">
                        <span className="text-sm font-bold text-gray-900 leading-tight">
                            {activityActor(item, ROOT)}
                        </span>
                        <span className="text-xs text-gray-500 leading-tight">{dateShort}</span>
                    </div>
                </div>

                <div className="flex gap-3 sm:gap-4">
                    <div className="flex-shrink-0 hidden sm:block">
                        {avatarUrl && !avatarUrl.includes('mystery-man') ? (
                            <img
                                src={avatarUrl}
                                className={`${avatarSizeClass} rounded-full border border-gray-200 bg-white object-cover`}
                                alt=""
                            />
                        ) : (
                            <div
                                className={`${avatarSizeClass} rounded-full border border-gray-200 bg-gray-100 flex items-center justify-center text-gray-600`}
                            >
                                <Icon name="user" className={`${iconSizeClass}`} />
                            </div>
                        )}
                    </div>

                    <div className="flex-1 min-w-0 bg-gray-50 border border-gray-200 rounded-lg p-3 relative hover:bg-gray-100 hover:border-gray-300 transition-colors w-full">
                        <div className="hidden sm:flex justify-between items-baseline mb-1">
                            <span className="text-sm font-bold text-gray-900">
                                {activityActor(item, ROOT)}
                            </span>
                            <span className="text-xs text-gray-500">{dateShort}</span>
                        </div>

                        {isEditing ? (
                            <React.Suspense fallback={<ActivityInteractionFallback />}>
                                <ActivityEditModal
                                    item={item}
                                    editForm={editForm}
                                    onEdit={onEdit}
                                    setIsEditing={setIsEditing}
                                    canAdmin={canAdmin}
                                    isAuthor={isAuthor}
                                    availableThemes={availableThemes}
                                    editAttachments={editAttachments}
                                    setEditAttachments={setEditAttachments}
                                    removeAttachment={removeAttachment}
                                    bodyLocked={bodyLocked}
                                    isComment={true}
                                />
                            </React.Suspense>
                        ) : (
                            <div>
                                {translationNotice}
                                <ActivityContent
                                    item={item}
                                    isLibraryItem={isLibraryItem}
                                    isRichType={isRichType}
                                    bodyLanguage={
                                        showingTranslation
                                            ? item.content_translation?.language
                                            : undefined
                                    }
                                    processedContentBlocks={processedContentBlocks}
                                    openLightbox={openLightbox}
                                    imageStyle={imageStyle}
                                    ROOT={ROOT}
                                    readOnly={readOnly}
                                />
                            </div>
                        )}

                        {/* Actions for Comment */}
                        <div className="activity-action-bar activity-action-bar--comment">
                            {!readOnly && (
                                <>
                                    <ActivityActionButton
                                        icon="reply"
                                        label={__('Reply', 'iarf-network')}
                                        onClick={handleReplyClick}
                                    />
                                    <ActivityActionButton
                                        icon={isLiked ? 'heart' : 'thumbs-up'}
                                        label={
                                            isLiked
                                                ? __('Liked', 'iarf-network')
                                                : __('Like', 'iarf-network')
                                        }
                                        count={item.favorite_count || undefined}
                                        onClick={likeItem}
                                        variant={isLiked ? 'liked' : 'default'}
                                        aria-pressed={isLiked}
                                        title={
                                            isLiked
                                                ? __('Unlike', 'iarf-network')
                                                : __('Like', 'iarf-network')
                                        }
                                    />
                                </>
                            )}
                            <ActivityActionButton
                                icon="link"
                                label={__('Copy', 'iarf-network')}
                                onClick={handleCopyLink}
                                title={__('Copy link', 'iarf-network')}
                            />
                            {isAuthor && (
                                <ActivityActionButton
                                    icon="pen"
                                    label={__('Edit', 'iarf-network')}
                                    onClick={() => {
                                        if (isEditing) {
                                            setIsEditing(false);
                                        } else {
                                            void handleEditClick();
                                        }
                                    }}
                                />
                            )}
                            {mayReport(Number(item.user_id)) && (
                                <ActivityActionButton
                                    icon="flag"
                                    title={__('Report this reply', 'iarf-network')}
                                    aria-label={__('Report this reply', 'iarf-network')}
                                    onClick={startReport}
                                />
                            )}
                            {reportDialog}
                            {canDelete && (
                                <ActivityActionButton
                                    icon="trash"
                                    label={__('Delete', 'iarf-network')}
                                    onClick={async () => {
                                        if (
                                            await confirmDialog({
                                                message: __(
                                                    'Delete this reply and its replies?',
                                                    'iarf-network',
                                                ),
                                                confirmLabel: __('Delete reply', 'iarf-network'),
                                                tone: 'danger',
                                            })
                                        )
                                            deleteMutation.mutate();
                                    }}
                                    variant="danger"
                                    className="ml-auto"
                                    title={__('Delete reply', 'iarf-network')}
                                />
                            )}
                        </div>

                        {isReplying && (
                            <div className="mt-3 border-t border-gray-200 pt-3">
                                <div className="flex justify-between items-center mb-2">
                                    <div className="text-xs font-bold text-gray-500 flex items-center gap-1">
                                        <Icon name="share" className="scale-y-[-1]" />{' '}
                                        {sprintf(
                                            /* translators: %s: member name being replied to. */
                                            __('Replying to %s', 'iarf-network'),
                                            item.user_name,
                                        )}
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setIsFocusMode(true)}
                                        className="text-xs text-primary font-bold flex items-center gap-1 hover:underline bg-transparent border-none p-0"
                                    >
                                        <Icon name="up-right-and-down-left-from-center" />
                                        {__('Focus View', 'iarf-network')}
                                    </button>
                                </div>
                                {/* The Focus view holds this reply while it is open, so one editor writes the draft. */}
                                {!isFocusMode && (
                                    <React.Suspense fallback={<ActivityInteractionFallback />}>
                                        <ActivityReplyForm
                                            rootItem={rootItem || item}
                                            replyToItem={item}
                                            onSuccess={handleReplySuccess}
                                            onCancel={() => {
                                                setIsReplying(false);
                                            }}
                                            autoFocus={true}
                                            editorMinHeight="min-h-[80px]"
                                        />
                                    </React.Suspense>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {!isFlatView && item.comments && item.comments.length > 0 && (
                <div className="mt-2">
                    {item.comments.map((child) => (
                        <ActivityItem
                            canPin={canAdmin}
                            key={child.id}
                            item={child}
                            invalidationKey={invalidationKey}
                            level={level + 1}
                            showGroupInfo={showGroupInfo}
                            rootItem={rootItem}
                            isFlatView={false}
                            themes={themes}
                            viewMode={viewMode}
                            readOnly={readOnly}
                        />
                    ))}
                </div>
            )}

            {lightboxState.isOpen && (
                <Lightbox
                    images={lightboxState.images}
                    initialIndex={lightboxState.index}
                    onClose={() => setLightboxState({ ...lightboxState, isOpen: false })}
                />
            )}
            {isFocusMode && (
                <React.Suspense fallback={null}>
                    <FocusReplyModal
                        canModerate={canAdmin}
                        isOpen={true}
                        onClose={() => setIsFocusMode(false)}
                        rootItem={focusRootItem}
                        replyingToItem={item}
                        onReplySubmit={(request) => focusReplyMutation.mutateAsync(request)}
                        isSending={focusReplyMutation.isPending}
                    />
                </React.Suspense>
            )}
        </div>
    );
}
