import { useLayoutEffect, useMemo, useRef } from 'react';
import { useQueryClient, type InfiniteData } from '@tanstack/react-query';
import axios from 'axios';
import api from '@/api';
import { postMessageEdit, postPrivateMessage } from '@/api/messagingRequests';
import type { Message, Thread } from '@/types';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __, sprintf } from '@/shared/i18n/wordpress';
import {
    chatDraftScope,
    chatDraftRecipients,
    type ChatDraftStore,
    type ChatUnsentMessage,
} from './chatDraftStore';
import {
    getMessageSendRetryIdentity,
    type MessageSendRetryIdentity,
} from './messageSendReliability';
import { constructMessageHtml, toOptimisticMessageAttachment } from './chatMessageContent';
import { refreshNewestThreadPage } from './chatThreadRefresh';

type ThreadPages = InfiniteData<Thread>;
/** One send's content, whether it comes from the box or from an unsent entry. */
type Payload = Omit<ChatUnsentMessage, 'id'>;
interface Options {
    store: ChatDraftStore;
    scope: string;
    threadId?: string | number | null;
    newToId?: string | null;
    conversationName: string;
    onThreadCreated?: (id: number) => void;
}

/**
 * A send refused for its rate goes again once by itself when the wait is this short. The composer is
 * closed while a message is on its way, so a longer wait is told instead: the message stays as not sent.
 */
const LONGEST_QUIET_WAIT_SECONDS = 5;

/** The seconds to wait before a refused send goes again by itself; null when it should be reported. */
const quietWaitSeconds = (error: unknown): number | null => {
    if (getApiErrorStatus(error) !== 429) return null;
    const named = axios.isAxiosError<{ data?: { retry_after?: unknown } }>(error)
        ? Number(error.response?.data?.data?.retry_after)
        : Number.NaN;
    return named > 0 && named <= LONGEST_QUIET_WAIT_SECONDS ? named : null;
};

const entryOf = (payload: Payload, retry: MessageSendRetryIdentity): ChatUnsentMessage => ({
    id: retry.key,
    message: payload.message,
    attachment: payload.attachment,
    replyingTo: payload.replyingTo,
    editingMessageId: payload.editingMessageId,
    retry,
});

/** Own the submitted snapshot and cache effects for the entire command lifetime.
 * Conversation navigation can change the view, never a command's destination. */
