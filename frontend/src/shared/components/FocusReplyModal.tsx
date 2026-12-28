import DeleteReplyButton from './DeleteReplyButton';
import { hasPostContent } from '@/shared/utils/postContent';
import React, { useEffect, useRef, useMemo, memo, useState } from 'react';
import { useForm, useWatch, Controller } from 'react-hook-form';
import { useQueryClient } from '@tanstack/react-query';
import RichTextEditor, {
    type NotificationAudience,
    type RichTextEditorHandle,
} from '@/shared/components/RichTextEditor';
import DraftNotice from '@/shared/drafts/DraftNotice';
import { dropDraft } from '@/shared/drafts/draftStore';
import { useDraftKeeper } from '@/shared/drafts/useDraftKeeper';
import { useLoadedReplyDraft } from '@/shared/drafts/useLoadedReplyDraft';
import { publishKeyFor, type PublishKey } from '@/shared/drafts/publishKey';
import {
    answerReplyGuestQuestion,
    askGuestAccess,
    refreshTopicGuests,
} from '@/features/activity/utils/guestAccess.ts';
import {
    buildReplyRequest,
    replyIsWorthKeeping,
    replyPlace,
    type ReplyDraft,
    type ReplyRequest,
} from '@/shared/drafts/replyDraft';
import useTextSelection from '@/shared/hooks/useTextSelection';
import FloatingQuoteButton from './FloatingQuoteButton';
import { flattenActivityComments, type FlattenedActivity } from '@/shared/utils/flattenThreads';
import ScopedPortal from './ScopedPortal';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { fullMoment, momentLabel } from '@/shared/utils/momentLabel';
import Icon from './Icon';
import SafeHtml from './SafeHtml';
import ActivityAttachments from '@/features/activity/components/ActivityAttachments';
import type { Activity } from '@/types';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type ThreadContentProps = {
    rootItem: Activity;
    flatComments: FlattenedActivity[];
    replyingToItem: Activity | null;
    canModerate?: boolean;
};

type FocusReplyForm = {
    content: string;
};

type FocusReplyRequest = ReplyRequest & { idempotencyKey: string };

type FocusReplyModalProps = {
    isOpen: boolean;
    onClose: () => void;
    rootItem: Activity;
    replyingToItem: Activity | null;
    onReplySubmit: (request: FocusReplyRequest) => Promise<unknown>;
    isSending: boolean;
    canModerate?: boolean;
};

const renderedActivityContent = (activity: Activity): string =>
    typeof activity.content === 'string' ? activity.content : activity.content?.rendered || '';

