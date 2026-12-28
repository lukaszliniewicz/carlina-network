import { useCallback, useLayoutEffect, useRef, useState, type DragEvent } from 'react';
import { uploadMedia, type MediaLibraryItem } from '@/api';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { isPicture } from '@/shared/media/pictureFiles';
import type { MediaSelection } from './postDraft';

const CONCURRENT_UPLOADS = 3;

/** An upload as the media library would hand it over: with the size that goes into a post. */
export const formatUploadedMediaItem = (item: MediaLibraryItem): MediaLibraryItem => {
    const isDiagram = item.iarf_media_kind === 'diagram' || item.mime_type === 'image/svg+xml';
    const insertSize = 'large';
    const selectedUrl = isDiagram
        ? item.iarf_viewer_url || item.iarf_network_file_url || item.source_url
        : item.media_details?.sizes?.[insertSize]?.source_url || item.source_url;
    if (
        !Number.isSafeInteger(Number(item.id || item.attachment_id)) ||
        Number(item.id || item.attachment_id) <= 0 ||
        typeof selectedUrl !== 'string' ||
        !selectedUrl.trim()
    ) {
        throw new Error(
            __('The upload completed without a usable attachment identity or URL.', 'iarf-network'),
        );
    }
    return {
        ...item,
        selectedUrl,
        selectedSize: isDiagram ? 'full' : insertSize,
    };
};

/** Keep current selections, including legacy URL-only images, while appending unique uploads. */
export function appendPostMediaSelection(current: MediaSelection[], uploaded: MediaLibraryItem[]) {
    const result = [...current];
    const ids = new Set(
        current
            .filter((item): item is MediaLibraryItem => typeof item !== 'string')
            .map((item) => Number(item.id || item.attachment_id)),
    );
    const urls = new Set(
        current.map((item) =>
            typeof item === 'string' ? item : item.selectedUrl || item.source_url,
        ),
    );
    for (const item of uploaded) {
        const id = Number(item.id || item.attachment_id);
        if (ids.has(id) || urls.has(item.selectedUrl || item.source_url)) continue;
        ids.add(id);
        urls.add(item.selectedUrl || item.source_url);
        result.push(item);
    }
    return result;
}

interface Options {
    active: boolean;
    type: string;
    draftIdentity: unknown;
    restorationIdentity: unknown;
    canUpload: boolean;
    onUploaded: (items: MediaLibraryItem[]) => void;
}

export function usePostMediaIntake({
    active,
    type,
    draftIdentity,
    restorationIdentity,
    canUpload,
    onUploaded,
}: Options) {
    const [status, setStatus] = useState({
        active,
        type,
        draftIdentity,
        restorationIdentity,
        uploading: false,
        dragging: false,
    });
    const pendingRef = useRef<symbol | null>(null);
    const sameDraft =
        status.active === active &&
        status.type === type &&
        status.draftIdentity === draftIdentity &&
        status.restorationIdentity === restorationIdentity;
    // Adjust this owner's state before a new draft renders; refs are touched only by events/commit.
    if (!sameDraft)
        setStatus({
            active,
            type,
            draftIdentity,
            restorationIdentity,
            uploading: false,
            dragging: false,
        });
    useLayoutEffect(
        () => () => {
            pendingRef.current = null;
        },
        [active, type, draftIdentity, restorationIdentity],
    );
    const retireUploads = useCallback(() => {
        pendingRef.current = null;
        setStatus({
            active,
            type,
            draftIdentity,
            restorationIdentity,
            uploading: false,
            dragging: false,
        });
    }, [active, type, draftIdentity, restorationIdentity]);
    const hasPendingUploads = () => pendingRef.current !== null;
    const setDragging = (dragging: boolean) =>
        setStatus((current) =>
            current.dragging === dragging ? current : { ...current, dragging },
        );
    const handleDragOver = (event: DragEvent) => {
        event.preventDefault();
        event.stopPropagation();
        if (active && canUpload) setDragging(true);
    };
    const handleDragLeave = (event: DragEvent) => {
        event.preventDefault();
        event.stopPropagation();
        setDragging(false);
    };
    const handleDrop = (event: DragEvent) => {
        event.preventDefault();
        event.stopPropagation();
        setDragging(false);
        void addPictures(Array.from(event.dataTransfer.files).filter(isPicture));
    };
    const addPictures = async (files: File[]) => {
        if (!active || !canUpload || !files.length) return;
        if (pendingRef.current) {
            toast.warning(
                __(
                    'Please wait for the current upload to finish before adding more images.',
                    'iarf-network',
                ),
            );
            return;
        }
        const request = Symbol('post media upload');
        pendingRef.current = request;
        setStatus((current) => ({ ...current, uploading: true }));
        const uploaded: Array<MediaLibraryItem | undefined> = new Array(files.length);
        const failures: unknown[] = [];
        let cursor = 0;
        const worker = async () => {
            while (pendingRef.current === request && cursor < files.length) {
                const index = cursor++;
                try {
                    const item = await uploadMedia(files[index], { silent: true });
                    if (pendingRef.current === request)
                        uploaded[index] = formatUploadedMediaItem(item);
                } catch (error) {
                    if (pendingRef.current === request) failures.push(error);
                }
            }
        };
        try {
            await Promise.all(
                Array.from({ length: Math.min(CONCURRENT_UPLOADS, files.length) }, worker),
            );
            if (pendingRef.current !== request) return;
            const ready = uploaded.filter((item): item is MediaLibraryItem => Boolean(item));
            if (ready.length) onUploaded(ready);
            if (failures.length) {
                const reason = getApiErrorMessage(failures[0], __('Unknown error', 'iarf-network'));
                toast.error(
                    ready.length
                        ? sprintf(
                              /* translators: %s: the upload error message. */
                              __(
                                  'Upload failed: %s Successfully uploaded images have been kept.',
                                  'iarf-network',
                              ),
                              reason,
                          )
                        : sprintf(
                              /* translators: %s: the upload error message. */
                              __('Upload failed: %s', 'iarf-network'),
                              reason,
                          ),
                );
            }
        } finally {
            if (pendingRef.current === request) {
                pendingRef.current = null;
                setStatus((current) => ({ ...current, uploading: false }));
            }
        }
    };
    return {
        isDragging: sameDraft && status.dragging,
        uploadingFiles: sameDraft && status.uploading,
        handleDragOver,
        handleDragLeave,
        handleDrop,
        addPictures,
        retireUploads,
        hasPendingUploads,
    };
}
