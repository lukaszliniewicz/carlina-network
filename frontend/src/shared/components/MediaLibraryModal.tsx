import { confirmDialog, toast } from '@/shared/feedback';
import React, { useId, useState } from 'react';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    deleteMedia,
    getMedia,
    uploadMedia,
    updateMedia,
    type MediaLibraryItem,
    type MediaLibrarySize,
} from '@/api';
import ScopedPortal from './ScopedPortal';
import { HEIC_ACCEPT } from '@/shared/utils/heic';
import { ACTIVITY_ATTACHMENT_ACCEPT } from '@/shared/utils/activityAttachments';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { settleInPool } from '@/shared/utils/settleInPool';
import Icon from './Icon';
import { HeaderRow, IconButton, TextField } from './ui';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import useModalDialog from '@/shared/components/ui/useModalDialog';

type InsertSize = 'thumbnail' | 'medium' | 'large' | 'full';

type MediaLibrarySelection<
    ReturnObject extends boolean,
    Multiple extends boolean,
> = ReturnObject extends true
    ? Multiple extends true
        ? MediaLibraryItem[]
        : MediaLibraryItem
    : Multiple extends true
      ? string[]
      : string;

interface MediaLibraryModalProps<ReturnObject extends boolean, Multiple extends boolean> {
    onSelect: (selection: MediaLibrarySelection<ReturnObject, Multiple>) => void;
    onClose: () => void;
    multiple?: Multiple;
    mediaType?: 'image' | 'video' | 'all';
    returnObject?: ReturnObject;
    title?: string;
    selectLabel?: string;
    /** Set to false where new files must not enter the library from this window. */
    allowUpload?: boolean;
}

interface UpdateMediaVariables {
    id: number;
    data: {
        title?: string;
        alt_text?: string;
        caption?: string;
    };
}

const getRenderedText = (value: string | { rendered?: string } | undefined): string =>
    typeof value === 'string' ? value : value?.rendered || '';

const imageSizeLabel = (key: string): string => {
    switch (key) {
        case 'thumbnail':
            return _x('Thumbnail', 'image size', 'iarf-network');
        case 'medium':
            return _x('Medium', 'image size', 'iarf-network');
        case 'medium_large':
            return _x('Medium large', 'image size', 'iarf-network');
        case 'large':
            return _x('Large', 'image size', 'iarf-network');
        case 'full':
            return _x('Full', 'image size', 'iarf-network');
        default:
            return key.charAt(0).toUpperCase() + key.slice(1);
    }
};

const isDiagram = (item: MediaLibraryItem): boolean =>
    item.iarf_media_kind === 'diagram' || item.mime_type === 'image/svg+xml';

const getCanonicalDiagramUrl = (item: MediaLibraryItem): string =>
    item.iarf_viewer_url || item.iarf_network_file_url || item.source_url;

const getDefaultSelectionUrl = (item: MediaLibraryItem): string => {
    if (isDiagram(item)) return getCanonicalDiagramUrl(item);
    return (
        item.media_details?.sizes?.large?.source_url ||
        item.media_details?.sizes?.full?.source_url ||
        item.media_details?.sizes?.medium?.source_url ||
        item.source_url
    );
};

const getSelectionUrlForSize = (item: MediaLibraryItem, size: InsertSize): string => {
    if (isDiagram(item)) return getCanonicalDiagramUrl(item);
    if (size === 'full') return item.source_url;
    return item.media_details?.sizes?.[size]?.source_url || getDefaultSelectionUrl(item);
};

const getAvailableSizes = (item: MediaLibraryItem): Array<[string, MediaLibrarySize]> =>
    Object.entries(item.media_details?.sizes || {}).filter(
        (entry): entry is [string, MediaLibrarySize] => Boolean(entry[1]?.source_url),
    );

/** Files uploaded at the same time: a batch does not send every file to a small server at once. */
const UPLOADS_AT_ONCE = 3;

export default function MediaLibraryModal<
    ReturnObject extends boolean = false,
    Multiple extends boolean = false,
