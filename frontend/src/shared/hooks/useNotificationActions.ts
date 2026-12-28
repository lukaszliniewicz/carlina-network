import { useIsMutating, useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from '@/shared/feedback';
import { shellRestDelete, shellRestPost } from '@/shared/utils/shellRest';
import { __ } from '@/shared/i18n/wordpress';

export const NOTIFICATION_MUTATION_KEY = ['notification-action'] as const;
type Notification = { id?: number | string; is_new?: boolean | number | string };
/** The panel keeps one list, the Notifications tab a list for every page it has loaded. */
type NotificationPages = { pages: { notes: Notification[] }[]; pageParams: unknown[] };
type CachedNotifications = Notification[] | NotificationPages;
type NotificationAction =
    { type: 'clear' } | { type: 'read-all' } | { type: 'delete' | 'read'; id: number | string };

const isUnread = (note: Notification) =>
    note.is_new === true || note.is_new === 1 || note.is_new === '1';

const notesOf = (cached: CachedNotifications | undefined) =>
    Array.isArray(cached) ? cached : (cached?.pages.flatMap((page) => page.notes) ?? []);

const changeNotes = (
    cached: CachedNotifications | undefined,
    change: (notes: Notification[]) => Notification[],
) =>
    !cached || Array.isArray(cached)
        ? cached && change(cached)
        : {
              ...cached,
              pages: cached.pages.map((page) => ({ ...page, notes: change(page.notes) })),
          };

export function useNotificationsBusy() {
    return useIsMutating({ mutationKey: NOTIFICATION_MUTATION_KEY }) > 0;
}

export function useNotificationActions() {
    const queryClient = useQueryClient();
    const busy = useNotificationsBusy();
    const mutation = useMutation({
        mutationKey: NOTIFICATION_MUTATION_KEY,
        mutationFn: async (action: NotificationAction) => {
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 20_000);
            try {
                if (action.type === 'clear' || action.type === 'read-all') {
                    return await shellRestPost(
                        `iarf/v1/notifications/${action.type}`,
                        {},
                        controller.signal,
                    );
                }
                const path = `buddypress/v1/notifications/${action.id}`;
                return await (action.type === 'delete'
                    ? shellRestDelete(path, controller.signal)
                    : shellRestPost(path, { context: 'edit', is_new: '0' }, controller.signal));
            } finally {
                window.clearTimeout(timeout);
            }
        },
        onMutate: async (action) => {
            await Promise.all([
                queryClient.cancelQueries({ queryKey: ['notifications'] }),
                queryClient.cancelQueries({ queryKey: ['notifications-count'] }),
            ]);
            const lists = queryClient.getQueriesData<CachedNotifications>({
                queryKey: ['notifications'],
            });
            const count = queryClient.getQueryData<number>(['notifications-count']);
            const all = action.type === 'clear' || action.type === 'read-all';
            const matches = (note: Notification) =>
                all || ('id' in action && String(note.id) === String(action.id));
            const removedUnread = lists.some(([, cached]) =>
                notesOf(cached).some((note) => matches(note) && isUnread(note)),
            );

            queryClient.setQueriesData<CachedNotifications>(
                { queryKey: ['notifications'] },
                (cached) =>
                    changeNotes(cached, (notes) =>
                        action.type === 'clear' || action.type === 'delete'
                            ? notes.filter((note) => !matches(note))
                            : notes.map((note) =>
                                  matches(note) ? { ...note, is_new: false } : note,
                              ),
                    ),
            );
            queryClient.setQueryData<number>(['notifications-count'], (current) =>
                all
                    ? 0
                    : current === undefined
                      ? current
                      : Math.max(0, current - (removedUnread ? 1 : 0)),
            );
            return { lists, count };
        },
        onError: (_error, action, previous) => {
            for (const [key, data] of previous?.lists || []) queryClient.setQueryData(key, data);
            if (previous?.count !== undefined)
                queryClient.setQueryData(['notifications-count'], previous.count);
            toast.error(
                action.type === 'clear' || action.type === 'delete'
                    ? __('Notifications could not be cleared. Please try again.', 'iarf-network')
                    : __(
                          'Notifications could not be marked as read. Please try again.',
                          'iarf-network',
                      ),
            );
        },
        onSettled: () => {
            // Readers pause during the optimistic change. Mark them stale now;
            // re-enabling them after settlement refreshes the authoritative state.
            void queryClient.invalidateQueries({
                queryKey: ['notifications'],
                refetchType: 'none',
            });
            void queryClient.invalidateQueries({
                queryKey: ['notifications-count'],
                refetchType: 'none',
            });
        },
    });

    return {
        ...mutation,
        isPending: busy,
        mutate: (action: NotificationAction) => {
            if (!queryClient.isMutating({ mutationKey: NOTIFICATION_MUTATION_KEY }))
                mutation.mutate(action);
        },
    };
}
