import ActivityFileAttachmentEditor from '@/shared/components/ActivityFileAttachmentEditor';
import { toast } from '@/shared/feedback';
import React, { useState, useEffect, useEffectEvent, useRef, useId } from 'react';
import { useForm, Controller, useFieldArray, useWatch } from 'react-hook-form';
import { NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    copyLinkPreviewPicture,
    getLinkPreview,
    getTags,
    createLibraryItem,
    updateLibraryRecommendation,
    getGroupLibraryCollections,
    createGroupLibraryCollection,
} from '@/api';
import type { BookSearchResult, LinkPreview, MediaLibraryItem } from '@/api';
import RichTextEditor, { type NotificationAudience } from '@/shared/components/RichTextEditor';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import { useUndo } from '@/shared/context/undoContextState';
import type { ActivityAttachment, ActivityPostPayload, Theme } from '@/types';
import ScopedPortal from './ScopedPortal';
import { mediaItemToActivityAttachment } from '@/shared/utils/activityAttachments';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { interpolate } from '@/shared/i18n/interpolate';
import Icon from './Icon';
import VideoField from './VideoField';
import RecommendationDetails, { RecommendationCover } from './RecommendationDetails';
import BookPickSummary from './BookPickSummary';
import { composerHelpClassName, composerLabelClassName } from './composerFieldStyles';
import PostPreview from './PostPreview';
import {
    postDraftOrigin,
    postDraftPlace,
    postIsWorthKeeping,
    readKeptPostDraft,
    type PostFormValues,
    type PostDraftSnapshot,
    type RecommendationKind,
} from './postDraft';
import { usePostMediaIntake, appendPostMediaSelection } from './usePostMediaIntake';
import { usePostBookRetrieval } from './usePostBookRetrieval';
import { usePostPublication } from './usePostPublication';
import DraftNotice from '@/shared/drafts/DraftNotice';
import { dropDraft, keepDraft, readDraft } from '@/shared/drafts/draftStore';
import { useDraftKeeper } from '@/shared/drafts/useDraftKeeper';
import { publishKeyFor, type PublishKey } from '@/shared/drafts/publishKey';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import PostBookSearchPanel from './PostBookSearchPanel';
import { normalizeLinkUrlForPreview } from './linkPreviewUrl';
import {
    isPictureAvailable,
    keepRestoredLinkPicture,
    linkPostPayload,
    pictureIdOf,
    pictureUrlOf,
    requestLinkPictureCopy,
    waitForLinkPictureCopy,
    type LinkCard,
    type LinkPreviewPicture,
} from './linkPreviewPicture';
import { videoEmbedHtml } from '@/shared/utils/activityVideo';
import { htmlToPlainText } from '@/shared/utils/plainText';
import { hasPostContent } from '@/shared/utils/postContent';
import { pollEditStartValues } from '@/features/activity/utils/activityEditPayload';
import { HeaderRow, IconButton } from './ui';
import {
    MAX_OPINION_POLL_OPTIONS,
    MAX_OPINION_POLL_TEXT_LENGTH,
    opinionPollRequest,
    prepareOpinionPoll,
} from '@/features/polls/opinionPoll';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface PostUpdateInitialData {
    iarf_theme?: string;
    iarf_topic_title?: string;
    content?: string | { rendered?: string };
    iarf_activity_tags?: string[];
    iarf_attachments?: ActivityAttachment[];
    poll?: {
        question: string;
        options: Array<{ text: string }>;
        is_anonymous: boolean;
        is_multiple: boolean;
        max_choices?: number;
        allow_vote_change?: boolean;
    };
}

interface PostUpdateModalProps {
    isOpen: boolean;
    onClose: () => void;
    onRestore?: () => void;
    onPost: (data: ActivityPostPayload) => unknown | Promise<unknown>;
    isPosting?: boolean;
    title?: string;
    type?: string;
    showTopic?: boolean;
    hideThemeSelector?: boolean;
    defaultTags?: string[];
    defaultTopic?: string;
    initialData?: PostUpdateInitialData | null;
    themes?: Theme[];
    defaultTheme?: string;
    courseContext?: { isInstructor: boolean } | null;
    groupContext?: { id: number; name: string; canManageLibrary: boolean };
    /** Where the composer was opened (feed, group:<id>, member:<id>, …). A new post is kept on this device under it. */
    draftPlace?: string;
}

/**
 * A field's visible name. A form control is tied to it by `htmlFor`; the text editor is not a form
 * control, so it takes the same words as its own name.
 */
const FieldLabel: React.FC<{
    label: string;
    required?: boolean;
    subtext?: string;
    htmlFor?: string;
}> = ({ label, required, subtext, htmlFor }) => {
    const text = (
        <>
            {label} {required && <span className="text-red-500">*</span>}
        </>
    );
    return (
        <div className="mb-1.5">
            {htmlFor ? (
                <label htmlFor={htmlFor} className={composerLabelClassName}>
                    {text}
                </label>
            ) : (
                <span className={composerLabelClassName}>{text}</span>
            )}
            {subtext && (
                <p
                    id={htmlFor ? `${htmlFor}-help` : undefined}
                    className="text-xs text-gray-500 mt-0.5"
                >
                    {subtext}
                </p>
            )}
        </div>
    );
};

const getInitialContent = (value: PostUpdateInitialData['content']): string =>
    typeof value === 'string' ? value : value?.rendered || '';

/** A description shortened for the feed card; the full text stays with the Library item. */
const truncateRecommendationSummary = (value: string, limit = 280) => {
    const text = value.replace(/\s+/g, ' ').trim();
    if (text.length <= limit) return text;
    const cut = text.slice(0, limit);
    const end = cut.lastIndexOf(' ');
    return `${(end > limit * 0.6 ? cut.slice(0, end) : cut).replace(/[\s,;:.]+$/, '')}…`;
};

const recommendationKindLabels = () => ({
    book: __('Book', 'iarf-network'),
    article: __('Article', 'iarf-network'),
    video: __('Video', 'iarf-network'),
});

const getMediaTitle = (item: MediaLibraryItem): string => {
    if (typeof item.title === 'string') return item.title;
    return item.title?.rendered || item.filename || 'Video';
};