>({
    onSelect,
    onClose,
    multiple = false as Multiple,
    mediaType = 'image',
    returnObject = false as ReturnObject,
    title = __('Media Library', 'iarf-network'),
    selectLabel = __('Insert Selected', 'iarf-network'),
    allowUpload = true,
}: MediaLibraryModalProps<ReturnObject, Multiple>) {
    const [search, setSearch] = useState('');
    const [uploading, setUploading] = useState(false);
    const [selection, setSelection] = useState<MediaLibraryItem[]>([]);
    const [editingItem, setEditingItem] = useState<MediaLibraryItem | null>(null);
    // Below the width where details stand beside the files, they are a step of their own.
    const [showDetails, setShowDetails] = useState(false);
    const fieldId = useId();
    const [editValues, setEditValues] = useState({ title: '', alt_text: '', caption: '' });
    const [selectedSizeUrl, setSelectedSizeUrl] = useState('');
    const [insertSize, setInsertSize] = useState<InsertSize>('large');

    const queryClient = useQueryClient();

    const { data, fetchNextPage, hasNextPage, isFetchingNextPage, isLoading } = useInfiniteQuery({
        queryKey: ['media', search, mediaType],
        queryFn: ({ pageParam = 1 }) =>
            getMedia({
                search,
                per_page: 24,
                ...(mediaType && mediaType !== 'all' ? { media_type: mediaType } : {}),
                page: pageParam,
            }),
        initialPageParam: 1,
        getNextPageParam: (lastPage, allPages) => {
            return lastPage.length === 24 ? allPages.length + 1 : undefined;
        },
        staleTime: NETWORK_QUERY_STALE_TIME.directory,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const media = data?.pages.flatMap((page) => page) || [];

    const uploadMutation = useMutation({
        mutationFn: (file: File) => uploadMedia(file),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['media'] });
        },
        onError: (error: unknown) => {
            console.error(error);
            toast.error(
                sprintf(
                    /* translators: %s: the upload error message. */
                    __('Upload failed: %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Upload failed', 'iarf-network')),
                ),
            );
        },
    });

    const updateMutation = useMutation({
        mutationFn: ({ id, data }: UpdateMediaVariables) => updateMedia(id, data),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['media'] });
            toast.success(__('Details updated', 'iarf-network'));
        },
        onError: () => toast.error(__('Update failed', 'iarf-network')),
    });

    const deleteMutation = useMutation({
        mutationFn: deleteMedia,
        onSuccess: (_, id) => {
            setSelection((current) => current.filter((item) => item.id !== id));
            setEditingItem((current) => (current?.id === id ? null : current));
            queryClient.invalidateQueries({ queryKey: ['media'] });
        },
        onError: (error: unknown) => {
            toast.error(
                getApiErrorMessage(error, __('This file could not be deleted.', 'iarf-network')),
            );
        },
    });

    const [isDragging, setIsDragging] = useState(false);

    const handleDragOver = (e: React.DragEvent) => {
        e.preventDefault();
        e.stopPropagation();
        if (allowUpload) setIsDragging(true);
    };

    const handleDragLeave = (e: React.DragEvent) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(false);
    };

    const handleDrop = async (e: React.DragEvent) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(false);
        if (!allowUpload) return;

        const files = Array.from(e.dataTransfer.files);
        if (files.length === 0) return;

        const allowedFiles = files.filter((file) => {
            if (mediaType === 'image')
                return file.type.startsWith('image/') || /\.(?:heic|svg)$/i.test(file.name);
            if (mediaType === 'video') return file.type.startsWith('video/');
            return true;
        });

        if (allowedFiles.length === 0) return;

        setUploading(true);
        try {
            const validUploadedItems = await settleInPool(allowedFiles, UPLOADS_AT_ONCE, (file) =>
                uploadMutation.mutateAsync(file),
            ).then((outcomes) =>
                outcomes.flatMap((outcome) =>
                    outcome.status === 'fulfilled' && outcome.value ? [outcome.value] : [],
                ),
            );
            if (multiple) {
                setSelection((current) => {
                    const existingIds = new Set(current.map((s) => s.id));
                    const newItems = validUploadedItems.filter((item) => !existingIds.has(item.id));
                    return [...current, ...newItems];
                });
            } else {
                if (validUploadedItems.length > 0) {
                    const item = validUploadedItems[0];
                    setSelection([item]);
                    setEditingItem(item);
                    initializeEdit(item);

                    setSelectedSizeUrl(getDefaultSelectionUrl(item));
                }
            }
        } catch {
            // Handled by onError in mutation
        }
        setUploading(false);
    };

    const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const files = Array.from(e.target.files || []);
        e.target.value = '';
        if (files.length === 0) return;
        setUploading(true);
        try {
            const validUploadedItems = await settleInPool(files, UPLOADS_AT_ONCE, (file) =>
                uploadMutation.mutateAsync(file),
            ).then((outcomes) =>
                outcomes.flatMap((outcome) =>
                    outcome.status === 'fulfilled' && outcome.value ? [outcome.value] : [],
                ),
            );
            if (multiple) {
                setSelection((current) => {
                    const existingIds = new Set(current.map((s) => s.id));
                    const newItems = validUploadedItems.filter((item) => !existingIds.has(item.id));
                    return [...current, ...newItems];
                });
            } else {
                if (validUploadedItems.length > 0) {
                    const item = validUploadedItems[0];
                    setSelection([item]);
                    setEditingItem(item);
                    initializeEdit(item);

                    setSelectedSizeUrl(getDefaultSelectionUrl(item));
                }
            }
        } catch {
            // Handled by onError in mutation
        }
        setUploading(false);
    };

    const handleItemClick = (item: MediaLibraryItem) => {
        const isSelected = selection.find((s) => s.id === item.id);
        setShowDetails(false);

        if (multiple) {
            if (isSelected) {
                setSelection(selection.filter((s) => s.id !== item.id));
                if (editingItem?.id === item.id) {
                    setEditingItem(null);
                }
            } else {
                setSelection([...selection, item]);
                setEditingItem(item);
                initializeEdit(item);

                // If this is the first item, set a default size
                if (selection.length === 0) {
                    setSelectedSizeUrl(getDefaultSelectionUrl(item));
                }
            }
        } else {
            setSelection([item]);
            setEditingItem(item);
            initializeEdit(item);

            // Photos default to a bounded rendition; diagrams retain their
            // canonical vector URL so they stay sharp and render faithfully.
            setSelectedSizeUrl(getDefaultSelectionUrl(item));
        }
    };

    const initializeEdit = (item: MediaLibraryItem) => {
        setEditValues({
            title: getRenderedText(item.title),
            alt_text: item.alt_text || '',
            caption: getRenderedText(item.caption).replace(/<[^>]+>/g, ''),
        });
    };

    const handleInsert = () => {
        if (selection.length === 0) return;

        const emitSelection = (
            value: MediaLibraryItem[] | MediaLibraryItem | string[] | string,
        ) => {
            onSelect(value as MediaLibrarySelection<ReturnObject, Multiple>);
        };

        if (returnObject) {
            if (multiple) {
                emitSelection(
                    selection.map((s) => ({
                        ...s,
                        selectedUrl: getSelectionUrlForSize(s, insertSize),
                        selectedSize: isDiagram(s) ? 'full' : insertSize,
                    })),
                );
            } else {
                emitSelection({
                    ...selection[0],
                    selectedUrl: selectedSizeUrl || selection[0].source_url,
                    selectedSize: isDiagram(selection[0]) ? 'full' : insertSize,
                });
            }
            onClose();
            return;
        }

        if (multiple) {
            const urls = selection.map((s) => getSelectionUrlForSize(s, insertSize));
            emitSelection(urls);
        } else {
            emitSelection(selectedSizeUrl || selection[0].source_url);
        }
        onClose();
    };

    const handleSaveDetails = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!editingItem) return;
        updateMutation.mutate({
            id: editingItem.id,
            data: editValues,
        });
    };

    const handleDelete = async () => {
        if (!editingItem || (editingItem.iarf_activity_ref_count ?? 0) > 0) return;
        if (
            !(await confirmDialog({
                title: __('Permanently delete file?', 'iarf-network'),
                message: __(
                    'This file will be removed from your media library and cannot be recovered.',
                    'iarf-network',
                ),
                confirmLabel: __('Delete permanently', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        deleteMutation.mutate(editingItem.id);
    };

    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10070] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
            >
                <div
                    {...dialog.frame}
                    className="bg-white w-full max-w-6xl h-[85vh] rounded-xl shadow-2xl flex flex-col overflow-hidden relative"
                    aria-label={title}
                    onDragOver={handleDragOver}
                    onDragLeave={handleDragLeave}
                    onDrop={handleDrop}
                >
                    {isDragging && (
                        <div className="absolute inset-0 bg-primary/10 border-4 border-dashed border-primary rounded-xl flex flex-col items-center justify-center pointer-events-none z-[10070] backdrop-blur-[2px] transition-all">
                            <div className="bg-white px-6 py-4 rounded-xl shadow-xl flex flex-col items-center gap-3 text-primary border border-primary/20">
                                <Icon name="cloud-arrow-up" className="text-5xl animate-bounce" />
                                <span className="font-heading font-bold text-lg">
                                    {__('Drop files here to upload', 'iarf-network')}
                                </span>
                                <span className="text-xs text-gray-500">
                                    {mediaType === 'image'
                                        ? __('Photos and diagrams', 'iarf-network')
                                        : mediaType === 'video'
                                          ? __('Videos only', 'iarf-network')
                                          : __('Any files', 'iarf-network')}
                                </span>
                            </div>
                        </div>
                    )}
                    {/* Header */}
                    <HeaderRow
                        size="sm"
                        className="p-4 border-b border-gray-100 bg-gray-50 shrink-0"
                        actions={
                            <IconButton
                                onClick={onClose}
                                className="text-gray-500 hover:text-gray-600"
                                variant="ghost"
                                size="sm"
                                icon="times"
                                iconClassName="text-xl"
                                aria-label={__('Close media library', 'iarf-network')}
                            />
                        }
                    >
                        <h3 className="font-heading font-bold text-lg text-gray-800">{title}</h3>
                    </HeaderRow>

                    {/* Toolbar */}
                    <div className="p-4 border-b border-gray-100 flex flex-wrap gap-4 bg-white items-center shrink-0">
                        {allowUpload && (
                            <label
                                className={`bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 transition-colors cursor-pointer flex items-center gap-2 ${uploading ? 'opacity-70 cursor-not-allowed' : ''}`}
                            >
                                <Icon
                                    name={uploading ? 'spinner' : 'upload'}
                                    className={uploading ? 'animate-spin' : ''}
                                />
                                {uploading
                                    ? __('Uploading...', 'iarf-network')
                                    : __('Upload Files', 'iarf-network')}
                                <input
                                    type="file"
                                    className="hidden"
                                    multiple
                                    accept={
                                        mediaType === 'image'
                                            ? `image/*,.svg,${HEIC_ACCEPT}`
                                            : mediaType === 'video'
                                              ? 'video/*'
                                              : ACTIVITY_ATTACHMENT_ACCEPT
                                    }
                                    onChange={handleFileChange}
                                    disabled={uploading}
                                />
                            </label>
                        )}
                        <TextField
                            icon="search"
                            shellClassName="flex-1 min-w-[200px]"
                            aria-label={__('Search media...', 'iarf-network')}
                            placeholder={__('Search media...', 'iarf-network')}
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>

                    {/* Content Area (Grid + Sidebar) */}
                    <div className="relative flex-1 flex overflow-hidden">
                        {/* Grid */}
                        <div className="flex-1 overflow-y-auto p-4 bg-gray-50 custom-scrollbar">
                            {isLoading ? (
                                <div className="flex justify-center p-10">
                                    <Icon
                                        name="spinner"
                                        className="animate-spin text-3xl text-gray-300"
                                    />
                                </div>
                            ) : (
                                <div
                                    className={`grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 ${editingItem ? 'lg:grid-cols-3 xl:grid-cols-4' : 'lg:grid-cols-5 xl:grid-cols-6'} gap-4`}
                                >
                                    {media?.map((item) => {
                                        const isSelected = selection.some((s) => s.id === item.id);
                                        const diagram = isDiagram(item);
                                        const previewUrl = diagram
                                            ? item.iarf_viewer_url ||
                                              item.iarf_network_file_url ||
                                              item.source_url
                                            : item.media_details?.sizes?.medium?.source_url ||
                                              item.source_url;
                                        return (
                                            <button
                                                type="button"
                                                key={item.id}
                                                onClick={() => handleItemClick(item)}
                                                aria-pressed={isSelected}
                                                aria-label={
                                                    getRenderedText(item.title) || item.slug
                                                }
                                                className={`block w-full p-0 aspect-square relative group cursor-pointer rounded-lg overflow-hidden border bg-white transition-all shadow-sm ${isSelected ? 'border-primary ring-4 ring-primary/20' : 'border-gray-200 hover:border-primary hover:ring-2 hover:ring-primary/10'}`}
                                                title={getRenderedText(item.title)}
                                            >
                                                {item.media_type === 'image' ? (
                                                    <img
                                                        src={previewUrl}
                                                        alt=""
                                                        className={`w-full h-full ${diagram ? 'object-contain p-2 bg-white' : 'object-cover'}`}
                                                        loading="lazy"
                                                    />
                                                ) : (
                                                    <span className="w-full h-full flex flex-col gap-2 items-center justify-center bg-gray-100 text-gray-600 p-2 text-center">
                                                        <Icon
                                                            name={
                                                                item.media_type === 'video'
                                                                    ? 'file-video'
                                                                    : 'file-alt'
                                                            }
                                                            className="text-3xl"
                                                        />
                                                        <span className="text-xs font-bold truncate w-full">
                                                            {getRenderedText(item.title)}
                                                        </span>
                                                    </span>
                                                )}
                                                {diagram && (
                                                    <span className="block absolute left-2 top-2 rounded-full border border-slate-200 bg-white/95 px-2 py-0.5 text-xs font-bold text-slate-600 shadow-sm">
                                                        {__('Diagram', 'iarf-network')}
                                                    </span>
                                                )}
                                                {/* Hover Name Overlay */}
                                                <span className="block absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/80 to-transparent p-2 reveal-on-hover group-hover:opacity-100 transition-opacity">
                                                    <span className="block text-white text-xs truncate">
                                                        {getRenderedText(item.title) || item.slug}
                                                    </span>
                                                </span>

                                                {/* Selection Check */}
                                                {isSelected && (
                                                    <span className="absolute top-2 right-2 w-6 h-6 bg-primary text-white rounded-full flex items-center justify-center shadow-sm">
                                                        <Icon name="check" className="text-xs" />
                                                    </span>
                                                )}
                                            </button>
                                        );
                                    })}
                                    {media?.length === 0 && (
                                        <div className="col-span-full text-center py-16 text-gray-500 italic">
                                            {allowUpload
                                                ? __(
                                                      'No files found. Try uploading one.',
                                                      'iarf-network',
                                                  )
                                                : __('No files found.', 'iarf-network')}
                                        </div>
                                    )}
                                </div>
                            )}

                            {hasNextPage && (
                                <div className="text-center py-4">
                                    <button
                                        onClick={() => fetchNextPage()}
                                        disabled={isFetchingNextPage}
                                        className="bg-white border border-gray-300 text-gray-600 font-bold py-2 px-6 rounded-lg hover:bg-gray-50 transition-colors"
                                    >
                                        {isFetchingNextPage
                                            ? __('Loading...', 'iarf-network')
                                            : __('Load More', 'iarf-network')}
                                    </button>
                                </div>
                            )}
                        </div>

                        {/* Sidebar */}
                        {editingItem && (
                            <div
                                className={`${showDetails ? 'flex' : 'hidden'} absolute inset-0 z-10 flex-col overflow-y-auto bg-white p-5 custom-scrollbar md:static md:flex md:w-80 md:shrink-0 md:border-l md:border-gray-200 md:animate-fade-in-right`}
                            >
                                <h4 className="font-bold text-gray-800 mb-4">
                                    {__('Attachment Details', 'iarf-network')}
                                </h4>

                                <div className="mb-4">
                                    {editingItem.media_type === 'image' ? (
                                        <div
                                            className={
                                                isDiagram(editingItem)
                                                    ? 'rounded border border-slate-200 bg-white p-3'
                                                    : ''
                                            }
                                        >
                                            <img
                                                loading="lazy"
                                                decoding="async"
                                                src={
                                                    editingItem.iarf_viewer_url ||
                                                    editingItem.source_url
                                                }
                                                className={`w-full rounded ${isDiagram(editingItem) ? 'max-h-72 object-contain' : 'border border-gray-100 bg-gray-50'}`}
                                                alt={editingItem.alt_text || ''}
                                            />
                                        </div>
                                    ) : editingItem.media_type === 'video' ? (
                                        <video
                                            src={editingItem.source_url}
                                            className="w-full rounded border border-gray-100 bg-gray-50"
                                            controls
                                        />
                                    ) : (
                                        <div className="flex flex-col items-center justify-center gap-2 rounded border border-gray-100 bg-gray-50 p-8 text-gray-500">
                                            <Icon name="file-lines" className="text-4xl" />
                                            <span className="text-xs font-bold text-center break-all">
                                                {getRenderedText(editingItem.title) ||
                                                    editingItem.slug}
                                            </span>
                                        </div>
                                    )}
                                    <div className="text-xs text-gray-500 mt-2 break-all">
                                        {editingItem.media_details?.file}
                                    </div>
                                    {isDiagram(editingItem) && (
                                        <p className="mt-2 rounded bg-blue-50 px-3 py-2 text-xs leading-relaxed text-blue-800">
                                            {__(
                                                'Sanitized SVG diagram. It will open in the zoom-and-pan diagram viewer and remain sharp at any scale.',
                                                'iarf-network',
                                            )}
                                        </p>
                                    )}
                                </div>

                                <div className="mb-4 rounded border border-gray-200 bg-gray-50 p-3">
                                    {(editingItem.iarf_activity_ref_count ?? 0) > 0 ? (
                                        <p className="text-xs text-gray-600">
                                            {sprintf(
                                                /* translators: %d: the number of activity posts using the file. */
                                                _n(
                                                    'Attached to %d activity post. Detach it before deleting.',
                                                    'Attached to %d activity posts. Detach it before deleting.',
                                                    editingItem.iarf_activity_ref_count ?? 0,
                                                    'iarf-network',
                                                ),
                                                editingItem.iarf_activity_ref_count ?? 0,
                                            )}
                                        </p>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={handleDelete}
                                            disabled={deleteMutation.isPending}
                                            className="text-xs font-bold text-red-600 hover:text-red-700 disabled:opacity-50"
                                        >
                                            <Icon name="trash-can" className="mr-1" />
                                            {deleteMutation.isPending
                                                ? __('Deleting...', 'iarf-network')
                                                : __('Delete Permanently', 'iarf-network')}
                                        </button>
                                    )}
                                </div>

                                {editingItem.media_type === 'image' &&
                                    !isDiagram(editingItem) &&
                                    editingItem.media_details?.sizes && (
                                        <div className="space-y-4 mb-4">
                                            <div>
                                                <label
                                                    htmlFor={`${fieldId}-size`}
                                                    className="block text-xs font-bold text-gray-500 mb-1"
                                                >
                                                    {__('Size to Insert', 'iarf-network')}
                                                </label>
                                                <select
                                                    id={`${fieldId}-size`}
                                                    className="w-full p-2 border border-gray-300 rounded text-sm"
                                                    value={selectedSizeUrl}
                                                    onChange={(e) => {
                                                        setSelectedSizeUrl(e.target.value);
                                                        // Try to find the key name for the selected URL to sync insertSize state
                                                        const sizeEntry = getAvailableSizes(
                                                            editingItem,
                                                        ).find(
                                                            ([, size]) =>
                                                                size.source_url === e.target.value,
                                                        );
                                                        setInsertSize(
                                                            sizeEntry
                                                                ? (sizeEntry[0] as InsertSize)
                                                                : 'full',
                                                        );
                                                    }}
                                                >
                                                    <option value={editingItem.source_url}>
                                                        {__('Full Size', 'iarf-network')}
                                                    </option>
                                                    {getAvailableSizes(editingItem).map(
                                                        ([key, size]) => (
                                                            <option
                                                                key={key}
                                                                value={size.source_url}
                                                            >
                                                                {imageSizeLabel(key)} ({size.width}{' '}
                                                                x {size.height})
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                {multiple && (
                                                    <p className="text-xs text-gray-500 mt-1 italic">
                                                        {__(
                                                            'Applies to all selected images',
                                                            'iarf-network',
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    )}

                                <form onSubmit={handleSaveDetails} className="space-y-4">
                                    <div>
                                        <label
                                            htmlFor={`${fieldId}-title`}
                                            className="block text-xs font-bold text-gray-500 mb-1"
                                        >
                                            {__('Title', 'iarf-network')}
                                        </label>
                                        <input
                                            type="text"
                                            id={`${fieldId}-title`}
                                            className="w-full p-2 border border-gray-300 rounded text-sm"
                                            value={editValues.title}
                                            onChange={(e) =>
                                                setEditValues({
                                                    ...editValues,
                                                    title: e.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div>
                                        <label
                                            htmlFor={`${fieldId}-alt`}
                                            className="block text-xs font-bold text-gray-500 mb-1"
                                        >
                                            {__('Alt Text', 'iarf-network')}
                                        </label>
                                        <input
                                            type="text"
                                            id={`${fieldId}-alt`}
                                            className="w-full p-2 border border-gray-300 rounded text-sm"
                                            value={editValues.alt_text}
                                            onChange={(e) =>
                                                setEditValues({
                                                    ...editValues,
                                                    alt_text: e.target.value,
                                                })
                                            }
                                        />
                                        {isDiagram(editingItem) && (
                                            <p className="mt-1 text-xs leading-relaxed text-gray-500">
                                                {__(
                                                    "Describe the diagram's purpose and main flow for readers using assistive technology.",
                                                    'iarf-network',
                                                )}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label
                                            htmlFor={`${fieldId}-caption`}
                                            className="block text-xs font-bold text-gray-500 mb-1"
                                        >
                                            {__('Caption', 'iarf-network')}
                                        </label>
                                        <textarea
                                            id={`${fieldId}-caption`}
                                            className="w-full p-2 border border-gray-300 rounded text-sm"
                                            rows={3}
                                            value={editValues.caption}
                                            onChange={(e) =>
                                                setEditValues({
                                                    ...editValues,
                                                    caption: e.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="text-right">
                                        <button
                                            type="submit"
                                            disabled={updateMutation.isPending}
                                            className="text-xs bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold px-3 py-1.5 rounded"
                                        >
                                            {updateMutation.isPending
                                                ? __('Saving...', 'iarf-network')
                                                : __('Save Meta', 'iarf-network')}
                                        </button>
                                    </div>
                                </form>
                            </div>
                        )}
                    </div>

                    {/* Footer */}
                    <div className="p-4 border-t border-gray-100 bg-gray-50 flex flex-wrap justify-between items-center gap-3 shrink-0">
                        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <div className="text-sm text-gray-500">
                                {sprintf(
                                    _n(
                                        '%d item selected',
                                        '%d items selected',
                                        selection.length,
                                        'iarf-network',
                                    ),
                                    selection.length,
                                )}
                            </div>
                            {multiple &&
                                selection.some(
                                    (item) => item.media_type === 'image' && !isDiagram(item),
                                ) && (
                                    <div className="flex items-center gap-2 border-l border-gray-300 pl-4">
                                        <label
                                            htmlFor={`${fieldId}-all-sizes`}
                                            className="text-xs font-bold text-gray-500"
                                        >
                                            {__('Size:', 'iarf-network')}
                                        </label>
                                        <select
                                            id={`${fieldId}-all-sizes`}
                                            value={insertSize}
                                            onChange={(e) =>
                                                setInsertSize(e.target.value as InsertSize)
                                            }
                                            className="p-1 border border-gray-300 rounded text-sm bg-white"
                                        >
                                            <option value="thumbnail">
                                                {__('Thumbnail', 'iarf-network')}
                                            </option>
                                            <option value="medium">
                                                {__('Medium', 'iarf-network')}
                                            </option>
                                            <option value="large">
                                                {__('Large', 'iarf-network')}
                                            </option>
                                            <option value="full">
                                                {__('Full Size', 'iarf-network')}
                                            </option>
                                        </select>
                                    </div>
                                )}
                            {editingItem && (
                                <button
                                    type="button"
                                    aria-expanded={showDetails}
                                    onClick={() => setShowDetails(!showDetails)}
                                    className="min-h-11 border-none bg-transparent p-0 text-sm font-bold text-primary underline md:hidden"
                                >
                                    {showDetails
                                        ? __('Back to the files', 'iarf-network')
                                        : __('File details', 'iarf-network')}
                                </button>
                            )}
                        </div>
                        <button
                            type="button"
                            onClick={handleInsert}
                            disabled={selection.length === 0}
                            className="bg-primary text-white px-6 py-2 rounded-lg font-bold hover:opacity-90 disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
                        >
                            {selectLabel}
                        </button>
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}
