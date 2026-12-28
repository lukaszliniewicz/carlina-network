import { useLayoutEffect, useRef } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateNotificationPrefs, type NotificationPreferencesUpdate } from '@/api';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';

export type NotificationSaveStatus = 'idle' | 'saving' | 'saved' | 'error';

export interface NotificationPreferencesCommand {
    isPending: boolean;
    status: NotificationSaveStatus;
    mutate: (patch: NotificationPreferencesUpdate) => void;
}

/** One partial preference command owns its save and canonical cache refresh. */
export function useNotificationPreferencesCommand(): NotificationPreferencesCommand {
    const client = useQueryClient();
    const liveRef = useRef(false);
    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);
    const mutation = useMutation({
        mutationFn: updateNotificationPrefs,
        // The switches stay usable during a save, so a second change waits for the first.
        scope: { id: 'notification-preferences' },
        onSuccess: async (preferences) => {
            client.setQueryData(['notification-prefs'], preferences);
            await client.invalidateQueries({ queryKey: ['notification-prefs'] });
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(
                    getApiErrorMessage(
                        error,
                        __('Failed to save notification preferences.', 'iarf-network'),
                    ),
                );
        },
    });
    const status: NotificationSaveStatus = mutation.isPending
        ? 'saving'
        : mutation.isError
          ? 'error'
          : mutation.isSuccess
            ? 'saved'
            : 'idle';
    return {
        isPending: mutation.isPending,
        status,
        mutate: (patch: NotificationPreferencesUpdate) => {
            if (!liveRef.current) return;
            const captured = structuredClone(patch);
            void mutation.mutateAsync(captured).catch(() => undefined);
        },
    };
}
