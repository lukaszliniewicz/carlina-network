import { useCallback, useLayoutEffect, useRef } from 'react';
import {
    useMutation,
    useMutationState,
    useQueryClient,
    type InfiniteData,
} from '@tanstack/react-query';
import { deleteMessage, toggleMessageLike } from '@/api';
import type { Message, Thread } from '@/types';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { isPersistedChatMessageId } from './chatMessageIdentity';
import { __, sprintf } from '@/shared/i18n/wordpress';

type ThreadPages = InfiniteData<Thread>;
type View = { active: boolean };
interface Command {
    kind: 'like' | 'delete';
    messageId: number | string;
    queryKey: readonly ['messages', number | string];
    view: View;
}
interface LikeChange {
    wasLiked: boolean;
    ownedLikes: number[];
}
const commandKey = ['chat-message-action'] as const;
const actorId = Number(window.IARF_Settings?.user_id || 0);
const sameMessage = (message: Message, id: number | string) => String(message.id) === String(id);

/** Message commands own their captured cache destination, never a later selection.
 * Pending mutation entries also lock the resource across conversation-view unmounts. */
export function useChatMessageActions(threadId?: number | string | null) {
    const client = useQueryClient();
    const viewRef = useRef<View>({ active: false });
    useLayoutEffect(() => {
        const lifetime = { active: true };
        viewRef.current = lifetime;
        return () => {
            lifetime.active = false;
        };
    }, [threadId]);
    const pendingIds = useMutationState({
        filters: { mutationKey: commandKey, status: 'pending' },
        select: (mutation) => (mutation.state.variables as Command).messageId,
    });
    const updateMessage = (command: Command, update: (message: Message) => Message) => {
        client.setQueryData<ThreadPages>(
            command.queryKey,
            (old) =>
                old && {
                    ...old,
                    pages: old.pages.map((page) => ({
                        ...page,
                        messages: page.messages.map((message) =>
                            sameMessage(message, command.messageId) ? update(message) : message,
                        ),
                    })),
                },
        );
    };
    const mutation = useMutation({
        mutationKey: commandKey,
        retry: false, // Likes toggle; replaying the request can undo the intended change.
        onMutate: async (command: Command): Promise<LikeChange | undefined> => {
            if (command.kind !== 'like') return;
            await client.cancelQueries({ queryKey: command.queryKey });
            const message = client
                .getQueryData<ThreadPages>(command.queryKey)
                ?.pages.flatMap((page) => page.messages)
                .find((message) => sameMessage(message, command.messageId));
            if (!message) return;
            const wasLiked = (message.iarf_likes || []).includes(actorId);
            updateMessage(command, (message) => ({
                ...message,
                iarf_likes: wasLiked
                    ? (message.iarf_likes || []).filter((id) => id !== actorId)
                    : [...(message.iarf_likes || []), actorId],
            }));
            // Read back after Query's structural sharing: ownership belongs to the
            // actual cached array, not the array supplied to setQueryData.
            const ownedLikes = client
                .getQueryData<ThreadPages>(command.queryKey)
                ?.pages.flatMap((page) => page.messages)
                .find((message) => sameMessage(message, command.messageId))?.iarf_likes;
            return ownedLikes ? { wasLiked, ownedLikes } : undefined;
        },
        mutationFn: async (command: Command) => {
            if (command.kind === 'delete') {
                const confirmed = await confirmDialog({
                    message: __('Delete this message?', 'iarf-network'),
                    confirmLabel: __('Delete message', 'iarf-network'),
                    tone: 'danger',
                });
                // A dialog may outlive the conversation where it was opened.
                if (!confirmed || !command.view.active) return { cancelled: true } as const;
                const response = await deleteMessage(command.messageId);
                if (!response.success || String(response.id) !== String(command.messageId))
                    throw new Error(
                        __('The server did not confirm the deleted message.', 'iarf-network'),
                    );
                return { cancelled: false, likes: undefined } as const;
            }
            const response = await toggleMessageLike(command.messageId);
            if (!response.success || !Array.isArray(response.likes))
                throw new Error(
                    __('The server did not confirm the message likes.', 'iarf-network'),
                );
            return { cancelled: false, likes: response.likes } as const;
        },
        onSuccess: (response, command, change) => {
            if (response.cancelled) return;
            if (command.kind === 'delete') {
                client.setQueryData<ThreadPages>(
                    command.queryKey,
                    (old) =>
                        old && {
                            ...old,
                            pages: old.pages.map((page) => ({
                                ...page,
                                messages: page.messages.filter(
                                    (message) => !sameMessage(message, command.messageId),
                                ),
                            })),
                        },
                );
                void client.invalidateQueries({ queryKey: ['threads'] });
            } else if (change && response.likes) {
                updateMessage(command, (message) =>
                    message.iarf_likes === change.ownedLikes
                        ? { ...message, iarf_likes: response.likes }
                        : message,
                );
            }
            void client.invalidateQueries({ queryKey: command.queryKey });
        },
        onError: (error, command, change) => {
            if (change)
                updateMessage(command, (message) => {
                    // Preserve incoming rows, edits and independently replaced likes.
                    if (message.iarf_likes !== change.ownedLikes) return message;
                    const likes = (message.iarf_likes || []).filter((id) => id !== actorId);
                    return {
                        ...message,
                        iarf_likes: change.wasLiked ? [...likes, actorId] : likes,
                    };
                });
            void client.invalidateQueries({ queryKey: command.queryKey });
            if (!command.view.active) return;
            const errorMessage = getApiErrorMessage(
                error,
                __('Could not update the message', 'iarf-network'),
            );
            toast.error(
                command.kind === 'like'
                    ? sprintf(
                          /* translators: %s: error message. */
                          __('Failed to like message: %s', 'iarf-network'),
                          errorMessage,
                      )
                    : sprintf(
                          /* translators: %s: error message. */
                          __('Failed to delete message: %s', 'iarf-network'),
                          errorMessage,
                      ),
            );
        },
    });
    const mutate = mutation.mutate;
    const start = useCallback(
        (kind: Command['kind'], messageId: number | string) => {
            if (!threadId || !isPersistedChatMessageId(messageId)) return;
            // Mutation registration is synchronous, before confirmation/cancellation
            // awaits. This also closes the gap before disabled buttons rerender.
            const busy = client
                .getMutationCache()
                .findAll({ mutationKey: commandKey, status: 'pending' })
                .some(
                    (entry) =>
                        String((entry.state.variables as Command).messageId) === String(messageId),
                );
            if (busy) return;
            mutate({ kind, messageId, queryKey: ['messages', threadId], view: viewRef.current });
        },
        [client, mutate, threadId],
    );
    return {
        like: useCallback((id: number | string) => start('like', id), [start]),
        remove: useCallback((id: number | string) => start('delete', id), [start]),
        isPending: (id: number | string) =>
            pendingIds.some((pending) => String(pending) === String(id)),
    };
}