// --- NEW MEMOIZED COMPONENT TO PRESERVE SELECTION ---
const ThreadContent = memo(function ThreadContent({
    rootItem,
    flatComments,
    replyingToItem,
    canModerate,
}: ThreadContentProps) {
    // Titles
    const rootAuthorName = rootItem.user_name || rootItem.name || __('Member', 'iarf-network');

    return (
        <div className="space-y-8 max-w-3xl mx-auto">
            {/* 1. ROOT POST */}
            <div
                className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm group"
                data-activity-id={rootItem.id}
                data-author={rootAuthorName}
            >
                <div className="mb-4 border-b border-gray-100 pb-4">
                    <div className="flex gap-4">
                        <img
                            loading="lazy"
                            decoding="async"
                            src={rootItem.user_avatar?.full || rootItem.user_avatar?.thumb}
                            className="w-12 h-12 rounded-full border border-gray-100 object-cover"
                            alt=""
                        />
                        <div>
                            <div className="font-bold text-lg text-gray-900 leading-tight">
                                {rootAuthorName}
                            </div>
                            <div className="text-sm text-gray-500 mt-1">
                                <span title={fullMoment(rootItem.date)}>
                                    {momentLabel(rootItem.date)}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
                <SafeHtml
                    as="div"
                    className="prose max-w-none text-gray-800 text-[15px]"
                    html={renderedActivityContent(rootItem)}
                />
                <ActivityAttachments attachments={rootItem.iarf_attachments} />
            </div>

            {/* 2. FLATTENED REPLIES */}
            {flatComments.length > 0 && (
                <div className="space-y-4">
                    <div className="flex items-center gap-4">
                        <div className="h-px bg-gray-200 flex-1"></div>
                        <span className="text-xs font-bold text-gray-500 uppercase tracking-wider">
                            {__('Chronological History', 'iarf-network')}
                        </span>
                        <div className="h-px bg-gray-200 flex-1"></div>
                    </div>

                    {flatComments.map((comment) => (
                        <div
                            key={comment.id}
                            id={`focus-view-${comment.id}`}
                            data-activity-id={comment.id}
                            data-author={comment.user_name}
                            className={`p-5 bg-white rounded-lg border transition-colors group ${
                                replyingToItem?.id === comment.id
                                    ? 'border-primary ring-1 ring-primary shadow-sm'
                                    : 'border-gray-200 hover:border-gray-300'
                            }`}
                        >
                            <div className="mb-2">
                                <div className="flex gap-3 items-center">
                                    <img
                                        loading="lazy"
                                        decoding="async"
                                        src={comment.user_avatar?.thumb}
                                        className="w-8 h-8 rounded-full border border-gray-100"
                                        alt=""
                                    />
                                    <div>
                                        <div className="font-bold text-gray-900 text-sm flex items-center gap-2">
                                            {comment.user_name}
                                            {comment.reply_context &&
                                                comment.reply_context.id !== rootItem.id && (
                                                    <span className="text-gray-500 font-normal text-xs flex items-center gap-1">
                                                        <Icon
                                                            name="share"
                                                            className="scale-y-[-1] text-[10px]"
                                                        />{' '}
                                                        {comment.reply_context.name}
                                                    </span>
                                                )}
                                        </div>
                                        <div className="text-xs text-gray-500">
                                            <span title={fullMoment(comment.date)}>
                                                {momentLabel(comment.date)}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <SafeHtml
                                as="div"
                                className="prose prose-sm text-gray-700 pl-11 break-words"
                                html={
                                    typeof comment.content === 'string'
                                        ? comment.content
                                        : comment.content.rendered
                                }
                            />
                            <ActivityAttachments
                                attachments={comment.iarf_attachments}
                                className="mt-3 pl-11"
                            />
                            {(canModerate ||
                                window.IARF_Settings?.is_site_admin ||
                                Number(comment.user_id) ===
                                    Number(window.IARF_Settings?.user_id)) && (
                                <DeleteReplyButton id={comment.id} />
                            )}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
});

export default function FocusReplyModal({
    isOpen,
    onClose,
    rootItem,
    replyingToItem,
    onReplySubmit,
    isSending,
    canModerate = false,
}: FocusReplyModalProps) {
    const place = replyPlace(rootItem.id, replyingToItem?.id);
    const queryClient = useQueryClient();

    const {
        control,
        handleSubmit,
        reset,
        formState: { errors, isSubmitting },
    } = useForm<FocusReplyForm>({
        defaultValues: { content: '' },
    });
    const content = useWatch({ control, name: 'content' });

    const editorRef = useRef<RichTextEditorHandle | null>(null);
    const picturesPending = usePicturesPending();
    const threadContainerRef = useRef<HTMLDivElement>(null);
    const [notificationSubject, setNotificationSubject] = useState('');
    const [notificationAudience, setNotificationAudience] = useState<NotificationAudience | null>(
        null,
    );
    // Files and a video link come from the reply form; this view keeps them and sends them with the reply.
    const [attachments, setAttachments] = useState<ReplyDraft['attachments']>([]);
    const [youtubeUrl, setYoutubeUrl] = useState('');
    const [publishKey, setPublishKey] = useState<PublishKey | null>(null);
    // The reply the reply form or this view kept last comes back when this view opens.
    const [keptAt, setKeptAt] = useLoadedReplyDraft(place, (draft) => {
        reset({ content: draft.content });
        setNotificationSubject(draft.notificationSubject);
        setNotificationAudience(draft.notificationAudience);
        setAttachments(draft.attachments);
        setYoutubeUrl(draft.youtubeUrl);
        setPublishKey(draft.publishKey);
    });

    const draft = {
        content: content ?? '',
        notificationSubject,
        notificationAudience,
        attachments,
        youtubeUrl,
        publishKey,
    };
    const { forget } = useDraftKeeper('reply', place, replyIsWorthKeeping(draft) ? draft : null);

    const discardDraft = () => {
        dropDraft('reply', place);
        setPublishKey(null);
        setKeptAt(null);
        reset({ content: '' });
        setAttachments([]);
        setYoutubeUrl('');
        setNotificationSubject('');
        setNotificationAudience(null);
    };

    // --- RESTORED: Text Selection Hook ---
    const { selection, clearSelection } = useTextSelection(threadContainerRef);

    const flatComments = useMemo(() => {
        if (!rootItem.comments || rootItem.comments.length === 0) return [];
        return flattenActivityComments(rootItem.comments, {
            name: rootItem.user_name || rootItem.name || 'Member',
            slug: rootItem.user_nicename || rootItem.user_id || rootItem.id,
            id: rootItem.id,
        });
    }, [rootItem]);

    useEffect(() => {
        if (isOpen && replyingToItem && threadContainerRef.current) {
            const targetId = `focus-view-${replyingToItem.id}`;
            const timeout = setTimeout(() => {
                const el = threadContainerRef.current?.querySelector(`#${CSS.escape(targetId)}`);
                el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }, 100);

            return () => clearTimeout(timeout);
        }
    }, [isOpen, replyingToItem]);

    const handleQuoteSelection = () => {
        if (selection && editorRef.current) {
            editorRef.current.insertQuote(
                selection.html,
                selection.authorName,
                selection.activityId,
            );
            clearSelection();
        }
    };

    const dialog = useModalDialog(() => {
        if (!isSending) onClose();
    });

    if (!isOpen) return null;

    const rootAuthorName = rootItem.user_name || rootItem.name || __('Member', 'iarf-network');

    let replyTargetName = __('Member', 'iarf-network');
    if (replyingToItem) {
        replyTargetName =
            replyingToItem.user_name ||
            replyingToItem.name ||
            replyingToItem.author_name ||
            __('Member', 'iarf-network');
    } else {
        replyTargetName = rootAuthorName;
    }

    return (
        <ScopedPortal>
            <div
                {...dialog.frame}
                aria-labelledby="focus-reply-title"
                aria-describedby="focus-reply-target"
                className="fixed inset-0 z-[10055] bg-white flex min-h-0 flex-col md:flex-row animate-fade-in iarf-modal-scope"
            >
                {/* LEFT SIDE: Thread Content */}
                <div className="relative flex h-[42%] min-h-0 w-full shrink-0 flex-col border-r border-gray-200 bg-gray-50 md:h-full md:w-1/2 lg:w-3/5">
                    <div className="p-4 border-b border-gray-200 bg-white flex justify-between items-center shadow-sm z-10 shrink-0">
                        <div className="min-w-0 flex-1">
                            <h3
                                className="truncate pr-4 font-heading font-bold text-gray-800"
                                title={
                                    rootItem.iarf_topic_title ||
                                    sprintf(
                                        /* translators: %s: the name of the member who posted. */
                                        __('Post by %s', 'iarf-network'),
                                        rootAuthorName,
                                    )
                                }
                            >
                                {rootItem.iarf_topic_title ||
                                    sprintf(
                                        /* translators: %s: the name of the member who posted. */
                                        __('Post by %s', 'iarf-network'),
                                        rootAuthorName,
                                    )}
                            </h3>
                            <div className="text-xs text-gray-500">
                                {sprintf(
                                    /* translators: %d: number of replies in the thread. */
                                    _n(
                                        '%d reply · Scroll to read history',
                                        '%d replies · Scroll to read history',
                                        flatComments.length,
                                        'iarf-network',
                                    ),
                                    flatComments.length,
                                )}
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={isSending}
                            className="md:hidden shrink-0 text-gray-500 bg-transparent border-none disabled:opacity-50"
                        >
                            <Icon name="times" /> {__('Close', 'iarf-network')}
                        </button>
                    </div>

                    {/* 
                   KEY CHANGE: The ref is here, but the inner content is Memoized.
                   The FloatingQuoteButton lives OUTSIDE the memoized component.
                */}
                    <div
                        className="flex-1 overflow-y-auto custom-scrollbar p-4 sm:p-6 selection:bg-blue-100 selection:text-blue-900"
                        ref={threadContainerRef}
                    >
                        <div>
                            <ThreadContent
                                rootItem={rootItem}
                                flatComments={flatComments}
                                replyingToItem={replyingToItem}
                                canModerate={canModerate}
                            />
                        </div>
                    </div>

                    {/* RESTORED: The Tooltip Component */}
                    <FloatingQuoteButton
                        visible={!!selection}
                        position={selection?.position}
                        onClick={handleQuoteSelection}
                    />
                </div>

                {/* RIGHT SIDE: Reply Editor */}
                <div className="z-20 flex min-h-0 w-full flex-1 flex-col bg-white shadow-xl md:h-full md:w-1/2 lg:w-2/5">
                    <div className="p-4 border-b border-gray-100 flex justify-between items-center shrink-0">
                        <div className="min-w-0">
                            <h3
                                id="focus-reply-title"
                                className="font-heading font-bold text-lg text-primary"
                            >
                                {__('Your Reply', 'iarf-network')}
                            </h3>
                            <div id="focus-reply-target" className="truncate text-xs text-gray-500">
                                {__('Replying to', 'iarf-network')}{' '}
                                <span className="font-bold text-gray-800 bg-gray-100 px-1 rounded">
                                    @{replyTargetName}
                                </span>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            disabled={isSending}
                            aria-label={__('Close focus view', 'iarf-network')}
                            className="hidden md:flex w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 items-center justify-center transition-colors border-none text-gray-600 disabled:opacity-50"
                        >
                            <Icon name="times" />
                        </button>
                    </div>

                    <form
                        onSubmit={handleSubmit(async (data) => {
                            const request = buildReplyRequest(
                                {
                                    content: data.content,
                                    attachments,
                                    youtubeUrl,
                                    notificationSubject,
                                    notificationAudience,
                                },
                                {
                                    rootId: rootItem.id,
                                    targetId: replyingToItem?.id ?? rootItem.id,
                                    rootComponent:
                                        rootItem.component ||
                                        replyingToItem?.component ||
                                        undefined,
                                },
                            );
                            // A mention of someone outside the group asks first; the answer travels with the reply and its publish key.
                            const granted = await answerReplyGuestQuestion({
                                root: rootItem,
                                html: request.content,
                                request,
                                retained: publishKey,
                                ask: askGuestAccess,
                            });
                            const sent = granted
                                ? { ...request, grant_guest_access: true }
                                : request;
                            const identity = publishKeyFor(JSON.stringify(sent), publishKey);
                            if (identity !== publishKey) setPublishKey(identity);
                            // The draft goes only once the server has the reply; a failed send keeps the text.
                            await onReplySubmit({ ...sent, idempotencyKey: identity.key }).then(
                                () => {
                                    forget();
                                    if (granted && rootItem.item_id && rootItem.iarf_topic_title) {
                                        refreshTopicGuests(
                                            queryClient,
                                            rootItem.item_id,
                                            rootItem.iarf_topic_title,
                                        );
                                    }
                                },
                                () => undefined,
                            );
                        })}
                        className="flex min-h-0 flex-1 flex-col overflow-hidden p-4 sm:p-6"
                    >
                        {keptAt !== null && (
                            <DraftNotice
                                keptAt={keptAt}
                                onDiscard={discardDraft}
                                className="mb-3"
                            />
                        )}
                        {(attachments.length > 0 || youtubeUrl.trim() !== '') && (
                            <div className="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600">
                                {attachments.length > 0 && (
                                    <span className="min-w-0 truncate">
                                        <span className="font-bold">
                                            {__('Attachments', 'iarf-network')}
                                        </span>{' '}
                                        {attachments
                                            .map((item) => item.name || item.url)
                                            .join(', ')}
                                    </span>
                                )}
                                {youtubeUrl.trim() !== '' && (
                                    <span className="min-w-0 truncate">
                                        <span className="font-bold">
                                            {__('YouTube', 'iarf-network')}
                                        </span>{' '}
                                        {youtubeUrl}
                                    </span>
                                )}
                            </div>
                        )}
                        <div className="mb-3 flex min-h-0 flex-1 flex-col sm:mb-4">
                            <Controller
                                name="content"
                                control={control}
                                rules={{
                                    validate: (value) =>
                                        hasPostContent(value) ||
                                        __('Write a reply before posting.', 'iarf-network'),
                                }}
                                render={({ field }) => (
                                    <RichTextEditor
                                        ref={editorRef}
                                        autoFocus
                                        fillAvailableHeight
                                        notificationSubject={notificationSubject}
                                        onNotificationSubjectChange={setNotificationSubject}
                                        enableNotificationAudience
                                        notificationAudience={notificationAudience}
                                        onNotificationAudienceChange={setNotificationAudience}
                                        value={field.value}
                                        onChange={field.onChange}
                                        placeholder={__(
                                            'Type your reply here... Select text on the left to quote specific parts.',
                                            'iarf-network',
                                        )}
                                    />
                                )}
                            />
                        </div>
                        {errors.content && (
                            <div className="text-xs font-bold text-red-600 mb-2" role="alert">
                                {errors.content.message}
                            </div>
                        )}
                        <div className="flex justify-between items-center pt-2 shrink-0">
                            <div className="text-xs text-gray-500 italic hidden sm:block">
                                {__('Tip: Highlight text on the left to quote.', 'iarf-network')}
                            </div>
                            <div className="flex gap-3 ml-auto">
                                <button
                                    type="button"
                                    onClick={onClose}
                                    disabled={isSending}
                                    className="px-5 py-2.5 text-gray-600 font-bold hover:bg-gray-50 rounded-lg bg-transparent border-none disabled:opacity-50"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                                <button
                                    type="submit"
                                    disabled={isSending || isSubmitting || picturesPending}
                                    className="bg-primary text-white px-8 py-2.5 rounded-lg font-bold hover:opacity-90 shadow-lg flex items-center gap-2 border-none transition-transform active:scale-95"
                                >
                                    {isSending || isSubmitting ? (
                                        <Icon name="spinner" className="animate-spin" />
                                    ) : (
                                        <Icon name="paper-plane" />
                                    )}
                                    {__('Post Reply', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </ScopedPortal>
    );
}
