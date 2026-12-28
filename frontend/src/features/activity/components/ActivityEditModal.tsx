import { __, sprintf } from '@/shared/i18n/wordpress';
import ActivityFileAttachmentEditor from '@/shared/components/ActivityFileAttachmentEditor';
import VideoField from '@/shared/components/VideoField';
import React, {
    useId,
    useState,
    useSyncExternalStore,
    type Dispatch,
    type SetStateAction,
} from 'react';
import {
    Controller,
    useFormState,
    useWatch,
    type SubmitHandler,
    type UseFormReturn,
} from 'react-hook-form';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import RichTextEditor from '@/shared/components/RichTextEditor';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import { mediaItemToActivityAttachment } from '@/shared/utils/activityAttachments';
import { videoEmbedUrl } from '@/shared/utils/activityVideo';
import type { MediaLibraryItem } from '@/api';
import Icon from '../../../shared/components/Icon';
import { HeaderRow, IconButton } from '@/shared/components/ui';
import type { Activity, ActivityAttachment, Theme } from '@/types';
import type { ActivityEditFormValues } from '../utils/activityEditPayload';
import { usePictureAttachments } from '../usePictureAttachments';
import ScopedPortal from '@/shared/components/ScopedPortal';
import useDocumentScrollLock from '@/shared/hooks/useDocumentScrollLock';

const mobileEditorQuery = '(width < 640px)';
const isMobileEditor = () => window.matchMedia(mobileEditorQuery).matches;
const subscribeMobileEditor = (onChange: () => void) => {
    const query = window.matchMedia(mobileEditorQuery);
    query.addEventListener('change', onChange);
    return () => query.removeEventListener('change', onChange);
};

interface ActivityEditModalProps {
    item: Activity;
    editForm: UseFormReturn<ActivityEditFormValues>;
    onEdit: SubmitHandler<ActivityEditFormValues>;
    setIsEditing: Dispatch<SetStateAction<boolean>>;
    canAdmin: boolean;
    isAuthor: boolean;
    availableThemes?: Theme[];
    editAttachments: ActivityAttachment[];
    setEditAttachments: Dispatch<SetStateAction<ActivityAttachment[]>>;
    removeAttachment: (index: number) => void;
    isComment?: boolean;
    /** A card's body is its shortcode, so the editor offers only the title, topic and theme. */
    bodyLocked?: boolean;
}

