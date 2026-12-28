import {
    useEffect,
    useRef,
    useState,
    type Dispatch,
    type DragEvent,
    type SetStateAction,
} from 'react';
import { uploadMedia } from '@/api';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { warnOfLatePicture } from '@/shared/media/latePicture';
import { isPicture } from '@/shared/media/pictureFiles';
import { mediaItemToActivityAttachment } from '@/shared/utils/activityAttachments';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { ActivityAttachment } from '@/types';

/** Pictures that are pasted or dropped into a reply or an edited post: they are uploaded and join its attachments. */
export function usePictureAttachments(
    setAttachments: Dispatch<SetStateAction<ActivityAttachment[]>>,
) {
    const [isDragging, setIsDragging] = useState(false);
    // A second picture can follow while the first is still on its way.
    const [uploads, setUploads] = useState(0);
    // Counts how often the form was emptied or closed: a late picture does not join the next reply, and is mentioned.
    const formRef = useRef(0);
    useEffect(
        () => () => {
            formRef.current += 1;
        },
        [],
    );

    const addPictures = async (pictures: File[]) => {
        if (!pictures.length) return;
        const form = formRef.current;
        setUploads((running) => running + 1);
        const results = await Promise.allSettled(pictures.map((file) => uploadMedia(file)));
        const added = results.flatMap((result) =>
            result.status === 'fulfilled' ? [mediaItemToActivityAttachment(result.value)] : [],
        );
        setUploads((running) => running - 1);
        if (added.length && form !== formRef.current) warnOfLatePicture();
        else if (added.length)
            setAttachments((current) => {
                const present = new Set(current.map((item) => Number(item.attachment_id)));
                return [
                    ...current,
                    ...added.filter((item) => !present.has(Number(item.attachment_id))),
                ];
            });
        const failed = results.find((result) => result.status === 'rejected');
        if (!failed) return;
        console.error(failed.reason);
        toast.error(
            sprintf(
                /* translators: %s: the server's report of why the upload failed. */
                __('Upload failed: %s', 'iarf-network'),
                getApiErrorMessage(failed.reason, __('Unknown error', 'iarf-network')),
            ),
        );
    };

    const onDrag = (dragging: boolean) => (event: DragEvent) => {
        event.preventDefault();
        event.stopPropagation();
        setIsDragging(dragging);
    };
    return {
        addPictures,
        /** To be called when the form is emptied. */
        letGo: () => {
            formRef.current += 1;
        },
        isUploading: uploads > 0,
        isDragging,
        dropZone: {
            onDragOver: onDrag(true),
            onDragLeave: onDrag(false),
            onDrop: (event: DragEvent) => {
                onDrag(false)(event);
                void addPictures(Array.from(event.dataTransfer.files).filter(isPicture));
            },
        },
    };
}