export function useChatMessageCommands({
    store,
    scope,
    threadId,
    newToId,
    conversationName,
    onThreadCreated,
}: Options) {
    const queryClient = useQueryClient();
    const viewRef = useRef<{ scope: string; alive: boolean } | null>(null);
    useLayoutEffect(() => {
        const view = { scope, alive: true };
        viewRef.current = view;
        return () => {
            view.alive = false;
        };
    }, [scope, store]);

    const isNew = !threadId;
    const queryKey = ['messages', threadId];
    const recipients = isNew ? chatDraftRecipients(newToId) : [];
    const isCurrentView = (view: { scope: string; alive: boolean } | null) =>
        Boolean(view?.alive && viewRef.current === view);

    /** An unchanged payload keeps the key it was first sent with, so the server recognises a resend. */
    const identify = (payload: Payload) => {
        const content = constructMessageHtml(
            payload.message,
            payload.replyingTo,
            payload.attachment,
        );
        const retry = getMessageSendRetryIdentity(
            {
                renderedMessage: content,
                attachmentData: payload.attachment,
                replyToData: payload.replyingTo,
                recipients,
                threadId: threadId ?? null,
                isNewConversation: isNew,
            },
            payload.retry,
        );
        return { content, retry };
    };

    /** A refused send goes again with the same key, so the server can recognise it if the first one landed. */
    const transmitNew = async (
        payload: Payload,
        content: string,
        retry: MessageSendRetryIdentity,
    ) => {
        const post = () =>
            postPrivateMessage(api, {
                content,
                idempotencyKey: retry.key,
                attachmentId: payload.attachment?.attachmentId,
                destination: isNew ? { recipients } : { threadId: Number(threadId) },
            });
        const { data } = await post().catch(async (error: unknown) => {
            const wait = quietWaitSeconds(error);
            if (wait === null) throw error;
            await new Promise((resolve) => window.setTimeout(resolve, wait * 1000));
            return post();
        });
        if (
            !data.success ||
            !Number.isInteger(data.id) ||
            data.id <= 0 ||
            !Number.isInteger(data.thread_id) ||
            data.thread_id <= 0
        ) {
            throw new Error(
                __(
                    'The server did not confirm the message identity. Retry to check the original send.',
                    'iarf-network',
                ),
            );
        }
        return data;
    };

    const transmitEdit = (editingId: number | string, payload: Payload, content: string) =>
        postMessageEdit(api, editingId, { content, attachment: payload.attachment });

    /** Reported always, with the conversation's name, so a member who has moved on knows which send failed. */
    const reportFailure = (error: unknown, editing: boolean, name: string) => {
        const reason = getApiErrorMessage(error, __('Could not save the message', 'iarf-network'));
        toast.error(
            editing
                ? sprintf(__('Failed to update: %s', 'iarf-network'), reason)
                : sprintf(__('Failed to send to %s: %s', 'iarf-network'), name, reason),
        );
    };

    const submit = () => {
        const draft = store.get(scope);
        if (!draft.message.trim() && !draft.attachment) return;
        const payload: Payload = {
            message: draft.message,
            attachment: draft.attachment,
            replyingTo: draft.replyingTo,
            editingMessageId: draft.editingMessageId,
            retry: draft.retry,
        };
        const { content, retry } = identify(payload);
        const token = store.acquire(scope);
        if (!token) return;
        const view = viewRef.current;
        const name = conversationName;
        const optimisticId = `temp-${retry.key}`;
        const editingId = payload.editingMessageId;
        // A new message is kept as not sent before anything is sent, in the same write that clears
        // the box, so a reload or a closed window cannot lose its text.
        const pending: ChatUnsentMessage | null = editingId
            ? null
            : { ...entryOf(payload, retry), sending: isNew ? 'busy' : 'row' };
        const cleared = store.patch(
            scope,
            {
                message: '',
                attachment: null,
                replyingTo: null,
                editingMessageId: null,
                retry: null,
                ...(pending ? { unsent: [...store.get(scope).unsent, pending] } : {}),
            },
            true,
        );
        const updatePreview = (update: (messages: Message[]) => Message[]) => {
            queryClient.setQueryData<ThreadPages>(
                queryKey,
                (old) =>
                    old && {
                        ...old,
                        pages: old.pages.map((page) => ({
                            ...page,
                            messages: update(page.messages),
                        })),
                    },
            );
        };
        void (async () => {
            try {
                if (editingId) {
                    await transmitEdit(editingId, payload, content);
                    // The submitted edit was cleared before transport. Later typing
                    // belongs to a new draft and is never reset by this completion.
                    void queryClient.invalidateQueries({ queryKey });
                } else {
                    if (!isNew) {
                        await queryClient.cancelQueries({ queryKey });
                        const preview: Message = {
                            id: optimisticId,
                            thread_id: Number(threadId),
                            sender_id: Number(window.IARF_Settings?.user_id || 0),
                            message: { rendered: content },
                            date: new Date(Date.now() + 1000).toISOString(),
                            type: 'text',
                            iarf_likes: [],
                            attachments: payload.attachment?.attachmentId
                                ? [toOptimisticMessageAttachment(payload.attachment)]
                                : [],
                            has_attachment: Boolean(payload.attachment?.attachmentId),
                        };
                        queryClient.setQueryData<ThreadPages>(
                            queryKey,
                            (old) =>
                                old && {
                                    ...old,
                                    pages: old.pages.map((page, index) =>
                                        index
                                            ? page
                                            : { ...page, messages: [...page.messages, preview] },
                                    ),
                                },
                        );
                        // Without loaded messages there is no row to stand in for the send, so the
                        // unsent row shows it as sending instead.
                        if (!queryClient.getQueryData(queryKey))
                            store.setSending(scope, retry.key, 'busy');
                    }
                    const data = await transmitNew(payload, content, retry);
                    store.removeUnsent(scope, retry.key);
                    if (!isNew) {
                        const alreadyDelivered = queryClient
                            .getQueryData<ThreadPages>(queryKey)
                            ?.pages.some((page) =>
                                page.messages.some(
                                    (message) => String(message.id) === String(data.id),
                                ),
                            );
                        updatePreview((messages) =>
                            messages.flatMap((message) =>
                                message.id !== optimisticId
                                    ? [message]
                                    : alreadyDelivered
                                      ? []
                                      : [{ ...message, id: data.id }],
                            ),
                        );
                        if (threadId)
                            void refreshNewestThreadPage(queryClient, threadId).catch(
                                () => undefined,
                            );
                    }
                    if (
                        isNew &&
                        isCurrentView(view) &&
                        store.adoptThread(scope, chatDraftScope(data.thread_id))
                    )
                        onThreadCreated?.(data.thread_id);
                }
                void queryClient.invalidateQueries({ queryKey: ['threads'] });
            } catch (error) {
                if (!isNew && !editingId)
                    updatePreview((messages) =>
                        messages.filter((message) => message.id !== optimisticId),
                    );
                // A failed edit returns to the box while the box is untouched. A failed new message
                // is already kept as not sent, and stops being on its way.
                if (editingId) {
                    const restored = store.restore(scope, cleared.revision, {
                        message: payload.message,
                        attachment: payload.attachment,
                        replyingTo: payload.replyingTo,
                        editingMessageId: editingId,
                        retry,
                    });
                    if (!restored) store.addUnsent(scope, entryOf(payload, retry));
                } else {
                    store.setSending(scope, retry.key, undefined);
                }
                reportFailure(error, Boolean(editingId), name);
            } finally {
                store.release(token);
            }
        })();
    };

    /** Send an unsent message again with the identity it was first sent with. */
    const resend = (id: string) => {
        const entry = store.get(scope).unsent.find((item) => item.id === id);
        if (!entry) return;
        const token = store.acquire(scope, id);
        if (!token) return;
        store.setSending(scope, id, 'busy');
        const view = viewRef.current;
        const name = conversationName;
        const { content, retry } = identify(entry);
        void (async () => {
            try {
                if (entry.editingMessageId) {
                    await transmitEdit(entry.editingMessageId, entry, content);
                    store.removeUnsent(scope, id);
                } else {
                    const data = await transmitNew(entry, content, retry);
                    store.removeUnsent(scope, id);
                    if (
                        isNew &&
                        isCurrentView(view) &&
                        store.adoptThread(scope, chatDraftScope(data.thread_id))
                    )
                        onThreadCreated?.(data.thread_id);
                }
                if (entry.editingMessageId) void queryClient.invalidateQueries({ queryKey });
                else if (threadId)
                    void refreshNewestThreadPage(queryClient, threadId).catch(() => undefined);
                void queryClient.invalidateQueries({ queryKey: ['threads'] });
            } catch (error) {
                store.setSending(scope, id, undefined);
                reportFailure(error, Boolean(entry.editingMessageId), name);
            } finally {
                store.release(token);
            }
        })();
    };

    /** Move an unsent message back into the box. Text already in the box follows it, so nothing is replaced. */
    const putBack = (id: string) => {
        if (!store.canPutBack(scope, id)) return;
        const draft = store.get(scope);
        const entry = draft.unsent.find((item) => item.id === id);
        if (!entry) return;
        store.removeUnsent(scope, id);
        store.patch(
            scope,
            entry.editingMessageId
                ? {
                      message: entry.message,
                      attachment: entry.attachment,
                      replyingTo: entry.replyingTo,
                      editingMessageId: entry.editingMessageId,
                      retry: entry.retry,
                  }
                : {
                      message: [entry.message, draft.message].filter(Boolean).join('\n'),
                      attachment: draft.attachment ?? entry.attachment,
                      replyingTo: draft.replyingTo ?? entry.replyingTo,
                      retry: entry.retry,
                  },
            true,
        );
    };

    /** Drop an unsent message for good. A send on its way is left to finish. */
    const discard = (id: string) => {
        const entry = store.get(scope).unsent.find((item) => item.id === id);
        if (entry && !entry.sending) store.removeUnsent(scope, id);
    };

    // The history is memoised and receives these handlers. They keep one identity, and each call runs
    // the handler of the latest render, so a presence or header update does not repaint the messages.
    const handlersRef = useRef({ submit, resend, putBack, discard });
    useLayoutEffect(() => {
        handlersRef.current = { submit, resend, putBack, discard };
    });
    return useMemo(
        () => ({
            submit: () => handlersRef.current.submit(),
            resend: (id: string) => handlersRef.current.resend(id),
            putBack: (id: string) => handlersRef.current.putBack(id),
            discard: (id: string) => handlersRef.current.discard(id),
        }),
        [],
    );
}
