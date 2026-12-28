import { useLayoutEffect, useRef } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { createRosterItem, updateRosterItem, type RosterItemInput } from '@/api';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import { invalidParameterField, isTakenConflict } from './rosterErrors';

type Save = { containerId: number; itemId?: number; payload: RosterItemInput };

/**
 * Saves one item. `onFieldError` takes a field the server refused and returns true when the form
 * shows its own sentence there; any other refusal becomes a notice.
 */
export function useRosterItemCommand(
    containerId: number,
    itemId: number | undefined,
    onSaved: () => void,
    onFieldError?: (field: string) => boolean,
) {
    const client = useQueryClient();
    const liveRef = useRef(false);
    const pendingRef = useRef(false);

    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);

    const mutation = useMutation({
        mutationFn: ({ itemId, payload }: Save) =>
            itemId === undefined ? createRosterItem(payload) : updateRosterItem(itemId, payload),
        onSuccess: (_result, target) => {
            void client.invalidateQueries({ queryKey: ['roster-items', target.containerId] });
            if (liveRef.current) onSaved();
        },
        onError: (error: unknown) => {
            if (!liveRef.current) return;
            const field = invalidParameterField(error);
            if (field) {
                if (!onFieldError?.(field)) {
                    toast.error(
                        __(
                            'This item could not be saved. Check the form and try again.',
                            'iarf-network',
                        ),
                    );
                }
                return;
            }
            if (isTakenConflict(error)) {
                void client.invalidateQueries({ queryKey: ['roster-items', containerId] });
            }
            toast.error(getApiErrorMessage(error, __('Failed to save item', 'iarf-network')));
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });

    return {
        isPending: mutation.isPending,
        canClose: () => liveRef.current && !pendingRef.current,
        submit: (payload: RosterItemInput) => {
            if (!liveRef.current || pendingRef.current) return;
            pendingRef.current = true;
            return mutation
                .mutateAsync({ containerId, itemId, payload: structuredClone(payload) })
                .catch(() => undefined);
        },
    };
}
