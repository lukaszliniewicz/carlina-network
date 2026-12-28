import { __ } from '@/shared/i18n/wordpress';
import ActivityFileAttachmentEditor from '@/shared/components/ActivityFileAttachmentEditor';
import { toast } from '@/shared/feedback';
import React, { useId, useState } from 'react';
import { useForm, useWatch, Controller } from 'react-hook-form';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import useActivityTranslationLanguage from '../hooks/useActivityTranslationLanguage';
import { refreshActivityThread } from '../utils/activityUpdates';
import api from '@/api';
import RichTextEditor from '@/shared/components/RichTextEditor';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import DraftNotice from '@/shared/drafts/DraftNotice';
import { dropDraft } from '@/shared/drafts/draftStore';
import { useDraftKeeper } from '@/shared/drafts/useDraftKeeper';
import { useLoadedReplyDraft } from '@/shared/drafts/useLoadedReplyDraft';
import { publishKeyFor, type PublishKey } from '@/shared/drafts/publishKey';
import {
    buildReplyRequest,
    hasReplyText,
    replyIsWorthKeeping,
    replyPlace,
    replyEmbedCode,
    replyVideoHtml,
    type ReplyRequest,
} from '@/shared/drafts/replyDraft';
import { mediaItemToActivityAttachment } from '@/shared/utils/activityAttachments';
import Icon from '../../../shared/components/Icon';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Activity, ActivityAttachment } from '@/types';
import type { NotificationAudience } from '@/shared/components/RichTextEditor';
import { postActivityReply } from '../utils/activityCreateRequest';
import { usePictureAttachments } from '../usePictureAttachments';
import {
    answerReplyGuestQuestion,
    askGuestAccess,
    refreshTopicGuests,
} from '../utils/guestAccess.ts';

interface ActivityReplyFormProps {
    rootItem: Activity;
    replyToItem?: Activity | null;
    onSuccess?: () => void;
    onCancel?: () => void;
    autoFocus?: boolean;
    placeholder?: string;
    editorMinHeight?: string;
}

interface ActivityReplyFormValues {
    content: string;
}

