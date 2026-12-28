import { useLayoutEffect, useRef, useState } from 'react';
import { uploadMedia } from '@/api';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';

export interface ChatAttachment {
    attachmentId?: number;
    url: string;
    type: string;
    name: string;
    legacy?: boolean;
}

interface ChatAttachmentUploadOptions {
    scope: string;
    onUploaded: (attachment: ChatAttachment) => void;
    onFinished: () => void;
}

export function useChatAttachmentUpload({
    scope,
    onUploaded,
    onFinished,
}: ChatAttachmentUploadOptions) {
    const [status, setStatus] = useState({ scope, isUploading: false });
    const activeRequestRef = useRef<symbol | null>(null);

    // Adjust only this owner's state before children render the new conversation.
    // An effect-based reset would commit the previous conversation's disabled input.
    if (status.scope !== scope) {
        setStatus({ scope, isUploading: false });
    }

    // Invalidate at commit/unmount, before a late completion can touch a different
    // conversation. Returning to the same scope does not revive an old operation.
    useLayoutEffect(
        () => () => {
            activeRequestRef.current = null;
        },
        [scope],
    );

    const processUpload = async (file: File | null) => {
        if (!file || activeRequestRef.current) return;

        // Acquire before conversion/network work, including same-tick paste/drop.
        const request = Symbol('chat attachment upload');
        activeRequestRef.current = request;
        setStatus({ scope, isUploading: true });

        try {
            const uploaded = await uploadMedia(file);
            if (activeRequestRef.current !== request) return;

            const attachmentId = Number(uploaded.attachment_id || uploaded.id);
            if (!Number.isInteger(attachmentId) || attachmentId <= 0) {
                throw new Error(
                    __(
                        'The upload completed without a usable attachment identity.',
                        'iarf-network',
                    ),
                );
            }
            onUploaded({
                attachmentId,
                url: uploaded.source_url,
                type: uploaded.mime_type || uploaded.media_type || uploaded.type || '',
                name: file.name,
            });
        } catch (error) {
            if (activeRequestRef.current !== request) return;
            console.error(error);
            toast.error(
                sprintf(
                    __('Upload failed: %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Upload failed', 'iarf-network')),
                ),
            );
        } finally {
            if (activeRequestRef.current === request) {
                activeRequestRef.current = null;
                setStatus({ scope, isUploading: false });
                onFinished();
            }
        }
    };

    return { isUploading: status.scope === scope && status.isUploading, processUpload };
}