export default function ActivityEditModal({
    item,
    editForm,
    onEdit,
    setIsEditing,
    canAdmin,
    isAuthor,
    availableThemes,
    editAttachments,
    setEditAttachments,
    removeAttachment,
    isComment = false,
    bodyLocked = false,
}: ActivityEditModalProps) {
    const fieldId = useId();
    const [showAttachmentLibrary, setShowAttachmentLibrary] = useState(false);
    const [showVideoLibrary, setShowVideoLibrary] = useState(false);
    // An edit with changes is held as unsaved work, so leaving it asks first.
    const { isDirty } = useFormState({ control: editForm.control });
    const hasChanges =
        isDirty || JSON.stringify(editAttachments) !== JSON.stringify(item.iarf_attachments || []);
    useUnsavedWork(hasChanges);
    const cancelEditing = async () => {
        if (await confirmLeaving()) setIsEditing(false);
    };
    const videoUrls = useWatch({ control: editForm.control, name: 'videoUrls' }) || [];
    const videoFile = editAttachments.find((att) => att.type?.startsWith('video'));
    const [addVideo, setAddVideo] = useState(false);
    const pictures = usePictureAttachments(setEditAttachments);
    const isMobile = useSyncExternalStore(subscribeMobileEditor, isMobileEditor, () => false);
    useDocumentScrollLock(isMobile);

    const renderEditableAttachments = (list: ActivityAttachment[]) => {
        if (list.length === 0 && !pictures.isUploading) return null;
        return (
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-3 mt-2">
                {list.map((att, i) =>
                    !att || att === videoFile ? null : !att.type?.startsWith('image') &&
                      !att.type?.startsWith('video') ? (
                        <ActivityFileAttachmentEditor
                            key={att.id || att.attachment_id || att.url}
                            attachment={att}
                            onNameChange={(name) =>
                                setEditAttachments((current) =>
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
                                className="absolute top-0 right-0 bg-red-500 text-white w-5 h-5 flex items-center justify-center opacity-80 hover:opacity-100 before:absolute before:-inset-0.5 before:content-['']"
                            >
                                <Icon name="times" className="text-xs" />
                            </button>
                        </div>
                    ),
                )}
                {pictures.isUploading && (
                    <div className="relative bg-gray-50 border border-gray-200 border-dashed rounded overflow-hidden h-16 flex flex-col items-center justify-center text-gray-500">
                        <Icon name="spinner" className="animate-spin text-lg text-primary" />
                        <span className="text-xs mt-1 font-semibold text-gray-500">
                            {__('Uploading...', 'iarf-network')}
                        </span>
                    </div>
                )}
            </div>
        );
    };

    const editorForm = (
        <form
            onSubmit={editForm.handleSubmit(onEdit)}
            className={
                isComment
                    ? 'fixed inset-0 z-[10060] h-dvh max-h-dvh overflow-hidden bg-white flex flex-col sm:relative sm:h-auto sm:max-h-none sm:overflow-visible sm:block sm:mt-2 sm:bg-transparent sm:p-0'
                    : 'fixed inset-0 z-[10060] h-dvh max-h-dvh overflow-hidden bg-white flex flex-col sm:relative sm:h-auto sm:max-h-none sm:overflow-visible sm:bg-gray-50 sm:p-4 sm:rounded-lg sm:border sm:border-gray-200 sm:mt-3 sm:block'
            }
            {...pictures.dropZone}
        >
            {pictures.isDragging && (
                <div className="absolute inset-0 bg-primary/10 border-2 border-dashed border-primary rounded-xl flex items-center justify-center pointer-events-none z-50 backdrop-blur-[1px]">
                    <div className="bg-white px-4 py-2 rounded-lg shadow-md flex items-center gap-2 text-primary font-bold text-sm">
                        <Icon name="cloud-arrow-up" className="animate-bounce" />
                        {__('Drop images to upload', 'iarf-network')}
                    </div>
                </div>
            )}
            <div className="sm:hidden shrink-0 pt-[env(safe-area-inset-top)]">
                <HeaderRow
                    size="sm"
                    className="p-3 border-b border-gray-100 bg-white z-10"
                    actions={
                        <IconButton
                            type="button"
                            onClick={() => void cancelEditing()}
                            className="text-gray-500"
                            variant="ghost"
                            size="sm"
                            icon="times"
                            iconClassName="text-lg"
                            aria-label={__('Close editor', 'iarf-network')}
                        />
                    }
                >
                    <h3 className="font-bold text-lg text-gray-800">
                        {isComment
                            ? __('Edit Comment', 'iarf-network')
                            : __('Edit Post', 'iarf-network')}
                    </h3>
                </HeaderRow>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-3 sm:p-0 sm:overflow-visible custom-scrollbar">
                {!isComment && item.type !== 'activity_comment' && (
                    <>
                        <div className="mb-3">
                            <div>
                                <label
                                    htmlFor={`${fieldId}-topic`}
                                    className="block text-xs font-bold text-gray-500 mb-1"
                                >
                                    {__('Topic', 'iarf-network')}
                                </label>
                                <input
                                    id={`${fieldId}-topic`}
                                    {...editForm.register('topic')}
                                    className="w-full px-3 py-2 border border-gray-300 rounded text-sm"
                                    placeholder={__('Topic...', 'iarf-network')}
                                />
                            </div>
                        </div>
                        {canAdmin && (
                            <div className="mb-3">
                                <label
                                    htmlFor={`${fieldId}-theme`}
                                    className="block text-xs font-bold text-gray-500 mb-1"
                                >
                                    {__('Theme', 'iarf-network')}
                                </label>
                                <select
                                    id={`${fieldId}-theme`}
                                    {...editForm.register('theme')}
                                    className="w-full px-3 py-2 border border-gray-300 rounded text-sm bg-white"
                                >
                                    <option value="">
                                        {__('General (No Theme)', 'iarf-network')}
                                    </option>
                                    {availableThemes?.map((t) => (
                                        <option key={t.slug} value={t.slug}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        )}
                    </>
                )}
                {isAuthor && bodyLocked && (
                    <p className="mb-3 text-sm text-gray-600">
                        {__(
                            'This post shows a card from another part of the Network, so its text is not edited here.',
                            'iarf-network',
                        )}
                    </p>
                )}
                {isAuthor && !bodyLocked && (
                    <div className="mb-3">
                        <Controller
                            name="content"
                            control={editForm.control}
                            rules={{
                                required: editAttachments.length === 0 && !videoUrls.some(Boolean),
                            }}
                            render={({ field }) => (
                                <RichTextEditor
                                    onPictures={pictures.addPictures}
                                    value={field.value}
                                    onChange={field.onChange}
                                />
                            )}
                        />
                        {renderEditableAttachments(editAttachments)}
                        <div className="mt-2">
                            <button
                                type="button"
                                onClick={() => setShowAttachmentLibrary(true)}
                                className="inline-flex items-center gap-2 text-xs font-bold text-primary hover:bg-blue-50 px-2 py-1 rounded"
                            >
                                <Icon name="paperclip" /> {__('Attachments', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={() => setAddVideo(true)}
                                className="ml-3 px-2 py-1 text-xs font-bold text-primary"
                            >
                                <Icon name="video" /> {__('Video / embed', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                )}
                {isAuthor && !bodyLocked && (addVideo || videoUrls.length > 0 || videoFile) && (
                    <div className="mb-4">
                        <VideoField
                            url={videoUrls[0] || ''}
                            fileName={videoFile?.name}
                            onUrlChange={(url) => {
                                editForm.setValue('videoUrls', [url, ...videoUrls.slice(1)], {
                                    shouldDirty: true,
                                });
                                if (url && videoEmbedUrl(url))
                                    setEditAttachments((current) =>
                                        current.filter((att) => att !== videoFile),
                                    );
                            }}
                            onSelectFile={() => setShowVideoLibrary(true)}
                            onRemoveFile={() =>
                                setEditAttachments((current) =>
                                    current.filter((att) => att !== videoFile),
                                )
                            }
                        />
                        {videoUrls[0] && !videoEmbedUrl(videoUrls[0]) && (
                            <p className="mt-2 text-xs text-gray-600">
                                {__(
                                    'This link cannot be embedded, so it is posted as a link.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        {/* Position identifies an editable video slot; its URL changes while typing. */}
                        {videoUrls.slice(1).map((url, index) => (
                            // eslint-disable-next-line @eslint-react/no-array-index-key
                            <label key={`additional-video-${index}`} className="mt-3 block text-sm">
                                {sprintf(__('Video %d', 'iarf-network'), index + 2)}
                                <input
                                    type="url"
                                    className="w-full px-3 py-2 border border-gray-300 rounded text-sm"
                                    value={url}
                                    onChange={(event) =>
                                        editForm.setValue(
                                            'videoUrls',
                                            videoUrls.map((value, i) =>
                                                i === index + 1 ? event.target.value : value,
                                            ),
                                            { shouldDirty: true },
                                        )
                                    }
                                />
                            </label>
                        ))}
                    </div>
                )}
                {!isComment && item.type !== 'activity_comment' && (
                    <div className="mb-4">
                        <label
                            htmlFor={`${fieldId}-tags`}
                            className="block text-xs font-bold text-gray-500 mb-1"
                        >
                            {__('Tags (optional)', 'iarf-network')}
                        </label>
                        <input
                            id={`${fieldId}-tags`}
                            {...editForm.register('tags')}
                            className="w-full px-3 py-2 border border-gray-300 rounded text-sm"
                            placeholder={__('Tags separated by commas', 'iarf-network')}
                        />
                    </div>
                )}
                {!isComment && !isAuthor && (
                    <div className="mb-3 text-sm text-gray-500 italic p-3 bg-gray-50 rounded border border-gray-200">
                        <Icon name="lock" className="mr-2" />{' '}
                        {__(
                            'You can only edit the metadata (topic, tags) of posts you did not author.',
                            'iarf-network',
                        )}
                    </div>
                )}
            </div>
            <div
                className={
                    isComment
                        ? 'flex gap-2 justify-end pt-3 border-t border-gray-100 sm:mt-2 sm:pt-0 sm:border-0 bg-white sm:bg-transparent shrink-0 p-3 pb-[max(.75rem,env(safe-area-inset-bottom))] sm:p-0'
                        : 'flex gap-2 justify-end pt-3 border-t border-gray-100 sm:mt-0 sm:pt-0 sm:border-0 bg-white sm:bg-transparent shrink-0 p-3 pb-[max(.75rem,env(safe-area-inset-bottom))] sm:p-0'
                }
            >
                <button
                    type="button"
                    onClick={() => void cancelEditing()}
                    className={`px-3 py-1.5 text-xs font-bold text-gray-600 ${isComment ? 'hover:bg-gray-100 rounded-lg' : 'hover:bg-gray-200 rounded'}`}
                >
                    {__('Cancel', 'iarf-network')}
                </button>
                <button
                    type="submit"
                    disabled={pictures.isUploading}
                    className={`px-${isComment ? '4' : '3'} py-1.5 text-xs font-bold bg-primary text-white ${isComment ? 'rounded-lg' : 'rounded'} hover:opacity-90 disabled:opacity-50`}
                >
                    {isComment ? __('Save', 'iarf-network') : __('Save Changes', 'iarf-network')}
                </button>
            </div>
            {showVideoLibrary && (
                <MediaLibraryModal
                    mediaType="video"
                    returnObject
                    onClose={() => setShowVideoLibrary(false)}
                    onSelect={(selection: MediaLibraryItem) => {
                        setEditAttachments((current) => [
                            ...current.filter((att) => att !== videoFile),
                            mediaItemToActivityAttachment(selection),
                        ]);
                        editForm.setValue('videoUrls', ['', ...videoUrls.slice(1)], {
                            shouldDirty: true,
                        });
                        setShowVideoLibrary(false);
                    }}
                />
            )}
            {showAttachmentLibrary && (
                <MediaLibraryModal
                    mediaType="all"
                    multiple
                    returnObject
                    title={__('Attachments', 'iarf-network')}
                    selectLabel={__('Attach Selected', 'iarf-network')}
                    onSelect={(selection: MediaLibraryItem[]) => {
                        const selected = selection.map(mediaItemToActivityAttachment);
                        setEditAttachments((current) => {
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
        </form>
    );
    // Mobile editing must escape transformed or clipped feed-card ancestors.
    return isMobile ? <ScopedPortal>{editorForm}</ScopedPortal> : editorForm;
}
