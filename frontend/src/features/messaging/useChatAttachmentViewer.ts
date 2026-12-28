import { useCallback, useLayoutEffect, useRef, useState, type MouseEvent } from 'react';
import { useQueryClient, type InfiniteData } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import type { MessageAttachment, Thread } from '@/types';
import type { LightboxMedia } from '@/shared/components/Lightbox';
import { toast } from '@/shared/feedback';
import { attachmentUrl } from './chatMessageContent';
import { isChatThreadReadBlocked } from './useChatConversationCommands';
import { __ } from '@/shared/i18n/wordpress';

const needsRefresh = (attachment: MessageAttachment) => {
    const source = attachmentUrl(attachment);
    if (!source) return true;
    try {
        const expires = Number(new URL(source, window.location.origin).searchParams.get('expires'));
        return (
            Number.isFinite(expires) && expires > 0 && expires <= Math.floor(Date.now() / 1000) + 30
        );
    } catch {
        return false;
    }
};
type View = { active: boolean };
type Intent = { view: View };

/** Mounted by the keyed history owner. Selection, close and newer open intent
 * retire earlier async work; refresh can update its captured cache without opening a later view. */
export function useChatAttachmentViewer(threadId?: number | string | null) {
    const client = useQueryClient();
    const viewRef = useRef<View>({ active: false });
    const intentRef = useRef<Intent | null>(null);
    const [media, setMedia] = useState<{ images: LightboxMedia[]; index: number } | null>(null);
    useLayoutEffect(() => {
        const lifetime = { active: true };
        viewRef.current = lifetime;
        return () => {
            lifetime.active = false;
        };
    }, [threadId]);
    const close = useCallback(() => {
        intentRef.current = null;
        setMedia(null);
    }, []);
    const onRefresh = useCallback(() => {
        if (!viewRef.current.active || isChatThreadReadBlocked(client, threadId)) return;
        void client.invalidateQueries({ queryKey: ['messages', threadId], exact: true });
    }, [client, threadId]);
    const onOpen = useCallback(
        async (messageId: number | string, selected: MessageAttachment) => {
            if (!viewRef.current.active || !threadId || isChatThreadReadBlocked(client, threadId))
                return;
            const command = { view: viewRef.current };
            intentRef.current = command;
            const current = () =>
                command.view.active &&
                intentRef.current === command &&
                !isChatThreadReadBlocked(client, threadId);
            const queryKey = ['messages', threadId] as const;
            try {
                let attachment = selected;
                if (needsRefresh(selected)) {
                    try {
                        await client.refetchQueries(
                            { queryKey, exact: true, type: 'active' },
                            { throwOnError: true },
                        );
                    } catch (error) {
                        // Keep cached viewing on transient transport/server failure.
                        // An explicit client/access rejection cannot fall back.
                        if (
                            !isAxiosError<unknown>(error) ||
                            (error.response && error.response.status < 500)
                        )
                            throw error;
                    }
                    if (!current()) return;
                    const refreshed = client
                        .getQueryData<InfiniteData<Thread>>(queryKey)
                        ?.pages.flatMap((page) => page.messages)
                        .find((message) => String(message.id) === String(messageId))
                        ?.attachments?.find(
                            (item) => item.attachment_id === selected.attachment_id,
                        );
                    if (!refreshed) throw new Error('Attachment is no longer available.');
                    attachment = refreshed;
                }
                if (!current()) return;
                if (attachment.status !== 'ready' || !attachmentUrl(attachment))
                    throw new Error('Attachment is unavailable.');
                setMedia({
                    images: [
                        {
                            url: attachmentUrl(attachment),
                            original_url: attachment.original_url,
                            download_url: attachment.download_url,
                            type: attachment.mime_type,
                            name: attachment.name,
                        },
                    ],
                    index: 0,
                });
            } catch {
                if (current())
                    toast.error(__('This attachment is temporarily unavailable.', 'iarf-network'));
            }
        },
        [client, threadId],
    );
    const onContentClick = useCallback((event: MouseEvent<HTMLDivElement>) => {
        const target = event.target as HTMLElement;
        if (target.tagName !== 'IMG' || !viewRef.current.active) return;
        event.preventDefault();
        event.stopPropagation();
        intentRef.current = { view: viewRef.current };
        const image = target as HTMLImageElement;
        setMedia({
            images: [{ url: image.src, name: image.alt || __('Shared Image', 'iarf-network') }],
            index: 0,
        });
    }, []);
    return { media, close, onOpen, onRefresh, onContentClick };
}
