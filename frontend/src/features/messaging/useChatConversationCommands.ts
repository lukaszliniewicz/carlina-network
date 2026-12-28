import { useCallback, useLayoutEffect, useRef } from 'react';
import {
    useMutation,
    useMutationState,
    useQueryClient,
    type InfiniteData,
    type QueryClient,
} from '@tanstack/react-query';
import api, { deleteThread } from '@/api';
import { postThreadSubject } from '@/api/messagingRequests';
import type { Thread } from '@/types';
import { confirmDialog, toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { ChatDraftStore } from './chatDraftStore';
import { __, sprintf } from '@/shared/i18n/wordpress';

type View = { active: boolean };
interface Command {
    kind: 'rename' | 'hide' | 'leave';
    threadId: number | string;
    queryKey: readonly ['messages', number | string];
    scope: string;
    store: ChatDraftStore;
    view: View;
    subject?: string;
    revision?: number;
    token: symbol | null;
    onRemoved?: () => void;
}
const commandKey = ['chat-conversation-command'] as const;

/** Background reads must not undo a pending/completed hide in its original view.
 * A newly selected view retires the old lifetime and can intentionally reopen it. */
export function isChatThreadReadBlocked(client: QueryClient, threadId?: number | string | null) {
    if (!threadId) return false;
    return client
        .getMutationCache()
        .findAll({ mutationKey: commandKey })
        .some((mutation) => {
            const command = mutation.state.variables as Command | undefined;
            return (
                command &&
                command.kind !== 'rename' &&
                String(command.threadId) === String(threadId) &&
                (mutation.state.status === 'pending' ||
                    (mutation.state.status === 'success' &&
                        mutation.state.data === true &&
                        command.view.active))
            );
        });
}

export function useChatConversationCommands({
    threadId,
    scope,
    store,
    onRemoved,
    cancelRead,
}: {
    threadId?: number | string | null;
    scope: string;
    store: ChatDraftStore;
    onRemoved?: () => void;
    cancelRead: () => void;
}) {
    const client = useQueryClient();
    const viewRef = useRef<View>({ active: false });
    useLayoutEffect(() => {
        const view = { active: true };
        viewRef.current = view;
        return () => {
            view.active = false;
        };
    }, [scope, store]);
    const pending = useMutationState({
        filters: { mutationKey: commandKey, status: 'pending' },
        select: (mutation) => String((mutation.state.variables as Command).threadId),
    });
    const mutation = useMutation({
        mutationKey: commandKey,
        retry: false, // Rename inserts a system message; it has no replay key.
        onMutate: async (command: Command) => {
            if (command.kind !== 'rename') {
                cancelRead();
                await client.cancelQueries({ queryKey: command.queryKey, exact: true });
            }
        },
        mutationFn: async (command: Command) => {
            if (command.kind === 'rename') {
                const { data } = await postThreadSubject(api, command.threadId, command.subject);
                if (!data.success || typeof data.subject !== 'string')
                    throw new Error(
                        __('The server did not confirm the conversation name.', 'iarf-network'),
                    );
                client.setQueryData<InfiniteData<Thread>>(
                    command.queryKey,
                    (old) =>
                        old && {
                            ...old,
                            pages: old.pages.map((page) => ({ ...page, subject: data.subject })),
                        },
                );
                if (command.store.getSubject(command.scope).revision === command.revision)
                    command.store.patchSubject(command.scope, {
                        isEditing: false,
                        text: data.subject,
                    });
                void client.invalidateQueries({ queryKey: command.queryKey });
                return true;
            }
            const confirmed = await confirmDialog(
                command.kind === 'hide'
                    ? {
                          title: __('Hide conversation?', 'iarf-network'),
                          message: __('Hide this conversation from your inbox?', 'iarf-network'),
                          confirmLabel: __('Hide conversation', 'iarf-network'),
                          tone: 'danger',
                      }
                    : {
                          title: __('Leave conversation?', 'iarf-network'),
                          message: __(
                              'You will no longer receive messages from this group conversation.',
                              'iarf-network',
                          ),
                          confirmLabel: __('Leave', 'iarf-network'),
                          tone: 'danger',
                      },
            );
            if (!confirmed || !command.view.active) return false;
            const data =
                command.kind === 'hide'
                    ? await deleteThread(command.threadId)
                    : (
                          await api.post<{ success: boolean }>(
                              `iarf/v1/messages/thread/${command.threadId}/leave`,
                          )
                      ).data;
            if (!data.success)
                throw new Error(
                    __('The server did not confirm conversation removal.', 'iarf-network'),
                );
            // Never refetch this hidden thread on completion: GET can reopen it.
            void client.invalidateQueries({ queryKey: command.queryKey, refetchType: 'none' });
            return true;
        },
        onSuccess: (completed, command) => {
            if (!completed) return;
            void client.invalidateQueries({ queryKey: ['threads'] });
            if (command.kind !== 'rename' && command.view.active) command.onRemoved?.();
        },
        onError: (error, command) => {
            if (!command.view.active) return;
            const errorMessage = getApiErrorMessage(
                error,
                __('Could not update the conversation', 'iarf-network'),
            );
            toast.error(
                command.kind === 'rename'
                    ? sprintf(
                          /* translators: %s: error message. */
                          __('Failed to update name: %s', 'iarf-network'),
                          errorMessage,
                      )
                    : command.kind === 'hide'
                      ? sprintf(
                            /* translators: %s: error message. */
                            __('Failed to hide conversation: %s', 'iarf-network'),
                            errorMessage,
                        )
                      : sprintf(
                            /* translators: %s: error message. */
                            __('Failed to leave conversation: %s', 'iarf-network'),
                            errorMessage,
                        ),
            );
        },
        onSettled: (_data, _error, command) => {
            if (command.token) command.store.release(command.token);
        },
    });
    const mutate = mutation.mutate;
    const start = useCallback(
        (kind: Command['kind'], subject?: string) => {
            if (!threadId || isChatThreadReadBlocked(client, threadId)) return;
            if (
                client
                    .getMutationCache()
                    .findAll({ mutationKey: commandKey, status: 'pending' })
                    .some(
                        (entry) =>
                            String((entry.state.variables as Command).threadId) ===
                            String(threadId),
                    )
            )
                return;
            const token = kind === 'rename' ? null : store.acquire(scope);
            if (kind !== 'rename' && !token) return;
            mutate({
                kind,
                threadId,
                queryKey: ['messages', threadId],
                scope,
                store,
                view: viewRef.current,
                subject,
                revision: store.getSubject(scope).revision,
                token,
                onRemoved,
            });
        },
        [client, mutate, onRemoved, scope, store, threadId],
    );
    return {
        rename: useCallback((subject: string) => start('rename', subject), [start]),
        hide: useCallback(() => start('hide'), [start]),
        leave: useCallback(() => start('leave'), [start]),
        isPending: pending.includes(String(threadId)),
    };
}