export default function PostUpdateModal({
    isOpen,
    onClose,
    onRestore,
    onPost,
    isPosting = false,
    title = __('Post an Update', 'iarf-network'),
    type: requestedType = 'text',
    showTopic = false,
    hideThemeSelector = false,
    defaultTags = [],
    defaultTopic = '',
    initialData = null,
    themes = [],
    defaultTheme = '',
    courseContext = null,
    groupContext,
    draftPlace = '',
}: PostUpdateModalProps) {
    const [restoredType, setRestoredType] = useState<string | null>(null);
    const type = (restoredType || requestedType).startsWith('recommend')
        ? 'recommend'
        : restoredType || requestedType;
    const queryClient = useQueryClient();
    const openingRef = useRef<{
        isOpen: boolean;
        requestedType: string;
        initialData: PostUpdateInitialData | null;
        discardNonce: number;
    } | null>(null);
    const [manualEntry, setManualEntry] = useState(false);
    const [recommendationKind, setRecommendationKind] = useState<RecommendationKind>('book');
    const [libraryDestination, setLibraryDestination] = useState<'group' | 'public'>(
        groupContext ? 'group' : 'public',
    );
    const [savedRecommendation, setSavedRecommendation] =
        useState<PostDraftSnapshot['savedRecommendation']>();
    const {
        control,
        handleSubmit,
        reset,
        register,
        setValue,
        getValues,
        formState: { errors, isDirty },
    } = useForm<PostFormValues>({
        defaultValues: {
            content: '',
            image_url: '',
            video_url: '',
            uploaded_video_url: '',
            link_url: '',
            link_title: '',
            title: '',
            theme: '',
            tags: '',
            poll: {
                question: '',
                options: [{ value: '' }, { value: '' }],
                is_anonymous: false,
                is_multiple: false,
                max_choices: 0,
                allow_vote_change: false,
            },
        },
    });
    const topicTitleId = useId();
    const fieldId = useId();
    // This field is registered on every render but is only required for link posts.
    const linkUrlField = register('link_url', { required: type === 'link' });
    const selectedTheme = useWatch({ control, name: 'theme' });
    const imageUrl = useWatch({ control, name: 'image_url' });
    const uploadedVideoUrl = useWatch({ control, name: 'uploaded_video_url' });
    const videoUrl = useWatch({ control, name: 'video_url' });
    const linkUrl = useWatch({ control, name: 'link_url' });
    const hasImages = Array.isArray(imageUrl) ? imageUrl.length > 0 : Boolean(imageUrl);
    const pollIsMultiple = useWatch({ control, name: 'poll.is_multiple' });
    const pollIsAnonymous = useWatch({ control, name: 'poll.is_anonymous' });
    const defaultTagsValue = Array.isArray(defaultTags) ? defaultTags.join(', ') : '';
    const [isForceOpen, setIsForceOpen] = useState(false);
    const { publishWithUndo, restoredDraft, clearRestoredDraft } = useUndo();

    useEffect(() => {
        if (pollIsAnonymous && getValues('poll.allow_vote_change')) {
            setValue('poll.allow_vote_change', false, { shouldDirty: true });
        }
    }, [getValues, pollIsAnonymous, setValue]);

    const [notificationSubject, setNotificationSubject] = useState('');
    const [notificationAudience, setNotificationAudience] = useState<NotificationAudience | null>(
        null,
    );
    const supportsNotificationAudience = !initialData;
    const {
        data: groupCollections,
        isPending: loadingGroupLibrary,
        isError: groupLibraryError,
        refetch: reloadGroupLibrary,
    } = useQuery({
        queryKey: ['group-library-col', groupContext?.id],
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        queryFn: () =>
            getGroupLibraryCollections(groupContext!.id).then(
                (collections) => collections[0] || null,
            ),
        enabled: (isOpen || isForceOpen) && type === 'recommend' && Boolean(groupContext),
        retry: false,
    });
    const groupCollection = groupCollections;
    const notificationAudienceEditorProps = supportsNotificationAudience
        ? {
              enableNotificationAudience: true,
              notificationSubject,
              onNotificationSubjectChange: setNotificationSubject,
              notificationAudience,
              onNotificationAudienceChange: setNotificationAudience,
          }
        : {};

    // Toggle state for Announcement
    const [isAnnouncement, setIsAnnouncement] = useState(false);

    // Bulk-add textarea state (opinion polls)
    const [showBulkAdd, setShowBulkAdd] = useState(false);
    const [bulkAddText, setBulkAddText] = useState('');

    const [attachments, setAttachments] = useState<ActivityAttachment[]>([]);
    const [isGeneratingPreview, setIsGeneratingPreview] = useState(false);

    const [selectedBook, setSelectedBook] = useState<BookSearchResult | null>(null);
    // A Library pick is linked as it is: no Library entry is created or changed for it.
    const pickedLibraryItem = Boolean(selectedBook?.libraryItem);
    const bookRetrieval = usePostBookRetrieval({
        active: (isOpen || isForceOpen) && type === 'recommend',
        type: requestedType,
        draftIdentity: initialData,
        restorationIdentity: restoredDraft,
        onSelected: setSelectedBook,
    });
    const {
        fetching: fetchingBook,
        cancelBookRetrieval,
        resetBookSearch,
        hasPendingBookRetrieval,
    } = bookRetrieval;
    const searchForAnotherBook = () => {
        setSelectedBook(null);
        setManualEntry(false);
    };
    const [isRecSubmitting, setIsRecSubmitting] = useState(false);
    const [showMediaLibrary, setShowMediaLibrary] = useState(false);
    const [showAttachmentLibrary, setShowAttachmentLibrary] = useState(false);
    const [linkPreview, setLinkPreview] = useState<LinkPreview | null>(null);
    const [linkPreviewUrl, setLinkPreviewUrl] = useState<string | null>(null);
    // The copy of the preview's picture. The composer shows and posts it only once the server has made it.
    const [linkPicture, setLinkPicture] = useState<LinkPreviewPicture | null>(null);
    const linkPictureRequestRef = useRef<{
        sourceUrl: string;
        copy: Promise<ActivityAttachment | null>;
    } | null>(null);
    const shownLinkPictureUrl =
        linkPicture && linkPreview && linkPicture.sourceUrl === linkPreview.image
            ? pictureUrlOf(linkPicture.attachment)
            : null;
    const [previewError, setPreviewError] = useState('');
    const [previewErrorCanPost, setPreviewErrorCanPost] = useState(true);
    const [previewLoading, setPreviewLoading] = useState(false);
    const previewRequestRef = useRef(0);
    // Titles auto-suggested from a preview. Cleared when the URL changes if
    // the user never edited them, so a stale suggestion cannot stick around.
    const autoLinkTitleRef = useRef('');
    const autoTopicTitleRef = useRef('');
    const requiresTopicTitle = showTopic && (hideThemeSelector || Boolean(selectedTheme));

    // The post being written is kept on this device while it is new; an edit keeps no draft.
    // The key of the post travels with its draft, so a retry of the same text is the same post.
    const [publishKey, setPublishKey] = useState<PublishKey | null>(null);
    const [discardNonce, setDiscardNonce] = useState(0);
    const [draftKeptAt, setDraftKeptAt] = useState<number | null>(null);
    const watchedValues = useWatch({ control }) as PostFormValues;
    const draftPlaceKey = initialData ? '' : postDraftPlace(draftPlace, defaultTopic);
    const draftSnapshot: PostDraftSnapshot = {
        origin: postDraftOrigin(),
        type,
        values: watchedValues,
        attachments,
        notificationAudience,
        notificationSubject,
        isAnnouncement,
        selectedBook,
        recommendationKind,
        manualEntry,
        savedRecommendation,
        libraryDestination,
        linkPreview,
        linkPicture,
        showBulkAdd,
        bulkAddText,
    };
    const { forget: forgetDraft, flush: flushDraft } = useDraftKeeper(
        'post',
        draftPlaceKey,
        draftPlaceKey && postIsWorthKeeping(draftSnapshot)
            ? { snapshot: draftSnapshot, publishKey }
            : null,
    );
    const discardDraft = () => {
        dropDraft('post', draftPlaceKey);
        setDiscardNonce((count) => count + 1);
    };

    // The one way a saved post returns to the composer: Undo and a kept draft both use it.
    const applySnapshot = useEffectEvent((snapshot: PostDraftSnapshot, key: PublishKey | null) => {
        reset(snapshot.values);
        setRestoredType(snapshot.type);
        setAttachments(snapshot.attachments);
        setNotificationAudience(snapshot.notificationAudience);
        setNotificationSubject(snapshot.notificationSubject || '');
        setIsAnnouncement(snapshot.isAnnouncement);
        setSelectedBook(snapshot.selectedBook);
        setRecommendationKind(snapshot.recommendationKind);
        setManualEntry(snapshot.manualEntry);
        setLibraryDestination(snapshot.libraryDestination);
        // Only restore a preview fetched for the restored URL, so Undo
        // cannot re-show a stale card for a different link.
        const restoredUrl = normalizeLinkUrlForPreview(snapshot.values?.link_url);
        const restoredMatches = Boolean(
            snapshot.linkPreview &&
            restoredUrl &&
            (!snapshot.linkPreview.url ||
                normalizeLinkUrlForPreview(snapshot.linkPreview.url) === restoredUrl),
        );
        setLinkPreview(restoredMatches ? snapshot.linkPreview : null);
        setLinkPreviewUrl(restoredMatches ? restoredUrl : null);
        linkPictureRequestRef.current = null;
        setLinkPicture(null);
        // A restored picture is shown only while its copy still exists.
        const restoredPicture =
            restoredMatches &&
            snapshot.linkPicture &&
            snapshot.linkPicture.sourceUrl === snapshot.linkPreview?.image
                ? snapshot.linkPicture
                : null;
        if (restoredPicture) {
            void keepRestoredLinkPicture(restoredPicture, isPictureAvailable).then((kept) => {
                if (!kept) return;
                linkPictureRequestRef.current = {
                    sourceUrl: kept.sourceUrl,
                    copy: Promise.resolve(kept.attachment),
                };
                setLinkPicture(kept);
            });
        }
        if (restoredMatches) {
            autoLinkTitleRef.current = snapshot.values?.link_title || '';
            autoTopicTitleRef.current = '';
        } else {
            autoLinkTitleRef.current = '';
            autoTopicTitleRef.current = '';
        }
        setPreviewError('');
        setPreviewErrorCanPost(true);
        setPreviewLoading(false);
        setShowBulkAdd(snapshot.showBulkAdd);
        setBulkAddText(snapshot.bulkAddText);
        setSavedRecommendation(snapshot.savedRecommendation);
        setPublishKey(key);
    });

    const { review, isPublishing, reviewPost, clearReview } = usePostPublication({
        onPost,
        isEditing: Boolean(initialData),
        publishWithUndo,
        onPublished: () => {
            // The sent post leaves the device with the send.
            forgetDraft();
            setIsForceOpen(false);
            onClose();
        },
        onFailed: (error, snapshot) => {
            // A recommendation may exist even if its discussion write failed.
            setSavedRecommendation(snapshot.savedRecommendation);
            toast.error(
                getApiErrorMessage(
                    error,
                    initialData
                        ? __('Could not save changes.', 'iarf-network')
                        : __('Could not publish. Your draft is still here.', 'iarf-network'),
                ),
            );
        },
    });

    const {
        isDragging,
        uploadingFiles,
        handleDragOver,
        handleDragLeave,
        handleDrop,
        addPictures,
        retireUploads,
        hasPendingUploads,
    } = usePostMediaIntake({
        active: isOpen || isForceOpen,
        type,
        draftIdentity: initialData,
        restorationIdentity: restoredDraft,
        canUpload: !review && !isPosting && !isPublishing,
        onUploaded: (items) => {
            if (type === 'image') {
                const current = getValues('image_url');
                const selection = Array.isArray(current) ? current : current ? [current] : [];
                setValue('image_url', appendPostMediaSelection(selection, items));
            } else {
                setAttachments((current) => {
                    const result = [...current];
                    const ids = new Set(current.map((item) => Number(item.attachment_id)));
                    for (const item of items) {
                        const attachment = mediaItemToActivityAttachment(item);
                        if (ids.has(Number(attachment.attachment_id))) continue;
                        ids.add(Number(attachment.attachment_id));
                        result.push(attachment);
                    }
                    return result;
                });
            }
        },
    });

    // Every new post goes out under a key that stays with its text: a retry of the same text sends
    // the same key, and changed text gets a new one. The draft is written before the request
    // goes out, so a reload during the send still finds the key.
    const keyedPayload = (payload: ActivityPostPayload): ActivityPostPayload => {
        if (initialData) return payload;
        const identity = publishKeyFor(JSON.stringify(payload), publishKey);
        if (identity !== publishKey) {
            setPublishKey(identity);
            if (draftPlaceKey)
                keepDraft('post', draftPlaceKey, { snapshot: draftSnapshot, publishKey: identity });
        }
        return { ...payload, idempotencyKey: identity.key };
    };
    const reviewKeyed = (
        payload: ActivityPostPayload,
        snapshot: PostDraftSnapshot,
        previewOnly: boolean,
        execute?: (data: ActivityPostPayload) => unknown | Promise<unknown>,
    ) => reviewPost(keyedPayload(payload), snapshot, previewOnly, execute);

    // Autocomplete State
    const [availableTags, setAvailableTags] = useState<string[]>([]);
    const [tagSuggestions, setTagSuggestions] = useState<string[]>([]);

    const { fields, append, remove, replace } = useFieldArray({
        control,
        name: 'poll.options',
    });

    useEffect(() => {
        const previous = openingRef.current;
        openingRef.current = { isOpen, requestedType, initialData, discardNonce };
        const opening =
            !previous?.isOpen ||
            previous.requestedType !== requestedType ||
            previous.initialData !== initialData ||
            previous.discardNonce !== discardNonce;
        if (isOpen && opening && !restoredDraft && !isForceOpen) {
            retireUploads();
            setShowMediaLibrary(false);
            setShowAttachmentLibrary(false);
            setRestoredType(null);
            setPublishKey(null);
            clearReview();
            setManualEntry(false);
            setLibraryDestination(groupContext ? 'group' : 'public');
            setSavedRecommendation(undefined);
            setAttachments(initialData?.iarf_attachments || []);
            setNotificationAudience(null);
            setNotificationSubject('');
            setShowBulkAdd(false);
            setBulkAddText('');
            setRecommendationKind(
                requestedType === 'recommend-video'
                    ? 'video'
                    : requestedType === 'recommend-article'
                      ? 'article'
                      : 'book',
            );
            const initialTheme = initialData?.iarf_theme || defaultTheme || '';

            // Check if existing post is an announcement
            let isAnnounce = false;
            if (
                initialData?.iarf_activity_tags &&
                initialData.iarf_activity_tags.includes('type:announcement')
            ) {
                isAnnounce = true;
            }
            // Opening or switching the edited post is the form-reset boundary.
            setIsAnnouncement(isAnnounce);

            // Base Reset
            let defaultValues: PostFormValues = {
                content: '',
                image_url: '',
                video_url: '',
                uploaded_video_url: '',
                link_url: '',
                link_title: '',
                title: initialData?.iarf_topic_title || defaultTopic || '',
                theme: initialTheme,
                tags: defaultTagsValue,
                poll: {
                    question: '',
                    options: [{ value: '' }, { value: '' }],
                    is_anonymous: false,
                    is_multiple: false,
                    max_choices: 0,
                    allow_vote_change: false,
                },
            };

            if (initialData) {
                if (type === 'poll' && initialData.poll) {
                    defaultValues = {
                        ...defaultValues,
                        ...pollEditStartValues({ ...initialData, poll: initialData.poll }),
                        content: getInitialContent(initialData.content),
                    };
                }

                // Hydrate Attachments (Files)
                if (initialData.iarf_attachments) {
                    setAttachments(initialData.iarf_attachments);
                } else {
                    setAttachments([]);
                }
            }

            reset(defaultValues);
            resetBookSearch();
            setSelectedBook(
                requestedType === 'recommend-article' || requestedType === 'recommend-video'
                    ? { title: '' }
                    : null,
            );
            setIsRecSubmitting(false);
            setLinkPreview(null);
            setLinkPreviewUrl(null);
            setPreviewError('');
            setPreviewErrorCanPost(true);
            previewRequestRef.current += 1;
            autoLinkTitleRef.current = '';
            autoTopicTitleRef.current = '';
            setPreviewLoading(false);
            setIsGeneratingPreview(false);
            setTagSuggestions([]);
            getTags().then((tags) => setAvailableTags(tags));
            // A post kept on this device for this place comes back as it was written, with its key.
            const kept = draftPlaceKey ? readDraft('post', draftPlaceKey, readKeptPostDraft) : null;
            setDraftKeptAt(kept?.keptAt ?? null);
            if (kept) applySnapshot(kept.value.snapshot, kept.value.publishKey);
        }
    }, [
        defaultTagsValue,
        defaultTheme,
        defaultTopic,
        initialData,
        isOpen,
        reset,
        requestedType,
        restoredDraft,
        type,
        isForceOpen,
        groupContext,
        retireUploads,
        resetBookSearch,
        clearReview,
        discardNonce,
        draftPlaceKey,
    ]);

    useEffect(() => {
        if (!restoredDraft || initialData) return;
        const snapshot = restoredDraft.snapshot;
        if (snapshot && snapshot.origin !== postDraftOrigin()) return;
        retireUploads();
        resetBookSearch();
        // Undo is an external command that restores the complete controlled draft.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setShowMediaLibrary(false);
        setShowAttachmentLibrary(false);
        setIsForceOpen(true);
        onRestore?.();
        clearReview();
        setDraftKeptAt(null);
        if (snapshot) {
            applySnapshot(snapshot, null);
        } else {
            setPublishKey(null);
            reset({
                content: restoredDraft.payload.content,
                title: restoredDraft.payload.iarf_topic_title || '',
                tags: restoredDraft.payload.tags.join(', '),
                theme: restoredDraft.payload.theme || '',
            });
            setAttachments(restoredDraft.payload.attachments || []);
        }
        clearRestoredDraft();
    }, [
        restoredDraft,
        initialData,
        reset,
        clearRestoredDraft,
        onRestore,
        retireUploads,
        resetBookSearch,
        clearReview,
    ]);

    // Only an edit with changes is held as unsaved work here. A new post stays on this device,
    // and an edit without changes holds nothing, so closing those never asks about other editors.
    const editChanged =
        Boolean(initialData) &&
        (isOpen || isForceOpen) &&
        (isDirty ||
            JSON.stringify(attachments) !== JSON.stringify(initialData?.iarf_attachments ?? []));
    useUnsavedWork(editChanged);
    const closeComposer = async () => {
        // Closing an edit with changes asks first; the question covers every editor that holds work.
        if (editChanged && !(await confirmLeaving())) return;
        retireUploads();
        cancelBookRetrieval();
        previewRequestRef.current += 1;
        setShowMediaLibrary(false);
        setShowAttachmentLibrary(false);
        setIsForceOpen(false);
        onClose();
    };
    useEffect(() => {
        if (!(isOpen || isForceOpen)) flushDraft();
    }, [flushDraft, isForceOpen, isOpen]);

    const handleTagChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const val = e.target.value;
        // Simple logic: autocomplete the last comma-separated value
        const parts = val.split(',');
        const currentInput = parts[parts.length - 1].trim();

        if (currentInput.length > 0) {
            const escapedInput = currentInput.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(`^${escapedInput}`, 'i');
            const suggestions = availableTags.filter(
                (t) => regex.test(t) && t.toLowerCase() !== currentInput.toLowerCase(),
            );
            setTagSuggestions(suggestions.slice(0, 5));
        } else {
            setTagSuggestions([]);
        }
    };

    const addTag = (tag: string) => {
        const val = getValues('tags');
        const parts = val.split(',');
        parts.pop(); // remove partial
        parts.push(tag);
        const newVal = parts.join(', ') + ', ';
        setValue('tags', newVal);
        setTagSuggestions([]);
    };

    const removeAttachment = (index: number) => {
        setAttachments((prev) => prev.filter((_, i) => i !== index));
    };

    // Invalidate a stale preview as soon as the URL no longer matches it.
    // Normalization keeps scheme-less edits ("example.com/x") comparable.
    // This runs in the URL field's change handler (not an effect), so no
    // render-sync setState is involved.
    const clearLinkPicture = () => {
        linkPictureRequestRef.current = null;
        setLinkPicture(null);
    };
    // Starts the copy in the background. Nothing is shown until the copy exists.
    const startLinkPictureCopy = (sourceUrl: string | undefined) => {
        clearLinkPicture();
        if (!sourceUrl) return;
        const request = {
            sourceUrl,
            copy: requestLinkPictureCopy(sourceUrl, copyLinkPreviewPicture),
        };
        linkPictureRequestRef.current = request;
        void request.copy.then((attachment) => {
            if (linkPictureRequestRef.current !== request || !attachment) return;
            setLinkPicture({ sourceUrl, attachment });
        });
    };
    const clearStalePreviewForUrlChange = () => {
        clearLinkPicture();
        setLinkPreview(null);
        setLinkPreviewUrl(null);
        setPreviewError('');
        setPreviewErrorCanPost(true);
        // Drop an auto-suggested title when it was never manually edited, so
        // the next preview can suggest the new page title. A manual edit is
        // never cleared here.
        if (autoLinkTitleRef.current && getValues('link_title') === autoLinkTitleRef.current) {
            setValue('link_title', '');
        }
        if (autoTopicTitleRef.current && getValues('title') === autoTopicTitleRef.current) {
            setValue('title', '');
        }
        autoLinkTitleRef.current = '';
        autoTopicTitleRef.current = '';
    };

    const handleLinkUrlChange = (next: string) => {
        if (!next) {
            if (
                linkPreview !== null ||
                linkPreviewUrl !== null ||
                previewError ||
                autoLinkTitleRef.current ||
                autoTopicTitleRef.current
            ) {
                clearStalePreviewForUrlChange();
            }
            return;
        }
        const normalized = normalizeLinkUrlForPreview(next);
        if (!normalized) return;
        if (linkPreviewUrl && normalized !== linkPreviewUrl) {
            clearStalePreviewForUrlChange();
        }
    };

    // Fence in-flight preview requests across modal close/reopen/type switch.
    useEffect(
        () => () => {
            previewRequestRef.current += 1;
        },
        [isOpen, isForceOpen, requestedType],
    );

    const fetchPreview = async () => {
        const rawUrl = getValues('link_url') ?? linkUrl ?? '';
        const normalizedUrl = normalizeLinkUrlForPreview(rawUrl);
        if (!normalizedUrl) {
            previewRequestRef.current += 1;
            setPreviewLoading(false);
            clearLinkPicture();
            setLinkPreview(null);
            setLinkPreviewUrl(null);
            setPreviewError(
                __(
                    'Enter a valid public HTTP or HTTPS URL, e.g. https://example.com/article.',
                    'iarf-network',
                ),
            );
            setPreviewErrorCanPost(false);
            return;
        }
        const request = ++previewRequestRef.current;
        setPreviewLoading(true);
        setPreviewError('');
        setPreviewErrorCanPost(true);
        try {
            const res = await getLinkPreview(normalizedUrl);
            if (request !== previewRequestRef.current) return;
            // Drop late responses when the user kept typing or the modal reset.
            if (normalizeLinkUrlForPreview(getValues('link_url')) !== normalizedUrl) return;
            setLinkPreview(res);
            setLinkPreviewUrl(normalizedUrl);
            startLinkPictureCopy(res.image);
            // Suggest the fetched title only when the field is empty or still
            // holds our previous suggestion; a manual edit is never overwritten.
            if (res.title) {
                const currentLinkTitle = getValues('link_title');
                if (!currentLinkTitle || currentLinkTitle === autoLinkTitleRef.current) {
                    setValue('link_title', res.title);
                    autoLinkTitleRef.current = res.title;
                }
                if (requiresTopicTitle) {
                    const currentTopic = getValues('title');
                    if (!currentTopic || currentTopic === autoTopicTitleRef.current) {
                        setValue('title', res.title);
                        autoTopicTitleRef.current = res.title;
                    }
                }
            }
        } catch (e) {
            if (request !== previewRequestRef.current) return;
            if (normalizeLinkUrlForPreview(getValues('link_url')) !== normalizedUrl) return;
            clearLinkPicture();
            setLinkPreview(null);
            setLinkPreviewUrl(null);
            const status = getApiErrorStatus(e);
            setPreviewError(
                status === 413
                    ? __('This page is too large to preview.', 'iarf-network')
                    : getApiErrorMessage(
                          e,
                          __('Could not load a preview for this link.', 'iarf-network'),
                      ),
            );
            setPreviewErrorCanPost(true);
        } finally {
            if (request === previewRequestRef.current) setPreviewLoading(false);
        }
    };

    const onSubmit = async (data: PostFormValues, previewOnly = false) => {
        if (hasPendingBookRetrieval()) {
            toast.warning(
                __('Please wait for book retrieval to finish before posting.', 'iarf-network'),
            );
            return;
        }
        if (hasPendingUploads()) {
            toast.warning(
                __('Please wait for image uploads to finish before posting.', 'iarf-network'),
            );
            return;
        }
        // Snapshot only a preview fetched for the submitted URL, so Undo
        // cannot resurrect a stale card after the URL changed.
        const submittedPreviewUrl = normalizeLinkUrlForPreview(data.link_url);
        const submittedPreviewMatches = Boolean(
            linkPreview &&
            linkPreviewUrl &&
            submittedPreviewUrl &&
            submittedPreviewUrl === linkPreviewUrl,
        );
        const snapshot: PostDraftSnapshot = structuredClone({
            origin: postDraftOrigin(),
            type,
            values: data,
            attachments,
            notificationAudience,
            notificationSubject,
            isAnnouncement,
            selectedBook,
            recommendationKind,
            manualEntry,
            savedRecommendation,
            libraryDestination,
            linkPreview: submittedPreviewMatches ? linkPreview : null,
            linkPicture: submittedPreviewMatches ? linkPicture : null,
            showBulkAdd,
            bulkAddText,
        });
        let tags = data.tags
            ? data.tags
                  .split(',')
                  .map((t: string) => t.trim())
                  .filter(Boolean)
            : [];

        // Handle Announcement Toggle
        if (courseContext) {
            // Remove any existing type tags first to avoid duplicates/conflicts
            const cleanTags = tags.filter(
                (t: string) => t !== 'type:discussion' && t !== 'type:announcement',
            );
            if (isAnnouncement) {
                cleanTags.push('type:announcement');
            } else {
                cleanTags.push('type:discussion');
            }
            data.postTypeTag = isAnnouncement ? 'type:announcement' : 'type:discussion';
            data.tags = cleanTags.join(', ');
            tags = cleanTags;
        }

        const submissionAttachments = [...attachments];

        if (type === 'recommend') {
            if (!selectedBook?.title.trim()) {
                toast.warning(__('Select a resource or enter its title manually.', 'iarf-network'));
                return;
            }
            const escape = (value: string) =>
                value
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;');
            const coverHtml =
                selectedBook.thumbnail_url && /^https?:\/\//i.test(selectedBook.thumbnail_url)
                    ? `<p><img src="${escape(selectedBook.thumbnail_url)}" alt="${escape(selectedBook.title)}" width="120"></p>`
                    : '';
            const recommendationPayload = (card: string): ActivityPostPayload => ({
                attachments: submissionAttachments,
                content: data.content + card,
                title: data.title.trim(),
                iarf_topic_title: data.title.trim(),
                theme: data.theme,
                tags: [...new Set([...tags, 'recommendation'])],
                notification_subject: notificationSubject.trim() || undefined,
                notification_audience: notificationAudience
                    ? {
                          mode: notificationAudience.mode,
                          user_ids: notificationAudience.user_ids || [],
                      }
                    : undefined,
            });
            const libraryItem = selectedBook.libraryItem;
            if (libraryItem) {
                // Already in the Library: link to the item, and create or change no Library entry.
                if (!/^https?:\/\//i.test(libraryItem.permalink)) {
                    toast.warning(
                        __('Select a resource or enter its title manually.', 'iarf-network'),
                    );
                    return;
                }
                const byline = selectedBook.author?.trim() || '';
                const summary = truncateRecommendationSummary(selectedBook.description || '');
                const card = `${coverHtml}<blockquote><p><strong>Recommended from the ${escape(networkShortName())} Library</strong></p><p><a href="${escape(libraryItem.permalink)}" target="_blank" rel="noopener noreferrer"><strong>${escape(selectedBook.title.trim())}</strong></a></p>${byline ? `<p>${escape(byline)}</p>` : ''}${summary ? `<p>${escape(summary)}</p>` : ''}</blockquote>`;
                await reviewKeyed(recommendationPayload(card), snapshot, previewOnly);
                return;
            }
            const sourceUrl = selectedBook.infoLink || selectedBook.previewLink || '';
            try {
                if (!['https:', 'http:'].includes(new URL(sourceUrl).protocol)) throw new Error();
            } catch {
                toast.warning(
                    __('Add a valid public HTTP or HTTPS URL for this resource.', 'iarf-network'),
                );
                return;
            }
            const authors =
                selectedBook.authors || (selectedBook.author ? [selectedBook.author.trim()] : []);
            const saveToGroup = Boolean(groupContext) && libraryDestination === 'group';
            if (
                saveToGroup &&
                (loadingGroupLibrary ||
                    groupLibraryError ||
                    (!groupCollection && !groupContext?.canManageLibrary))
            ) {
                toast.warning(
                    loadingGroupLibrary
                        ? __('The group library is loading.', 'iarf-network')
                        : groupLibraryError
                          ? __(
                                'The group library could not be loaded. Please try again.',
                                'iarf-network',
                            )
                          : __(
                                'A group administrator needs to enable the group library first.',
                                'iarf-network',
                            ),
                );
                return;
            }
            const libraryPayload = {
                title: selectedBook.title.trim(),
                description: selectedBook.description || '',
                type_slug: recommendationKind,
                is_recommendation: true,
                status: 'publish',
                post_to_activity: false,
                submission_reason: groupContext && !saveToGroup ? '' : data.content,
                visibility: saveToGroup ? ('private' as const) : ('public' as const),
                is_unlisted: saveToGroup,
                collections: saveToGroup && groupCollection ? [groupCollection.id] : [],
                authors: authors.filter(Boolean).map((name) => ({ name, role: 'Author' })),
                identifier_1:
                    recommendationKind === 'book'
                        ? selectedBook.isbn || selectedBook.isbn13 || selectedBook.isbn10 || ''
                        : '',
                publisher: selectedBook.publisher || '',
                date_display: selectedBook.publication_date || selectedBook.year || '',
                tags,
                thumbnail_id: selectedBook.thumbnail_id || 0,
                versions: [{ source_type: 'url', source_value: sourceUrl }],
            };
            const label = recommendationKind[0].toUpperCase() + recommendationKind.slice(1);
            // Catalogue descriptions arrive as HTML and can run to thousands of characters:
            // the post carries a short plain summary, the Library entry the whole text.
            const summary = truncateRecommendationSummary(
                htmlToPlainText(selectedBook.description || ''),
            );
            const card = `${coverHtml}<blockquote><p><strong>Recommended ${label.toLowerCase()}</strong></p><p><a href="${escape(sourceUrl)}" target="_blank" rel="noopener noreferrer"><strong>${escape(selectedBook.title)}</strong></a></p>${authors.length ? `<p>${escape(authors.join(', '))}</p>` : ''}${summary ? `<p>${escape(summary)}</p>` : ''}</blockquote>`;
            const payload = recommendationPayload(
                card + (recommendationKind === 'video' ? videoEmbedHtml(sourceUrl) : ''),
            );
            await reviewKeyed(payload, snapshot, previewOnly, async (finalPayload) => {
                // Keep the created Library ID in the recoverable draft if the Network write fails.
                if (saveToGroup && !libraryPayload.collections.length && groupContext) {
                    const existing = await getGroupLibraryCollections(groupContext.id);
                    const collection =
                        existing[0] ||
                        (await createGroupLibraryCollection(groupContext.id, groupContext.name));
                    libraryPayload.collections = [collection.id];
                    queryClient.setQueryData(['group-library-col', groupContext.id], collection);
                }
                const item = snapshot.savedRecommendation
                    ? await updateLibraryRecommendation(
                          snapshot.savedRecommendation.id,
                          libraryPayload,
                      )
                    : await createLibraryItem(libraryPayload);
                snapshot.savedRecommendation = { id: item.id, revision: item.content_revision };
                const result = await onPost(finalPayload);
                void queryClient.invalidateQueries({
                    predicate: (query) => /library/.test(String(query.queryKey[0])),
                });
                return result;
            });
            return;
        }

        // 1. Construct Base Payload
        const topicTitle = typeof data.title === 'string' ? data.title.trim() : data.title;
        const basePayload: Omit<ActivityPostPayload, 'content'> = {
            tags: tags,
            iarf_topic_title: topicTitle,
            title: topicTitle,
            theme: data.theme,
            component: 'activity',
            postTypeTag: data.postTypeTag,
            notification_subject: notificationSubject.trim() || undefined,
            notification_audience: notificationAudience
                ? {
                      mode: notificationAudience.mode,
                      user_ids: notificationAudience.user_ids || [],
                  }
                : undefined,
        };

        const handlePost = async (payload: ActivityPostPayload) =>
            reviewKeyed(payload, snapshot, previewOnly);

        if (type === 'poll') {
            const preparedPoll = prepareOpinionPoll(
                data.poll.question,
                data.poll.options.map((option) => option.value),
            );
            if (!preparedPoll.question || preparedPoll.options.length < 2) {
                toast.warning(__('Please add a question and at least 2 options.', 'iarf-network'));
                return;
            }
            if (preparedPoll.question.length > MAX_OPINION_POLL_TEXT_LENGTH) {
                toast.warning(
                    sprintf(
                        /* translators: %d: the maximum number of characters. */
                        __('Poll questions may contain at most %d characters.', 'iarf-network'),
                        MAX_OPINION_POLL_TEXT_LENGTH,
                    ),
                );
                return;
            }
            if (preparedPoll.oversizedOptions.length > 0) {
                toast.warning(
                    sprintf(
                        /* translators: %d: the maximum number of characters. */
                        _n(
                            'Each poll option may contain at most %d character.',
                            'Each poll option may contain at most %d characters.',
                            MAX_OPINION_POLL_TEXT_LENGTH,
                            'iarf-network',
                        ),
                        MAX_OPINION_POLL_TEXT_LENGTH,
                    ),
                );
                return;
            }
            if (preparedPoll.duplicateOptions.length > 0) {
                toast.warning(__('Poll options must be unique.', 'iarf-network'));
                return;
            }
            if (preparedPoll.options.length > MAX_OPINION_POLL_OPTIONS) {
                toast.warning(
                    sprintf(
                        /* translators: %d: the maximum number of poll options. */
                        _n(
                            'A poll may contain at most %d option.',
                            'A poll may contain at most %d options.',
                            MAX_OPINION_POLL_OPTIONS,
                            'iarf-network',
                        ),
                        MAX_OPINION_POLL_OPTIONS,
                    ),
                );
                return;
            }

            await handlePost({
                ...basePayload,
                iarf_topic_title: topicTitle || preparedPoll.question,
                title: topicTitle || preparedPoll.question,
                content: data.content,
                attachments: submissionAttachments,
                type: 'poll',
                poll: opinionPollRequest(preparedPoll, data.poll),
            });
        } else if (type === 'image') {
            if (
                (!data.image_url ||
                    (Array.isArray(data.image_url) && data.image_url.length === 0)) &&
                submissionAttachments.length === 0
            ) {
                toast.warning(__('Please select an image or diagram', 'iarf-network'));
                return;
            }

            if (data.image_url) {
                const imgs: Array<MediaLibraryItem | string> = Array.isArray(data.image_url)
                    ? data.image_url
                    : [data.image_url];
                imgs.forEach((img) => {
                    const attachment: ActivityAttachment =
                        typeof img === 'string'
                            ? { url: img, type: 'image/jpeg', name: 'Image', attachment_id: 0 }
                            : mediaItemToActivityAttachment(img);
                    if (!submissionAttachments.some((a) => a.url === attachment.url)) {
                        submissionAttachments.push(attachment);
                    }
                });
            }

            await handlePost({
                ...basePayload,
                content: data.content,
                attachments: submissionAttachments,
            });
        } else if (type === 'video') {
            let videoHtml = '';

            if (data.uploaded_video_url) {
                const vid = data.uploaded_video_url;
                const url = typeof vid === 'string' ? vid : vid.source_url || vid.url || '';
                const attachmentId = typeof vid === 'object' ? Number(vid.id) || 0 : 0;
                const mimeType =
                    typeof vid === 'object'
                        ? vid.mime_type || vid.mime || 'video/mp4'
                        : 'video/mp4';
                const name = typeof vid === 'object' ? getMediaTitle(vid) : 'Video';
                if (!submissionAttachments.some((a) => a.url === url)) {
                    submissionAttachments.push({
                        url: url,
                        type: mimeType,
                        name: name,
                        attachment_id: attachmentId,
                    });
                }
            } else if (data.video_url) {
                videoHtml = videoEmbedHtml(data.video_url);
                if (!videoHtml) {
                    toast.warning(__('Enter a YouTube or Vimeo video URL.', 'iarf-network'));
                    return;
                }
            } else if (submissionAttachments.length === 0) {
                toast.warning(__('Please select a video or enter a URL', 'iarf-network'));
                return;
            }

            await handlePost({
                ...basePayload,
                content: (data.content || '') + videoHtml,
                attachments: submissionAttachments,
            });
        } else if (type === 'link') {
            if (!data.link_url && !initialData) {
                toast.warning(__('Please enter a link URL', 'iarf-network'));
                return;
            }

            const rawUrl = typeof data.link_url === 'string' ? data.link_url.trim() : '';
            const normalizedSubmitUrl = rawUrl ? normalizeLinkUrlForPreview(rawUrl) : null;
            if (rawUrl && !normalizedSubmitUrl) {
                toast.warning(
                    __(
                        'Enter a valid public HTTP or HTTPS URL, e.g. https://example.com/article.',
                        'iarf-network',
                    ),
                );
                return;
            }
            const url = normalizedSubmitUrl || rawUrl;
            // The card gets a picture only when its copy is ready within the wait; otherwise it has none.
            const pictureRequest = linkPictureRequestRef.current;
            const picture =
                pictureRequest &&
                linkPreview?.image &&
                pictureRequest.sourceUrl === linkPreview.image &&
                linkPreviewUrl &&
                normalizeLinkUrlForPreview(url) === linkPreviewUrl
                    ? await waitForLinkPictureCopy(pictureRequest.copy)
                    : null;
            let linkCard: LinkCard | null = null;
            let linkTopicTitle = topicTitle;

            if (url) {
                let domain = '';
                try {
                    domain = new URL(url).hostname;
                } catch {}
                // Only reuse a fetched preview when it was fetched for this exact URL.
                const previewMatches = Boolean(
                    linkPreview &&
                    linkPreviewUrl &&
                    normalizeLinkUrlForPreview(url) === linkPreviewUrl,
                );
                const finalPreview = (previewMatches && linkPreview) || {
                    title: url,
                    domain,
                    description: '',
                    image: '',
                    url,
                };

                const cardTitle = data.link_title || finalPreview.title || url;
                linkTopicTitle = topicTitle || (requiresTopicTitle ? cardTitle : '');
                const desc = finalPreview.description || '';
                linkCard = {
                    url,
                    domain: finalPreview.domain || domain,
                    title: cardTitle,
                    description: desc,
                    pictureUrl: pictureUrlOf(picture),
                    pictureId: pictureIdOf(picture),
                };
            }

            const linkPost = linkPostPayload(data.content || '', linkCard, submissionAttachments);
            await handlePost({
                ...basePayload,
                iarf_topic_title: linkTopicTitle,
                title: linkTopicTitle,
                content: linkPost.content,
                attachments: linkPost.attachments,
            });
        } else {
            // Standard Post
            await handlePost({
                ...basePayload,
                content: data.content,
                attachments: submissionAttachments,
            });
        }
    };

    const isEffectivelyOpen = isOpen || isForceOpen;

    const titleId = useId();
    const dialog = useModalDialog(() => void closeComposer(), { closeOnBackdrop: false });

    if (!isEffectivelyOpen) return null;

    const getModalTitle = () => {
        if (type === 'image') return __('Post a Photo or Diagram', 'iarf-network');
        if (type === 'video') return __('Post a Video', 'iarf-network');
        if (type === 'link') return __('Post a Link', 'iarf-network');
        if (type === 'poll') return __('Create Poll', 'iarf-network');
        if (type === 'recommend') {
            if (recommendationKind === 'article') return __('Recommend an article', 'iarf-network');
            if (recommendationKind === 'video') return __('Recommend a video', 'iarf-network');
            return __('Recommend a book', 'iarf-network');
        }
        return title;
    };

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 bg-black/60 backdrop-blur-sm flex items-center justify-center z-[2000] p-0 sm:p-4 iarf-modal-scope"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white w-full h-dvh max-h-dvh sm:h-auto sm:max-h-[90vh] sm:max-w-2xl sm:rounded-2xl shadow-2xl animate-fade-in-up flex flex-col overflow-hidden relative"
                    onDragOver={handleDragOver}
                    onDragLeave={handleDragLeave}
                    onDrop={handleDrop}
                >
                    {isDragging && (
                        <div className="absolute inset-0 bg-primary/10 border-4 border-dashed border-primary rounded-2xl flex flex-col items-center justify-center pointer-events-none z-[10070] backdrop-blur-[1px] transition-all">
                            <div className="bg-white px-6 py-4 rounded-xl shadow-xl flex flex-col items-center gap-3 text-primary border border-primary/20">
                                <Icon name="cloud-arrow-up" className="text-5xl animate-bounce" />
                                <span className="font-heading font-bold text-lg">
                                    {__('Drop images to upload', 'iarf-network')}
                                </span>
                                <span className="text-xs text-gray-500">
                                    {type === 'image'
                                        ? __('Photos and diagrams will be posted', 'iarf-network')
                                        : __('Images will be added as attachments', 'iarf-network')}
                                </span>
                            </div>
                        </div>
                    )}

                    {/* Header */}
                    <HeaderRow
                        size="sm"
                        className="px-6 py-4 pt-[max(1rem,env(safe-area-inset-top))] border-b border-gray-100 shrink-0 bg-white z-10"
                        actions={
                            <IconButton
                                disabled={isPublishing}
                                onClick={() => void closeComposer()}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                iconClassName="text-lg"
                                aria-label={__('Close post dialog', 'iarf-network')}
                            />
                        }
                    >
                        <h2 id={titleId} className="text-xl font-heading font-bold text-gray-900">
                            {getModalTitle()}
                        </h2>
                    </HeaderRow>

                    <form
                        onSubmit={(event) => void handleSubmit((data) => onSubmit(data))(event)}
                        className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-6 py-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] custom-scrollbar"
                    >
                        {!review && draftKeptAt !== null && (
                            <DraftNotice
                                keptAt={draftKeptAt}
                                onDiscard={discardDraft}
                                className="mb-4"
                            />
                        )}
                        {/* Meta Data Block (Theme / Topic / Tags) */}
                        <div hidden={Boolean(review)}>
                            {showTopic && type !== 'recommend' && (
                                <div className="bg-gray-50 rounded-xl border border-gray-200 p-5 mb-6 space-y-5">
                                    <div
                                        className={`grid grid-cols-1 ${themes.length > 0 && !hideThemeSelector ? 'md:grid-cols-2' : ''} gap-5`}
                                    >
                                        {themes.length > 0 && !hideThemeSelector && (
                                            <div>
                                                <FieldLabel
                                                    htmlFor={`${fieldId}-theme`}
                                                    label={__('Theme', 'iarf-network')}
                                                    subtext={__(
                                                        'Themes act as separate Forums.',
                                                        'iarf-network',
                                                    )}
                                                />
                                                <div className="relative">
                                                    <select
                                                        id={`${fieldId}-theme`}
                                                        aria-describedby={`${fieldId}-theme-help`}
                                                        {...register('theme')}
                                                        className="iarf-input cursor-pointer"
                                                    >
                                                        <option value="">
                                                            {__('General', 'iarf-network')}
                                                        </option>
                                                        {themes.map((t) => (
                                                            <option key={t.slug} value={t.slug}>
                                                                {t.label}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            </div>
                                        )}

                                        <div>
                                            <FieldLabel
                                                label={
                                                    requiresTopicTitle
                                                        ? __('Topic Title', 'iarf-network')
                                                        : __(
                                                              'Topic Title (optional)',
                                                              'iarf-network',
                                                          )
                                                }
                                                htmlFor={topicTitleId}
                                                required={requiresTopicTitle}
                                                subtext={__(
                                                    'This defines the Thread subject.',
                                                    'iarf-network',
                                                )}
                                            />
                                            <input
                                                id={topicTitleId}
                                                aria-required={requiresTopicTitle}
                                                aria-invalid={Boolean(errors.title)}
                                                aria-describedby={
                                                    errors.title
                                                        ? `${topicTitleId}-error`
                                                        : undefined
                                                }
                                                {...register('title', {
                                                    validate: (value) => {
                                                        if (!requiresTopicTitle) return true;
                                                        if (String(value || '').trim()) return true;
                                                        if (type === 'link') {
                                                            const currentPreviewTitle =
                                                                linkPreview &&
                                                                linkPreviewUrl &&
                                                                normalizeLinkUrlForPreview(
                                                                    getValues('link_url'),
                                                                ) === linkPreviewUrl
                                                                    ? linkPreview.title
                                                                    : '';
                                                            const fallbackTitle =
                                                                getValues('link_title') ||
                                                                currentPreviewTitle ||
                                                                getValues('link_url');
                                                            if (String(fallbackTitle || '').trim())
                                                                return true;
                                                        }
                                                        return __(
                                                            'Topic title is required for posts in a theme.',
                                                            'iarf-network',
                                                        );
                                                    },
                                                })}
                                                className="iarf-input"
                                                placeholder={__(
                                                    'e.g. Thoughts on Annual Report',
                                                    'iarf-network',
                                                )}
                                                autoComplete="off"
                                            />
                                            {errors.title && (
                                                <p
                                                    id={`${topicTitleId}-error`}
                                                    role="alert"
                                                    className="mt-2 text-sm font-medium text-red-600"
                                                >
                                                    {String(
                                                        errors.title.message ||
                                                            __(
                                                                'Topic title is required for posts in a theme.',
                                                                'iarf-network',
                                                            ),
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Type Selection for Instructors - NEW TOGGLE STYLE */}
                            {courseContext && courseContext.isInstructor && type !== 'poll' && (
                                <div className="mb-6 flex items-center justify-between bg-gray-50 p-4 rounded-xl border border-gray-100">
                                    <div>
                                        <div className="font-bold text-gray-800 text-sm flex items-center gap-2">
                                            <span id={`${fieldId}-announcement`}>
                                                {__('Mark as Announcement', 'iarf-network')}
                                            </span>
                                            {isAnnouncement && (
                                                <span className="bg-red-100 text-red-600 text-[11px] px-2 py-0.5 rounded-full uppercase tracking-wider font-extrabold">
                                                    {__('Active', 'iarf-network')}
                                                </span>
                                            )}
                                        </div>
                                        <p
                                            id={`${fieldId}-announcement-help`}
                                            className="text-xs text-gray-500 mt-1 max-w-sm"
                                        >
                                            {__(
                                                'Announcements notify all students after the posting grace period and appear in the dedicated filter.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    </div>
                                    <label className="relative inline-flex items-center cursor-pointer">
                                        <input
                                            type="checkbox"
                                            className="sr-only peer"
                                            aria-labelledby={`${fieldId}-announcement`}
                                            aria-describedby={`${fieldId}-announcement-help`}
                                            checked={isAnnouncement}
                                            onChange={(e) => setIsAnnouncement(e.target.checked)}
                                        />
                                        <div className="w-11 h-6 bg-gray-200 peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-primary rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-red-500"></div>
                                    </label>
                                </div>
                            )}

                            {/* Dynamic Content Based on Type */}
                            <div className="space-y-6">
                                {type === 'recommend' ? (
                                    // The steps follow what the member does: what it is, find it,
                                    // the chosen item, why they recommend it, where it is saved.
                                    <div className="flex flex-col gap-6" data-recommend-steps="">
                                        <fieldset
                                            className="m-0 min-w-0 border-0 p-0"
                                            data-recommend-step="kind"
                                        >
                                            <legend
                                                className={`${composerLabelClassName} mb-2 p-0`}
                                            >
                                                {__(
                                                    'What would you like to recommend?',
                                                    'iarf-network',
                                                )}
                                            </legend>
                                            <div
                                                className="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-1"
                                                role="group"
                                                aria-label={__(
                                                    'Recommendation type',
                                                    'iarf-network',
                                                )}
                                            >
                                                {(['book', 'article', 'video'] as const).map(
                                                    (kind) => (
                                                        <button
                                                            key={kind}
                                                            type="button"
                                                            aria-pressed={
                                                                recommendationKind === kind
                                                            }
                                                            onClick={() => {
                                                                cancelBookRetrieval();
                                                                setRecommendationKind(kind);
                                                                setSelectedBook(
                                                                    kind === 'book'
                                                                        ? null
                                                                        : { title: '' },
                                                                );
                                                                setManualEntry(kind !== 'book');
                                                            }}
                                                            className={`composer-segment-option rounded-md px-3 py-2 text-sm font-semibold ${recommendationKind === kind ? 'is-selected bg-white text-primary shadow-sm' : 'text-gray-600 hover:bg-white'}`}
                                                        >
                                                            {recommendationKindLabels()[kind]}
                                                        </button>
                                                    ),
                                                )}
                                            </div>
                                        </fieldset>
                                        {!selectedBook ? (
                                            <div data-recommend-step="find">
                                                <PostBookSearchPanel
                                                    retrieval={bookRetrieval}
                                                    onManualEntry={() => {
                                                        cancelBookRetrieval();
                                                        setManualEntry(true);
                                                        setSelectedBook(
                                                            (current) => current || { title: '' },
                                                        );
                                                    }}
                                                />
                                            </div>
                                        ) : (
                                            <>
                                                <div
                                                    className="animate-fade-in flex flex-col gap-4"
                                                    data-recommend-step="item"
                                                >
                                                    {recommendationKind === 'book' &&
                                                        (manualEntry ? (
                                                            <div>
                                                                <button
                                                                    type="button"
                                                                    onClick={searchForAnotherBook}
                                                                    className="text-sm font-semibold text-primary underline-offset-4 hover:underline"
                                                                >
                                                                    {__(
                                                                        'Search for a different book',
                                                                        'iarf-network',
                                                                    )}
                                                                </button>
                                                            </div>
                                                        ) : (
                                                            <BookPickSummary
                                                                book={selectedBook}
                                                                onSearchAgain={searchForAnotherBook}
                                                                coverControl={
                                                                    pickedLibraryItem ? undefined : (
                                                                        <RecommendationCover
                                                                            value={selectedBook}
                                                                            onChange={
                                                                                setSelectedBook
                                                                            }
                                                                            showImage={false}
                                                                        />
                                                                    )
                                                                }
                                                            />
                                                        ))}
                                                    {!pickedLibraryItem && (
                                                        <RecommendationDetails
                                                            value={selectedBook}
                                                            kind={recommendationKind}
                                                            onChange={setSelectedBook}
                                                            showCover={
                                                                recommendationKind !== 'book' ||
                                                                manualEntry
                                                            }
                                                        />
                                                    )}
                                                </div>

                                                <div data-recommend-step="why">
                                                    <FieldLabel
                                                        label={__(
                                                            'Why do you recommend this?',
                                                            'iarf-network',
                                                        )}
                                                    />
                                                    <Controller
                                                        name="content"
                                                        control={control}
                                                        render={({ field }) => (
                                                            <RichTextEditor
                                                                onPictures={addPictures}
                                                                ariaLabel={__(
                                                                    'Why do you recommend this?',
                                                                    'iarf-network',
                                                                )}
                                                                {...notificationAudienceEditorProps}
                                                                value={field.value}
                                                                onChange={field.onChange}
                                                                placeholder={__(
                                                                    'Share your thoughts, key takeaways, or relevance...',
                                                                    'iarf-network',
                                                                )}
                                                                minHeightClass="min-h-[180px]"
                                                            />
                                                        )}
                                                    />
                                                </div>

                                                <div
                                                    className="flex flex-col gap-3"
                                                    data-recommend-step="destination"
                                                >
                                                    {groupContext && !pickedLibraryItem && (
                                                        <fieldset
                                                            className="m-0 min-w-0 border-0 p-0"
                                                            disabled={Boolean(savedRecommendation)}
                                                        >
                                                            <legend
                                                                className={`${composerLabelClassName} mb-2 p-0`}
                                                            >
                                                                {__(
                                                                    'Save the recommendation to',
                                                                    'iarf-network',
                                                                )}
                                                            </legend>
                                                            <div className="grid gap-2">
                                                                {(
                                                                    [
                                                                        [
                                                                            'group',
                                                                            __(
                                                                                'Group library',
                                                                                'iarf-network',
                                                                            ),
                                                                            interpolate(
                                                                                __(
                                                                                    'Available to members of <name/>. Group admins can manage it; you remain credited.',
                                                                                    'iarf-network',
                                                                                ),
                                                                                {
                                                                                    name: (
                                                                                        <span>
                                                                                            {
                                                                                                groupContext.name
                                                                                            }
                                                                                        </span>
                                                                                    ),
                                                                                },
                                                                            ),
                                                                        ],
                                                                        [
                                                                            'public',
                                                                            __(
                                                                                'Public library',
                                                                                'iarf-network',
                                                                            ),
                                                                            __(
                                                                                'Submitted to the public catalogue, subject to Library review. Your message stays in this group.',
                                                                                'iarf-network',
                                                                            ),
                                                                        ],
                                                                    ] as const
                                                                ).map(([value, label, help]) => (
                                                                    <label
                                                                        key={value}
                                                                        className="composer-destination-option cursor-pointer rounded-lg border border-gray-200 bg-white px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-blue-50 has-[:disabled]:cursor-not-allowed"
                                                                    >
                                                                        {/* The modal scope forces labels to display: block, so the row lives inside. */}
                                                                        <span className="flex items-start gap-3">
                                                                            <input
                                                                                type="radio"
                                                                                name="library-destination"
                                                                                value={value}
                                                                                checked={
                                                                                    libraryDestination ===
                                                                                    value
                                                                                }
                                                                                onChange={() =>
                                                                                    setLibraryDestination(
                                                                                        value,
                                                                                    )
                                                                                }
                                                                                className="mt-0.5 h-4 w-4 shrink-0"
                                                                            />
                                                                            <span className="min-w-0">
                                                                                <span className="block text-sm font-semibold text-gray-800">
                                                                                    {label}
                                                                                </span>
                                                                                <span
                                                                                    className={`block ${composerHelpClassName}`}
                                                                                >
                                                                                    {help}
                                                                                </span>
                                                                            </span>
                                                                        </span>
                                                                    </label>
                                                                ))}
                                                            </div>
                                                        </fieldset>
                                                    )}
                                                    <p
                                                        className={`m-0 ${composerHelpClassName}`}
                                                        data-recommend-outcome=""
                                                    >
                                                        {pickedLibraryItem ? (
                                                            sprintf(
                                                                /* translators: %s: short name of the organisation. */
                                                                __(
                                                                    'Your recommendation appears in this discussion, with a link to this item in the %s Library.',
                                                                    'iarf-network',
                                                                ),
                                                                networkShortName(),
                                                            )
                                                        ) : (
                                                            <>
                                                                {__(
                                                                    'Your recommendation appears in this discussion.',
                                                                    'iarf-network',
                                                                )}{' '}
                                                                {groupContext &&
                                                                libraryDestination === 'group'
                                                                    ? __(
                                                                          'Its Library entry is shared with this group.',
                                                                          'iarf-network',
                                                                      )
                                                                    : __(
                                                                          'A public Library entry is also saved; member submissions go through Library review.',
                                                                          'iarf-network',
                                                                      )}
                                                            </>
                                                        )}
                                                    </p>
                                                    {groupContext &&
                                                        !pickedLibraryItem &&
                                                        libraryDestination === 'group' &&
                                                        groupLibraryError && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void reloadGroupLibrary()
                                                                }
                                                                className="self-start text-sm font-semibold text-primary"
                                                            >
                                                                {__(
                                                                    'Retry loading the group library',
                                                                    'iarf-network',
                                                                )}
                                                            </button>
                                                        )}
                                                    {savedRecommendation && (
                                                        <p className="m-0 text-sm text-amber-800">
                                                            {__(
                                                                'The Library entry was saved. Retrying will update that entry and publish your discussion post.',
                                                                'iarf-network',
                                                            )}
                                                        </p>
                                                    )}
                                                </div>
                                            </>
                                        )}
                                    </div>
                                ) : type === 'poll' ? (
                                    <div className="space-y-5">
                                        <div>
                                            <FieldLabel
                                                htmlFor={`${fieldId}-question`}
                                                label={__('Question', 'iarf-network')}
                                                required
                                            />
                                            <input
                                                id={`${fieldId}-question`}
                                                {...register('poll.question')}
                                                maxLength={MAX_OPINION_POLL_TEXT_LENGTH}
                                                className="iarf-input text-lg font-bold h-12 !px-4"
                                                placeholder={__('Ask something...', 'iarf-network')}
                                            />
                                        </div>

                                        <div className="space-y-3">
                                            <div className="flex items-center justify-between">
                                                <span
                                                    id={`${fieldId}-options`}
                                                    className="block text-xs font-bold text-gray-500 uppercase tracking-wider"
                                                >
                                                    {sprintf(
                                                        /* translators: 1: number of poll options, 2: maximum number of poll options. */
                                                        __(
                                                            'Poll Options (%1$d/%2$d)',
                                                            'iarf-network',
                                                        ),
                                                        fields.length,
                                                        MAX_OPINION_POLL_OPTIONS,
                                                    )}
                                                </span>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setShowBulkAdd((v) => !v);
                                                        setBulkAddText('');
                                                    }}
                                                    className="text-xs font-bold text-primary hover:underline bg-transparent border-none p-0 flex items-center gap-1"
                                                >
                                                    <Icon
                                                        name={showBulkAdd ? 'chevron-up' : 'list'}
                                                    />
                                                    {showBulkAdd
                                                        ? __('Cancel bulk add', 'iarf-network')
                                                        : __('Bulk add', 'iarf-network')}
                                                </button>
                                            </div>

                                            {showBulkAdd ? (
                                                <div className="space-y-2 animate-fade-in">
                                                    <textarea
                                                        aria-labelledby={`${fieldId}-options`}
                                                        value={bulkAddText}
                                                        onChange={(e) =>
                                                            setBulkAddText(e.target.value)
                                                        }
                                                        className="iarf-input w-full resize-y"
                                                        rows={6}
                                                        placeholder={__(
                                                            'One option per line, e.g.:\nOption A\nOption B\nOption C',
                                                            'iarf-network',
                                                        )}
                                                        autoFocus
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            const newLines = bulkAddText
                                                                .split('\n')
                                                                .map((l) => l.trim())
                                                                .filter(Boolean);
                                                            if (newLines.length === 0) return;
                                                            if (
                                                                newLines.some(
                                                                    (line) =>
                                                                        line.length >
                                                                        MAX_OPINION_POLL_TEXT_LENGTH,
                                                                )
                                                            ) {
                                                                toast.warning(
                                                                    sprintf(
                                                                        /* translators: %d: the maximum number of characters. */
                                                                        _n(
                                                                            'Each poll option may contain at most %d character.',
                                                                            'Each poll option may contain at most %d characters.',
                                                                            MAX_OPINION_POLL_TEXT_LENGTH,
                                                                            'iarf-network',
                                                                        ),
                                                                        MAX_OPINION_POLL_TEXT_LENGTH,
                                                                    ),
                                                                );
                                                                return;
                                                            }
                                                            // Keep any already-typed non-empty options, discard blank defaults
                                                            const existing = getValues(
                                                                'poll.options',
                                                            ).filter((option) =>
                                                                option.value.trim(),
                                                            );
                                                            if (
                                                                existing.length + newLines.length >
                                                                MAX_OPINION_POLL_OPTIONS
                                                            ) {
                                                                toast.warning(
                                                                    sprintf(
                                                                        /* translators: %d: the maximum number of poll options. */
                                                                        _n(
                                                                            'A poll may contain at most %d option.',
                                                                            'A poll may contain at most %d options.',
                                                                            MAX_OPINION_POLL_OPTIONS,
                                                                            'iarf-network',
                                                                        ),
                                                                        MAX_OPINION_POLL_OPTIONS,
                                                                    ),
                                                                );
                                                                return;
                                                            }
                                                            const combined = [
                                                                ...existing,
                                                                ...newLines.map((v) => ({
                                                                    value: v,
                                                                })),
                                                            ];
                                                            // Always guarantee at least 2 fields
                                                            while (combined.length < 2)
                                                                combined.push({ value: '' });
                                                            replace(combined);
                                                            setBulkAddText('');
                                                            setShowBulkAdd(false);
                                                        }}
                                                        className="bg-primary text-white px-4 py-1.5 rounded-lg text-sm font-bold hover:opacity-90 border-none cursor-pointer"
                                                    >
                                                        <Icon name="plus" className="mr-1" />{' '}
                                                        {__('Add lines as options', 'iarf-network')}
                                                    </button>
                                                </div>
                                            ) : (
                                                <>
                                                    {fields.map((field, index) => (
                                                        <div key={field.id} className="flex gap-2">
                                                            <input
                                                                {...register(
                                                                    `poll.options.${index}.value`,
                                                                )}
                                                                maxLength={
                                                                    MAX_OPINION_POLL_TEXT_LENGTH
                                                                }
                                                                className="iarf-input"
                                                                aria-label={sprintf(
                                                                    /* translators: %d: the number of the poll option. */
                                                                    __('Option %d', 'iarf-network'),
                                                                    index + 1,
                                                                )}
                                                                placeholder={sprintf(
                                                                    /* translators: %d: the number of the poll option. */
                                                                    __('Option %d', 'iarf-network'),
                                                                    index + 1,
                                                                )}
                                                            />
                                                            {index > 1 && (
                                                                <button
                                                                    aria-label={__(
                                                                        'Remove option',
                                                                        'iarf-network',
                                                                    )}
                                                                    type="button"
                                                                    onClick={() => remove(index)}
                                                                    className="text-gray-500 hover:text-red-500 p-2 bg-transparent border-none"
                                                                >
                                                                    <Icon name="times" />
                                                                </button>
                                                            )}
                                                        </div>
                                                    ))}
                                                    <button
                                                        type="button"
                                                        onClick={() => append({ value: '' })}
                                                        disabled={
                                                            fields.length >=
                                                            MAX_OPINION_POLL_OPTIONS
                                                        }
                                                        className="text-sm font-bold text-primary hover:underline bg-transparent border-none p-0 flex items-center gap-1 disabled:cursor-not-allowed disabled:text-gray-400 disabled:no-underline"
                                                    >
                                                        <Icon name="plus" />{' '}
                                                        {__('Add Option', 'iarf-network')}
                                                    </button>
                                                </>
                                            )}
                                        </div>

                                        <div className="flex flex-col gap-3 pt-2 border-t border-gray-100">
                                            <div className="flex flex-col sm:flex-row gap-3 sm:gap-6">
                                                <label className="flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        {...register('poll.is_anonymous')}
                                                        className="w-4 h-4 text-primary rounded border-gray-300 focus:ring-primary"
                                                    />
                                                    <span className="text-sm text-gray-700 font-medium">
                                                        {__('Anonymous Voting', 'iarf-network')}
                                                    </span>
                                                </label>
                                                <label className="flex items-center gap-2 cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        {...register('poll.is_multiple')}
                                                        className="w-4 h-4 text-primary rounded border-gray-300 focus:ring-primary"
                                                    />
                                                    <span className="text-sm text-gray-700 font-medium">
                                                        {__(
                                                            'Allow Multiple Selections',
                                                            'iarf-network',
                                                        )}
                                                    </span>
                                                </label>
                                                <label
                                                    className={`flex items-center gap-2 ${pollIsAnonymous ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'}`}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        {...register('poll.allow_vote_change')}
                                                        disabled={pollIsAnonymous}
                                                        className="w-4 h-4 text-primary rounded border-gray-300 focus:ring-primary disabled:cursor-not-allowed"
                                                    />
                                                    <span className="text-sm text-gray-700 font-medium">
                                                        {__('Allow Vote Changes', 'iarf-network')}
                                                    </span>
                                                </label>
                                            </div>

                                            {pollIsAnonymous && (
                                                <div className="text-xs text-gray-500 leading-relaxed bg-gray-50 border border-gray-200 rounded-lg px-3 py-2">
                                                    {__(
                                                        'Anonymous ballots are final. The Network records that a member participated to prevent duplicate voting, but does not link their account to the option or options they selected.',
                                                        'iarf-network',
                                                    )}
                                                </div>
                                            )}

                                            {pollIsMultiple && (
                                                <div className="flex items-center gap-3 animate-fade-in">
                                                    <label
                                                        htmlFor="post-update-modal-max-selections-per-user"
                                                        className="text-sm text-gray-600 font-medium whitespace-nowrap"
                                                    >
                                                        {__(
                                                            'Max selections per user:',
                                                            'iarf-network',
                                                        )}
                                                    </label>
                                                    <input
                                                        id="post-update-modal-max-selections-per-user"
                                                        type="number"
                                                        min={0}
                                                        max={100}
                                                        {...register('poll.max_choices')}
                                                        className="iarf-input w-20 text-center"
                                                        placeholder="∞"
                                                    />
                                                    <span className="text-xs text-gray-500">
                                                        {__('(0 = unlimited)', 'iarf-network')}
                                                    </span>
                                                </div>
                                            )}
                                        </div>

                                        <div>
                                            <FieldLabel
                                                label={__('Description (Optional)', 'iarf-network')}
                                            />
                                            <Controller
                                                name="content"
                                                control={control}
                                                render={({ field }) => (
                                                    <RichTextEditor
                                                        onPictures={addPictures}
                                                        ariaLabel={__(
                                                            'Description (Optional)',
                                                            'iarf-network',
                                                        )}
                                                        {...notificationAudienceEditorProps}
                                                        value={field.value}
                                                        onChange={field.onChange}
                                                    />
                                                )}
                                            />
                                        </div>
                                    </div>
                                ) : type === 'image' ? (
                                    <div className="space-y-4">
                                        <div
                                            className={`composer-dropzone w-full h-48 border-2 border-dashed rounded-xl flex flex-col items-center justify-center transition-all relative overflow-hidden ${hasImages || uploadingFiles ? 'is-active border-primary bg-blue-50/30 font-medium' : 'border-gray-300 hover:bg-gray-50 hover:border-gray-400'}`}
                                        >
                                            {hasImages || uploadingFiles ? (
                                                <>
                                                    {Array.isArray(imageUrl) ||
                                                    (uploadingFiles && !imageUrl) ? (
                                                        <div className="grid grid-cols-3 gap-2 p-2 w-full h-full overflow-y-auto custom-scrollbar">
                                                            {Array.isArray(imageUrl) &&
                                                                imageUrl.map((img, i) => (
                                                                    <div
                                                                        key={
                                                                            typeof img === 'object'
                                                                                ? img.id ||
                                                                                  img.attachment_id ||
                                                                                  img.selectedUrl ||
                                                                                  img.url
                                                                                : img
                                                                        }
                                                                        className="relative group aspect-square"
                                                                    >
                                                                        <img
                                                                            src={
                                                                                typeof img ===
                                                                                'object'
                                                                                    ? img.selectedUrl
                                                                                    : img
                                                                            }
                                                                            alt={sprintf(
                                                                                /* translators: %d: the position of the selected image. */
                                                                                __(
                                                                                    'Selected %d',
                                                                                    'iarf-network',
                                                                                ),
                                                                                i,
                                                                            )}
                                                                            className={`w-full h-full rounded border border-gray-200 ${typeof img === 'object' && (img.iarf_media_kind === 'diagram' || img.mime_type === 'image/svg+xml') ? 'object-contain bg-white p-1' : 'object-cover'}`}
                                                                        />
                                                                        <button
                                                                            aria-label={__(
                                                                                'Remove image',
                                                                                'iarf-network',
                                                                            )}
                                                                            type="button"
                                                                            onClick={(e) => {
                                                                                e.stopPropagation();
                                                                                const updated =
                                                                                    imageUrl.filter(
                                                                                        (
                                                                                            _,
                                                                                            index,
                                                                                        ) =>
                                                                                            index !==
                                                                                            i,
                                                                                    );
                                                                                setValue(
                                                                                    'image_url',
                                                                                    updated,
                                                                                );
                                                                            }}
                                                                            className="absolute top-1 right-1 bg-red-500 text-white w-5 h-5 rounded-full flex items-center justify-center shadow z-20 border-none cursor-pointer before:absolute before:-inset-0.5 before:content-['']"
                                                                        >
                                                                            <Icon
                                                                                name="times"
                                                                                className="text-[10px]"
                                                                            />
                                                                        </button>
                                                                    </div>
                                                                ))}
                                                            {uploadingFiles && (
                                                                <div className="w-full aspect-square flex flex-col items-center justify-center border border-dashed border-primary bg-primary/5 rounded">
                                                                    <Icon
                                                                        name="spinner"
                                                                        className="animate-spin text-primary"
                                                                    />
                                                                    <span className="text-xs text-gray-500 mt-1 font-semibold">
                                                                        {__(
                                                                            'Uploading...',
                                                                            'iarf-network',
                                                                        )}
                                                                    </span>
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <div className="relative w-full h-full flex items-center justify-center">
                                                            <img
                                                                src={
                                                                    typeof imageUrl === 'object'
                                                                        ? imageUrl.selectedUrl
                                                                        : imageUrl
                                                                }
                                                                alt={__('Selected', 'iarf-network')}
                                                                className="w-full h-full object-contain p-2"
                                                            />
                                                            <button
                                                                aria-label={__(
                                                                    'Remove image',
                                                                    'iarf-network',
                                                                )}
                                                                type="button"
                                                                onClick={(e) => {
                                                                    e.stopPropagation();
                                                                    setValue('image_url', '');
                                                                }}
                                                                className="absolute top-2 right-2 bg-red-500 text-white w-6 h-6 rounded-full flex items-center justify-center shadow z-20 border-none cursor-pointer"
                                                            >
                                                                <Icon
                                                                    name="times"
                                                                    className="text-xs"
                                                                />
                                                            </button>
                                                        </div>
                                                    )}
                                                </>
                                            ) : (
                                                <button
                                                    type="button"
                                                    onClick={() => setShowMediaLibrary(true)}
                                                    className="flex h-full w-full cursor-pointer flex-col items-center justify-center rounded-xl border-none bg-transparent p-6 text-center text-gray-600"
                                                >
                                                    <Icon
                                                        name="image"
                                                        className="text-4xl mb-2 text-gray-400"
                                                    />
                                                    <span className="font-bold text-sm">
                                                        {__(
                                                            'Choose photos or diagrams',
                                                            'iarf-network',
                                                        )}
                                                    </span>
                                                </button>
                                            )}
                                        </div>
                                        {(hasImages || uploadingFiles) && (
                                            <button
                                                type="button"
                                                onClick={() => setShowMediaLibrary(true)}
                                                className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-bold text-gray-700 hover:bg-gray-50"
                                            >
                                                <Icon name="sync-alt" />
                                                {__('Change Selection', 'iarf-network')}
                                            </button>
                                        )}
                                        <input type="hidden" {...register('image_url')} />

                                        <div>
                                            <FieldLabel
                                                label={__('Post Content', 'iarf-network')}
                                            />
                                            <Controller
                                                name="content"
                                                control={control}
                                                render={({ field }) => (
                                                    <RichTextEditor
                                                        onPictures={addPictures}
                                                        ariaLabel={__(
                                                            'Post Content',
                                                            'iarf-network',
                                                        )}
                                                        {...notificationAudienceEditorProps}
                                                        value={field.value}
                                                        onChange={field.onChange}
                                                    />
                                                )}
                                            />
                                        </div>
                                    </div>
                                ) : type === 'video' ? (
                                    <div className="space-y-4">
                                        <VideoField
                                            url={videoUrl || ''}
                                            fileName={
                                                uploadedVideoUrl
                                                    ? typeof uploadedVideoUrl === 'string'
                                                        ? __('Selected video', 'iarf-network')
                                                        : getMediaTitle(uploadedVideoUrl)
                                                    : undefined
                                            }
                                            onUrlChange={(url) => {
                                                setValue('video_url', url);
                                                if (url) setValue('uploaded_video_url', '');
                                            }}
                                            onSelectFile={() => setShowMediaLibrary(true)}
                                            onRemoveFile={() => setValue('uploaded_video_url', '')}
                                        />
                                        <div>
                                            <FieldLabel
                                                label={__('Post Content', 'iarf-network')}
                                            />
                                            <Controller
                                                name="content"
                                                control={control}
                                                render={({ field }) => (
                                                    <RichTextEditor
                                                        onPictures={addPictures}
                                                        ariaLabel={__(
                                                            'Post Content',
                                                            'iarf-network',
                                                        )}
                                                        {...notificationAudienceEditorProps}
                                                        value={field.value}
                                                        onChange={field.onChange}
                                                    />
                                                )}
                                            />
                                        </div>
                                    </div>
                                ) : type === 'link' ? (
                                    <div className="space-y-4">
                                        <div>
                                            <div className="flex gap-2 items-end">
                                                <div className="flex-1">
                                                    <FieldLabel
                                                        htmlFor={`${fieldId}-link`}
                                                        label={__('Link URL', 'iarf-network')}
                                                        required
                                                    />
                                                    <input
                                                        id={`${fieldId}-link`}
                                                        {...linkUrlField}
                                                        type="text"
                                                        className="iarf-input"
                                                        placeholder="https://example.com/..."
                                                        inputMode="url"
                                                        autoComplete="off"
                                                        spellCheck={false}
                                                        onChange={(e) => {
                                                            linkUrlField.onChange(e);
                                                            handleLinkUrlChange(e.target.value);
                                                        }}
                                                        onBlur={() => {
                                                            if (!linkUrl) return;
                                                            const normalized =
                                                                normalizeLinkUrlForPreview(linkUrl);
                                                            if (!normalized) {
                                                                setPreviewError(
                                                                    __(
                                                                        'Enter a valid public HTTP or HTTPS URL, e.g. https://example.com/article.',
                                                                        'iarf-network',
                                                                    ),
                                                                );
                                                                setPreviewErrorCanPost(false);
                                                                return;
                                                            }
                                                            // Refetch when the URL changed since the shown preview.
                                                            // A slow in-flight request is fenced by id, so starting
                                                            // a new fetch cannot leave the new URL without a request.
                                                            if (normalized !== linkPreviewUrl)
                                                                void fetchPreview();
                                                        }}
                                                    />
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={fetchPreview}
                                                    disabled={previewLoading}
                                                    className="bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold px-4 rounded-lg text-sm border border-gray-200 h-[42px]"
                                                >
                                                    {previewLoading ? (
                                                        <Icon
                                                            name="spinner"
                                                            className="animate-spin"
                                                        />
                                                    ) : (
                                                        __('Preview', 'iarf-network')
                                                    )}
                                                </button>
                                            </div>
                                        </div>

                                        {previewError && (
                                            <p
                                                role="alert"
                                                className="text-sm font-medium text-red-600"
                                            >
                                                {previewError}
                                                {previewErrorCanPost ? (
                                                    <>
                                                        {' '}
                                                        {__(
                                                            'You can still post the link, or press Preview to retry.',
                                                            'iarf-network',
                                                        )}
                                                    </>
                                                ) : (
                                                    ''
                                                )}
                                            </p>
                                        )}

                                        {linkPreview &&
                                            linkPreviewUrl &&
                                            normalizeLinkUrlForPreview(linkUrl) ===
                                                linkPreviewUrl && (
                                                <div className="border border-gray-200 rounded-xl overflow-hidden bg-white hover:shadow-sm transition-shadow group">
                                                    <div className="block no-underline">
                                                        {shownLinkPictureUrl && (
                                                            <div className="aspect-video w-full bg-gray-100 overflow-hidden relative">
                                                                <img
                                                                    src={shownLinkPictureUrl}
                                                                    className="w-full h-full object-cover object-center"
                                                                    alt=""
                                                                />
                                                            </div>
                                                        )}
                                                        <div className="p-4 bg-white">
                                                            <div className="text-[11px] text-gray-500 uppercase font-bold mb-1 truncate tracking-wider">
                                                                {linkPreview.domain}
                                                            </div>
                                                            <div className="font-bold text-gray-900 leading-snug mb-2">
                                                                {linkPreview.title || linkUrl}
                                                            </div>
                                                            {linkPreview.description && (
                                                                <div className="text-xs text-gray-600 line-clamp-2 leading-relaxed">
                                                                    {linkPreview.description}
                                                                </div>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            )}

                                        <div>
                                            <FieldLabel
                                                htmlFor={`${fieldId}-link-title`}
                                                label={__('Link Title (Override)', 'iarf-network')}
                                            />
                                            <input
                                                id={`${fieldId}-link-title`}
                                                {...register('link_title')}
                                                className="iarf-input"
                                                placeholder={
                                                    (linkPreview &&
                                                    linkPreviewUrl &&
                                                    normalizeLinkUrlForPreview(linkUrl) ===
                                                        linkPreviewUrl
                                                        ? linkPreview.title
                                                        : '') ||
                                                    __('A descriptive title...', 'iarf-network')
                                                }
                                            />
                                        </div>

                                        <div>
                                            <FieldLabel
                                                label={__('Post Content', 'iarf-network')}
                                            />
                                            <Controller
                                                name="content"
                                                control={control}
                                                render={({ field }) => (
                                                    <RichTextEditor
                                                        onPictures={addPictures}
                                                        ariaLabel={__(
                                                            'Post Content',
                                                            'iarf-network',
                                                        )}
                                                        {...notificationAudienceEditorProps}
                                                        value={field.value}
                                                        onChange={field.onChange}
                                                    />
                                                )}
                                            />
                                        </div>
                                    </div>
                                ) : (
                                    <div>
                                        <Controller
                                            name="content"
                                            control={control}
                                            rules={{
                                                validate: (value) => {
                                                    if (attachments.length > 0) return true;
                                                    return (
                                                        hasPostContent(value || '') ||
                                                        __(
                                                            'Content or an attachment is required.',
                                                            'iarf-network',
                                                        )
                                                    );
                                                },
                                            }}
                                            render={({ field }) => (
                                                <RichTextEditor
                                                    onPictures={addPictures}
                                                    {...notificationAudienceEditorProps}
                                                    value={field.value}
                                                    onChange={field.onChange}
                                                    ariaLabel={__('Post Content', 'iarf-network')}
                                                    placeholder={__(
                                                        'Write your post...',
                                                        'iarf-network',
                                                    )}
                                                />
                                            )}
                                        />
                                        {errors.content && (
                                            <p className="mt-2 text-sm font-medium text-red-600">
                                                {String(
                                                    errors.content.message ||
                                                        __(
                                                            'Content or an attachment is required.',
                                                            'iarf-network',
                                                        ),
                                                )}
                                            </p>
                                        )}
                                    </div>
                                )}

                                {/* Generic File Attachments */}
                                {type !== 'poll' && (
                                    <div className={type === 'recommend' ? '' : 'pt-2'}>
                                        {(attachments.length > 0 ||
                                            (type !== 'image' && uploadingFiles)) && (
                                            <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 mb-4">
                                                {attachments.filter(Boolean).map((att, i) =>
                                                    !att.type?.startsWith('image') &&
                                                    !att.type?.startsWith('video') ? (
                                                        <ActivityFileAttachmentEditor
                                                            key={
                                                                att.id ||
                                                                att.attachment_id ||
                                                                att.url
                                                            }
                                                            attachment={att}
                                                            onNameChange={(name) =>
                                                                setAttachments((current) =>
                                                                    current.map((entry, index) =>
                                                                        index === i
                                                                            ? { ...entry, name }
                                                                            : entry,
                                                                    ),
                                                                )
                                                            }
                                                            onRemove={() => removeAttachment(i)}
                                                        />
                                                    ) : (
                                                        <div
                                                            key={
                                                                att.id ||
                                                                att.attachment_id ||
                                                                att.url ||
                                                                att.name
                                                            }
                                                            className="relative group bg-gray-50 border border-gray-200 rounded-lg overflow-hidden h-24 flex items-center justify-center shadow-sm"
                                                        >
                                                            {att?.type?.startsWith('image') ? (
                                                                <img
                                                                    src={att.thumbnail || att.url}
                                                                    alt=""
                                                                    className={`w-full h-full ${att.media_kind === 'diagram' || att.type === 'image/svg+xml' ? 'object-contain bg-white p-1' : 'object-cover'}`}
                                                                />
                                                            ) : (
                                                                <div className="flex flex-col items-center text-gray-500 px-2 text-center">
                                                                    <Icon
                                                                        name="file-lines"
                                                                        className="text-2xl mb-1 text-gray-400"
                                                                    />
                                                                    <span className="text-xs leading-tight line-clamp-2">
                                                                        {att.name}
                                                                    </span>
                                                                </div>
                                                            )}
                                                            <button
                                                                aria-label={sprintf(
                                                                    /* translators: %s: the name of the file to remove. */ __(
                                                                        'Remove %s',
                                                                        'iarf-network',
                                                                    ),
                                                                    att.name,
                                                                )}
                                                                type="button"
                                                                onClick={() => removeAttachment(i)}
                                                                className="absolute top-1 right-1 bg-red-500 text-white w-6 h-6 rounded-full flex items-center justify-center shadow-md reveal-on-hover group-hover:opacity-100 transition-opacity border-none cursor-pointer"
                                                            >
                                                                <Icon
                                                                    name="times"
                                                                    className="text-xs"
                                                                />
                                                            </button>
                                                        </div>
                                                    ),
                                                )}
                                                {type !== 'image' && uploadingFiles && (
                                                    <div className="relative bg-gray-50 border border-gray-200 border-dashed rounded-lg overflow-hidden h-24 flex flex-col items-center justify-center text-gray-500">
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

                                        <div className="flex items-center gap-2">
                                            <button
                                                type="button"
                                                aria-label={__('Attachments', 'iarf-network')}
                                                onClick={() => setShowAttachmentLibrary(true)}
                                                className="flex items-center gap-2 px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-bold transition-colors disabled:opacity-50 border border-gray-200"
                                            >
                                                <Icon name="paperclip" />
                                                <span className="sr-only sm:not-sr-only">
                                                    {__('Attachments', 'iarf-network')}
                                                </span>
                                            </button>
                                            <span className="text-xs text-gray-500 ml-1">
                                                {__(
                                                    'Upload or select files from your library',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </div>
                                    </div>
                                )}
                            </div>

                            <div className="mt-6">
                                <div>
                                    <FieldLabel
                                        htmlFor={`${fieldId}-tags`}
                                        label={__('Tags (Optional)', 'iarf-network')}
                                        subtext={__(
                                            'Add keywords separated by commas.',
                                            'iarf-network',
                                        )}
                                    />
                                    <div className="relative">
                                        <input
                                            id={`${fieldId}-tags`}
                                            aria-describedby={`${fieldId}-tags-help`}
                                            {...(() => {
                                                const { onChange, ...rest } = register('tags');
                                                return {
                                                    ...rest,
                                                    onChange: (e) => {
                                                        onChange(e);
                                                        handleTagChange(e);
                                                    },
                                                };
                                            })()}
                                            className="iarf-input"
                                            placeholder={__(
                                                'e.g. news, events, update',
                                                'iarf-network',
                                            )}
                                            autoComplete="off"
                                        />
                                        {tagSuggestions.length > 0 && (
                                            <div className="absolute top-full left-0 w-full bg-white border border-gray-200 shadow-xl rounded-lg z-20 mt-1 overflow-hidden">
                                                {tagSuggestions.map((tag) => (
                                                    <button
                                                        key={tag}
                                                        type="button"
                                                        onClick={() => addTag(tag)}
                                                        className="composer-tag-suggestion block w-full text-left px-4 py-2 hover:bg-blue-50 text-sm text-gray-700 font-medium"
                                                    >
                                                        #{tag}
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>
                        {review && (
                            <PostPreview
                                payload={review.payload}
                                poll={type === 'poll' ? getValues('poll') : undefined}
                            />
                        )}
                        <div className="flex flex-col gap-3 pt-6 mt-6 border-t border-gray-100 sm:flex-row sm:items-center sm:justify-between">
                            {Object.keys(errors).length > 0 && (
                                <div className="text-sm font-medium text-red-600">
                                    <Icon name="exclamation-triangle" className="mr-2" />
                                    {__(
                                        'Please fix the highlighted validation errors before posting.',
                                        'iarf-network',
                                    )}
                                </div>
                            )}
                            <div className="flex flex-wrap items-center justify-end gap-2">
                                <button
                                    type="button"
                                    disabled={isPublishing}
                                    onClick={() => void closeComposer()}
                                    className="iarf-ui-button iarf-ui-button--ghost iarf-ui-button--sm"
                                >
                                    {__('Cancel', 'iarf-network')}
                                </button>
                                {review ? (
                                    <>
                                        <button
                                            type="button"
                                            disabled={isPublishing}
                                            onClick={() => clearReview()}
                                            className="rounded-lg border border-gray-200 px-4 py-2.5 text-sm font-semibold text-gray-700"
                                        >
                                            {__('Edit draft', 'iarf-network')}
                                        </button>
                                        <button
                                            type="button"
                                            disabled={isPosting || isPublishing || isRecSubmitting}
                                            onClick={() => void review.publish()}
                                            className="iarf-ui-button iarf-ui-button--primary iarf-ui-button--sm disabled:opacity-50"
                                        >
                                            {isPublishing
                                                ? __('Posting…', 'iarf-network')
                                                : initialData
                                                  ? __('Save changes', 'iarf-network')
                                                  : __('Post', 'iarf-network')}
                                        </button>
                                    </>
                                ) : (
                                    <>
                                        <button
                                            type="button"
                                            disabled={
                                                isPosting ||
                                                isPublishing ||
                                                isGeneratingPreview ||
                                                isRecSubmitting ||
                                                uploadingFiles ||
                                                Boolean(fetchingBook)
                                            }
                                            onClick={() =>
                                                void handleSubmit((data) => onSubmit(data, true))()
                                            }
                                            aria-label={
                                                initialData
                                                    ? __('Preview changes', 'iarf-network')
                                                    : __('Preview post', 'iarf-network')
                                            }
                                            className="iarf-ui-button iarf-ui-button--default iarf-ui-button--sm disabled:opacity-50"
                                        >
                                            <Icon name="eye" /> {__('Preview', 'iarf-network')}
                                        </button>
                                        <button
                                            type="submit"
                                            disabled={
                                                isPosting ||
                                                isPublishing ||
                                                isGeneratingPreview ||
                                                isRecSubmitting ||
                                                uploadingFiles ||
                                                Boolean(fetchingBook)
                                            }
                                            className="iarf-ui-button iarf-ui-button--primary iarf-ui-button--sm disabled:opacity-50"
                                        >
                                            {isPublishing
                                                ? __('Posting…', 'iarf-network')
                                                : initialData
                                                  ? __('Save changes', 'iarf-network')
                                                  : __('Post', 'iarf-network')}
                                        </button>
                                    </>
                                )}
                            </div>
                        </div>
                    </form>
                </div>
                {showMediaLibrary && type === 'video' && (
                    <MediaLibraryModal
                        mediaType="video"
                        returnObject
                        onSelect={(selection) => {
                            setValue('uploaded_video_url', selection);
                            setValue('video_url', '');
                            setShowMediaLibrary(false);
                        }}
                        onClose={() => setShowMediaLibrary(false)}
                    />
                )}
                {showMediaLibrary && type !== 'video' && (
                    <MediaLibraryModal
                        mediaType="image"
                        multiple
                        returnObject
                        onSelect={(selection) => {
                            setValue('image_url', selection);
                            setShowMediaLibrary(false);
                        }}
                        onClose={() => setShowMediaLibrary(false)}
                    />
                )}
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
        </ScopedPortal>
    );
}
