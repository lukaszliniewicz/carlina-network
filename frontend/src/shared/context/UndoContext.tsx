import { useState, useCallback, useMemo, type ReactNode, useRef, useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import api from '@/api/client';
import type { ActivityPostPayload } from '@/types';
import type { PostDraftSnapshot } from '@/shared/components/postDraft';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { UndoContext, type RestoredPostDraft, type UndoContextValue } from './undoContextState';
import { __ } from '@/shared/i18n/wordpress';

const UNDO_WINDOW_MS = 15_000;
interface PublishedPostAction {
    timer: ReturnType<typeof setTimeout>;
    expiresAt: number;
    undoing: boolean;
    activityId: number;
    payload: ActivityPostPayload;
    snapshot?: PostDraftSnapshot;
}

function createdActivityId(response: unknown): number | null {
    if (!response || typeof response !== 'object') return null;
    const activity = 'data' in response ? response.data : response;
    if (!activity || typeof activity !== 'object' || !('id' in activity)) return null;
    const id = Number(activity.id);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

export function UndoProvider({ children }: { children: ReactNode }) {
    const queryClient = useQueryClient();
    const actionsRef = useRef<Map<string, PublishedPostAction>>(new Map());
    const [restoredDraft, setRestoredDraft] = useState<RestoredPostDraft | null>(null);

    const restore = useCallback((action: PublishedPostAction) => {
        const origin = action.snapshot?.origin;
        if (origin && origin !== window.location.pathname + window.location.search) {
            window.history.pushState(null, '', origin);
            window.dispatchEvent(new PopStateEvent('popstate'));
        }
        setRestoredDraft({ type: 'post', payload: action.payload, snapshot: action.snapshot });
    }, []);

    const expire = useCallback((id: string) => {
        const action = actionsRef.current.get(id);
        if (action?.undoing) return;
        actionsRef.current.delete(id);
        toast.dismiss(id);
        toast.dismiss(`${id}-retry`);
    }, []);

    const cancelAndRestore = useCallback(
        async function undoPublishedPost(id: string) {
            const action = actionsRef.current.get(id);
            if (!action || action.undoing) return;
            if (Date.now() >= action.expiresAt) {
                expire(id);
                return;
            }
            action.undoing = true;
            clearTimeout(action.timer);
            toast.dismiss(id);
            toast.dismiss(`${id}-retry`);
            toast.info(__('Removing your post…', 'iarf-network'), {
                id: `${id}-removing`,
                duration: null,
            });
            try {
                await api.delete(`buddypress/v1/activity/${action.activityId}`);
            } catch (error) {
                action.undoing = false;
                const remaining = action.expiresAt - Date.now();
                if (remaining > 0) action.timer = setTimeout(() => expire(id), remaining);
                else actionsRef.current.delete(id);
                // Never restore an editable draft while the published copy still exists.
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Could not undo. Your post is still published.', 'iarf-network'),
                    ),
                    {
                        id: `${id}-retry`,
                        title: __('Post could not be removed', 'iarf-network'),
                        ...(remaining > 0
                            ? {
                                  duration: null,
                                  action: {
                                      label: __('Try Undo again', 'iarf-network'),
                                      onClick: () => undoPublishedPost(id),
                                  },
                              }
                            : {}),
                    },
                );
                return;
            } finally {
                toast.dismiss(`${id}-removing`);
            }
            actionsRef.current.delete(id);
            void queryClient.invalidateQueries({
                predicate: (query) => /activity|thread|topic/.test(String(query.queryKey[0])),
            });
            restore(action);
        },
        [expire, queryClient, restore],
    );

    const publishWithUndo = useCallback(
        async (
            payload: ActivityPostPayload,
            executeApiCall: (data: ActivityPostPayload) => unknown | Promise<unknown>,
            snapshot?: PostDraftSnapshot,
        ) => {
            const response = await executeApiCall(payload);
            const activityId = createdActivityId(response);
            if (!activityId) {
                toast.success(__('Published.', 'iarf-network'));
                return;
            }
            const id = `published-post-${activityId}`;
            const previous = actionsRef.current.get(id);
            if (previous) clearTimeout(previous.timer);
            const expiresAt = Date.now() + UNDO_WINDOW_MS;
            const timer = setTimeout(() => expire(id), UNDO_WINDOW_MS);
            actionsRef.current.set(id, {
                timer,
                expiresAt,
                undoing: false,
                activityId,
                payload,
                snapshot,
            });
            toast.success(
                snapshot?.savedRecommendation
                    ? __(
                          'Undo this discussion post within 15 seconds. The Library entry stays saved.',
                          'iarf-network',
                      )
                    : __(
                          'Your post is in the feed. You can undo it for 15 seconds.',
                          'iarf-network',
                      ),
                {
                    id,
                    duration: null,
                    title: __('Published.', 'iarf-network'),
                    action: {
                        label: __('Undo', 'iarf-network'),
                        onClick: () => cancelAndRestore(id),
                    },
                },
            );
        },
        [cancelAndRestore, expire],
    );

    useEffect(() => {
        const actions = actionsRef.current;
        return () => {
            for (const [id, action] of actions) {
                clearTimeout(action.timer);
                toast.dismiss(id);
                toast.dismiss(`${id}-retry`);
            }
            actions.clear();
        };
    }, []);

    const clearRestoredDraft = useCallback(() => setRestoredDraft(null), []);
    const value = useMemo<UndoContextValue>(
        () => ({ publishWithUndo, cancelAndRestore, restoredDraft, clearRestoredDraft }),
        [publishWithUndo, cancelAndRestore, restoredDraft, clearRestoredDraft],
    );
    return <UndoContext value={value}>{children}</UndoContext>;
}