export default function ActivityReplyForm({
    rootItem,
    replyToItem,
    onSuccess,
    onCancel,
    autoFocus = false,
    placeholder = __('Write a reply...', 'iarf-network'),
    editorMinHeight = 'min-h-[150px]',
}: ActivityReplyFormProps) {
    const rootId = rootItem.id;
    const targetId = replyToItem ? replyToItem.id : rootItem.id;
    const place = replyPlace(rootId, replyToItem?.id);

    const {
        control,
        handleSubmit,
        reset,
        formState: { errors, isSubmitting },
    } = useForm<ActivityReplyFormValues>({
        defaultValues: { content: '' },
        mode: 'onChange',
    });
    const warningId = useId();
    const content = useWatch({ control, name: 'content' });
    const [attachments, setAttachments] = useState<ActivityAttachment[]>([]);
    const [youtubeUrl, setYoutubeUrl] = useState('');
    const [showYtInput, setShowYtInput] = useState(false);
    const [showAttachmentLibrary, setShowAttachmentLibrary] = useState(false);
    const [notificationSubject, setNotificationSubject] = useState('');
    const [notificationAudience, setNotificationAudience] = useState<NotificationAudience | null>(
        null,
    );
    // The key of the reply as it was last sent; a retry of the same reply sends it again.
    const [publishKey, setPublishKey] = useState<PublishKey | null>(null);
    // A reply kept from earlier, or written in the Focus view, comes back when the form opens.
    const [keptAt, setKeptAt] = useLoadedReplyDraft(place, (draft) => {
        reset({ content: draft.content });
        setAttachments(draft.attachments);
        setYoutubeUrl(draft.youtubeUrl);
        setShowYtInput(draft.youtubeUrl !== '');
        setNotificationSubject(draft.notificationSubject);
        setNotificationAudience(draft.notificationAudience);
        setPublishKey(draft.publishKey);
    });
    const pictures = usePictureAttachments(setAttachments);

    const draft = {
        content: content ?? '',
        notificationSubject,
        notificationAudience,
        attachments,
        youtubeUrl,
        publishKey,
    };
    const { forget } = useDraftKeeper('reply', place, replyIsWorthKeeping(draft) ? draft : null);

    const clearReply = () => {
        pictures.letGo();
        setPublishKey(null);
        setKeptAt(null);
        reset({ content: '' });
        setAttachments([]);
        setYoutubeUrl('');
        setShowYtInput(false);
        setNotificationAudience(null);
        setNotificationSubject('');
    };

    const discardDraft = () => {
        dropDraft('reply', place);
        clearReply();
    };

    const hasBody = hasReplyText(content || '') || replyVideoHtml(youtubeUrl) !== '';
    const needsAttachmentMessage = attachments.length > 0 && !hasBody;

    const queryClient = useQueryClient();
    const translationLanguage = useActivityTranslationLanguage();
    const mutation = useMutation({
        mutationFn: (request: ReplyRequest & { idempotencyKey: string }) =>
            postActivityReply(api, request),
        onSuccess: (_result, variables) => {
            const { item_id: groupId, iarf_topic_title: topic } = rootItem;
            if (variables.grant_guest_access && groupId && topic) {
                refreshTopicGuests(queryClient, groupId, topic);
            }
            void refreshActivityThread(api, queryClient, variables.rootId, translationLanguage);
            forget();
            clearReply();
            if (onSuccess) onSuccess();
        },
        onError: (error: unknown) =>
            toast.error(getApiErrorMessage(error, __('Failed to reply.', 'iarf-network'))),
    });

    // The question about guest access comes before the request, so the form counts as busy from the click on.
    const busy = isSubmitting || mutation.isPending;
    const submit = async (values: ActivityReplyFormValues) => {
        const request = buildReplyRequest(
            {
                content: values.content || '',
                attachments,
                youtubeUrl,
                notificationSubject,
                notificationAudience,
            },
            { rootId, targetId, rootComponent: rootItem.component },
        );
        // A mention of someone outside the group asks first; the answer travels with the reply and its publish key.
        const granted = await answerReplyGuestQuestion({
            root: rootItem,
            html: request.content,
            request,
            retained: publishKey,
            ask: askGuestAccess,
        });
        const sent = granted ? { ...request, grant_guest_access: true } : request;
        const identity = publishKeyFor(JSON.stringify(sent), publishKey);
        if (identity !== publishKey) setPublishKey(identity);
        mutation.mutate({ ...sent, idempotencyKey: identity.key });
    };

    const removeAttachment = (index: number) => {
        setAttachments((prev) => prev.filter((_, i) => i !== index));
    };

    return (
        <div className="w-full animate-fade-in relative" {...pictures.dropZone}>
            {pictures.isDragging && (
                <div className="absolute inset-0 bg-primary/10 border-2 border-dashed border-primary rounded-xl flex items-center justify-center pointer-events-none z-50 backdrop-blur-[1px]">
                    <div className="bg-white px-4 py-2 rounded-lg shadow-md flex items-center gap-2 text-primary font-bold text-sm">
                        <Icon name="cloud-arrow-up" className="animate-bounce" />
                        {__('Drop images to upload', 'iarf-network')}
                    </div>
                </div>
            )}
            <form onSubmit={handleSubmit(submit)}>
                {keptAt !== null && (
                    <DraftNotice keptAt={keptAt} onDiscard={discardDraft} className="mb-2" />
                )}
                {!hasBody && (needsAttachmentMessage || errors.content) && (
                    <p
                        id={warningId}
                        role="status"
                        className="mb-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                    >
                        {needsAttachmentMessage
                            ? __(
                                  'Add a short message before replying with attachments. Your files will stay selected.',
                                  'iarf-network',
                              )
                            : errors.content?.message}
                    </p>
                )}
                <div className="mb-2">
                    <Controller
                        name="content"
                        control={control}
                        rules={{
                            validate: (value) => {
                                return (
                                    hasReplyText(value || '') ||
                                    replyVideoHtml(youtubeUrl) !== '' ||
                                    __('Add a short message before replying.', 'iarf-network')
                                );
                            },
                        }}
                        render={({ field }) => (
                            <RichTextEditor
                                onPictures={pictures.addPictures}
                                notificationSubject={notificationSubject}
                                onNotificationSubjectChange={setNotificationSubject}
                                enableNotificationAudience
                                notificationAudience={notificationAudience}
                                onNotificationAudienceChange={setNotificationAudience}
                                value={field.value}
                                onChange={field.onChange}
                                placeholder={placeholder}
                                minHeightClass={editorMinHeight}
                                autoFocus={autoFocus}
                            />
                        )}
                    />
                </div>

                {showYtInput && (
                    <div className="mb-3 animate-fade-in">
                        <div className="flex gap-2 items-center bg-red-50 p-2 rounded-lg border border-red-100">
                            <Icon name="youtube" className="text-red-500 text-lg ml-2" />
                            <input
                                type="url"
                                value={youtubeUrl}
                                onChange={(e) => setYoutubeUrl(e.target.value)}
                                placeholder={__('Paste YouTube or Vimeo URL...', 'iarf-network')}
                                className="flex-1 bg-transparent border-none text-sm outline-none text-gray-800 placeholder-red-300"
                            />
                            <button
                                type="button"
                                onClick={() => {
                                    setYoutubeUrl('');
                                    setShowYtInput(false);
                                }}
                                className="text-red-400 hover:text-red-600 p-1 bg-transparent border-none"
                                aria-label={__('Remove video', 'iarf-network')}
                                title={__('Remove video', 'iarf-network')}
                            >
                                <Icon name="times" />
                            </button>
                        </div>
                        {youtubeUrl.trim() !== '' && replyEmbedCode(youtubeUrl) === '' && (
                            <p className="mb-3 -mt-1 text-xs text-gray-600">
                                {__(
                                    'This link cannot be embedded, so it is posted as a link.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                    </div>
                )}

                {(attachments.length > 0 || pictures.isUploading) && (
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-3">
                        {attachments.filter(Boolean).map((att, i) =>
                            !att.type?.startsWith('image') && !att.type?.startsWith('video') ? (
                                <ActivityFileAttachmentEditor
                                    key={att.id || att.attachment_id || att.url}
                                    attachment={att}
                                    onNameChange={(name) =>
                                        setAttachments((current) =>
                                            current.map((entry, index) =>
                                                index === i ? { ...entry, name } : entry,
                                            ),
                                        )
                                    }
                                    onRemove={() => removeAttachment(i)}
                                />
                            ) : (
                                <div
                                    key={att.id || att.attachment_id || att.url || att.name}
                                    className="relative group bg-gray-50 border border-gray-200 rounded overflow-hidden h-16 flex items-center justify-center"
                                >
                                    {att?.type?.startsWith('image') ? (
                                        <img
                                            src={att.thumbnail || att.url}
                                            className={`w-full h-full ${att.media_kind === 'diagram' || att.type === 'image/svg+xml' ? 'object-contain bg-white p-1' : 'object-cover'}`}
                                            alt=""
                                        />
                                    ) : att?.type?.startsWith('video') ? (
                                        <div className="flex flex-col items-center justify-center text-blue-500 w-full h-full bg-blue-50">
                                            <Icon name="film" className="text-xl" />
                                            <span className="text-xs mt-1 px-1 truncate w-full text-center">
                                                {att.name}
                                            </span>
                                        </div>
                                    ) : (
                                        <div className="flex flex-col items-center justify-center text-gray-500 w-full h-full">
                                            <Icon name="file-lines" className="text-xl" />
                                            <span className="text-xs mt-1 px-1 truncate w-full text-center">
                                                {att.name}
                                            </span>
                                        </div>
                                    )}
                                    <button
                                        aria-label={__('Remove attachment', 'iarf-network')}
                                        type="button"
                                        onClick={() => removeAttachment(i)}
                                        className="absolute top-0 right-0 bg-red-500 text-white w-5 h-5 flex items-center justify-center opacity-80 hover:opacity-100 border-none cursor-pointer before:absolute before:-inset-0.5 before:content-['']"
                                    >
                                        <Icon name="times" className="text-xs" />
                                    </button>
                                </div>
                            ),
                        )}
                        {pictures.isUploading && (
                            <div className="relative bg-gray-50 border border-gray-200 border-dashed rounded overflow-hidden h-16 flex flex-col items-center justify-center text-gray-500">
                                <Icon
                                    name="spinner"
                                    className="animate-spin text-lg text-primary"
                                />
                                <span className="text-xs mt-1 font-semibold text-gray-500">
                                    {__('Uploading...', 'iarf-network')}
                                </span>
                            </div>
                        )}
                    </div>
                )}

                <div className="flex flex-nowrap items-center justify-between gap-1 sm:gap-2">
                    <div className="flex min-w-0 items-center gap-1 sm:gap-2">
                        <button
                            type="button"
                            onClick={() => setShowAttachmentLibrary(true)}
                            className="inline-flex shrink-0 items-center gap-1.5 text-xs font-bold text-gray-500 hover:text-primary px-2 py-1.5 rounded transition-colors bg-gray-50 hover:bg-blue-50 border border-gray-200 hover:border-blue-200"
                            aria-label={__('Add attachments', 'iarf-network')}
                            title={__('Add attachments', 'iarf-network')}
                        >
                            <Icon name="paperclip" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('Attachments', 'iarf-network')}
                            </span>
                        </button>
                        <button
                            type="button"
                            onClick={() => setShowYtInput(!showYtInput)}
                            className={`inline-flex shrink-0 items-center gap-1.5 text-xs font-bold px-2 py-1.5 rounded transition-colors border ${showYtInput || youtubeUrl ? 'bg-red-50 text-red-600 border-red-200' : 'bg-gray-50 text-gray-500 hover:text-red-600 hover:bg-red-50 border-gray-200 hover:border-red-200'}`}
                            aria-label={
                                showYtInput || youtubeUrl
                                    ? __('Hide video link input', 'iarf-network')
                                    : __('Add YouTube or Vimeo video', 'iarf-network')
                            }
                            title={
                                showYtInput || youtubeUrl
                                    ? __('Hide video link input', 'iarf-network')
                                    : __('Add YouTube or Vimeo video', 'iarf-network')
                            }
                        >
                            <Icon name="youtube" />{' '}
                            <span className="sr-only sm:not-sr-only">
                                {__('YouTube', 'iarf-network')}
                            </span>
                        </button>
                    </div>
                    <div className="flex shrink-0 items-center gap-1 sm:gap-2">
                        {onCancel && (
                            <button
                                type="button"
                                onClick={onCancel}
                                className="shrink-0 whitespace-nowrap px-3 py-1.5 text-xs font-bold text-gray-500 hover:bg-gray-100 rounded border-none bg-transparent"
                            >
                                {__('Cancel', 'iarf-network')}
                            </button>
                        )}
                        <button
                            type="submit"
                            disabled={busy || pictures.isUploading || needsAttachmentMessage}
                            aria-describedby={
                                !hasBody && (needsAttachmentMessage || errors.content)
                                    ? warningId
                                    : undefined
                            }
                            className="flex shrink-0 items-center gap-2 whitespace-nowrap px-4 py-1.5 text-xs font-bold bg-primary text-white rounded hover:opacity-90 disabled:opacity-50 border-none"
                        >
                            {busy && <Icon name="spinner" className="animate-spin" />}
                            {__('Reply', 'iarf-network')}
                        </button>
                    </div>
                </div>
            </form>
            {showAttachmentLibrary && (
                <MediaLibraryModal
                    mediaType="all"
                    multiple
                    returnObject
                    title={__('Attachments', 'iarf-network')}
                    selectLabel={__('Attach Selected', 'iarf-network')}
                    onSelect={(selection) => {
                        const selected = selection.map(mediaItemToActivityAttachment);
                        setAttachments((current) => {
                            const existingIds = new Set(
                                current.map((item) => Number(item.attachment_id)),
                            );
                            return [
                                ...current,
                                ...selected.filter(
                                    (item) => !existingIds.has(Number(item.attachment_id)),
                                ),
                            ];
                        });
                        setShowAttachmentLibrary(false);
                    }}
                    onClose={() => setShowAttachmentLibrary(false)}
                />
            )}
        </div>
    );
}
