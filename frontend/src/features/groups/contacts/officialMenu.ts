import { useMutation } from '@tanstack/react-query';
import { addStewardSharing } from '@/api';
import type { ContactRecord } from '@/api';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import type { MenuItem } from './contactUi';
import { useRefreshContacts } from './useContactsData';
import { confirmRemoveFromGroup } from './officialConfirm';

export type OfficialPanel = 'link' | 'propose';

/**
 * A steward's actions on one record, for its menu: link or add a record of the group's own, or
 * keep a linked one out of the group. Empty for anyone else.
 */
export function useOfficialMenuItems(
    record: ContactRecord | undefined,
    open: (panel: OfficialPanel) => void,
    onRemoved: () => void,
): MenuItem[] {
    const { groupId, rights, official } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const remove = useMutation({
        mutationFn: (contactId: number) =>
            addStewardSharing(groupId, { contact_id: contactId, mode: 'exclude' }),
        onSuccess: () => {
            void refresh();
            toast.success(
                __(
                    'Removed from this group. It is in the trash as no longer shared.',
                    'iarf-network',
                ),
                { duration: 5000 },
            );
            onRemoved();
        },
        onError: (error) =>
            toast.error(
                readContactFailure(error, __('The record could not be removed.', 'iarf-network'))
                    .message,
            ),
    });
    if (!record || !official || !rights.steward || record.deleted_at) return [];
    const status = record.official?.status;
    if (status === 'linked') {
        if (!record.official?.can_remove) return [];
        return [
            {
                key: 'official-remove',
                label: __('Remove from this group', 'iarf-network'),
                onSelect: async () => {
                    if (await confirmRemoveFromGroup(official.provider_name))
                        remove.mutate(record.id);
                },
            },
        ];
    }
    const items: MenuItem[] = [
        {
            key: 'official-link',
            label: sprintf(
                /* translators: %s: the name of a source of official records, such as "IARF records". */
                __('Link to a record in %s…', 'iarf-network'),
                official.provider_name,
            ),
            onSelect: () => open('link'),
        },
    ];
    if (official.writable && status !== 'remembered')
        items.push({
            key: 'official-propose',
            label: sprintf(
                /* translators: %s: the name of a source of official records, such as "IARF records". */
                __('Add to %s…', 'iarf-network'),
                official.provider_name,
            ),
            onSelect: () => open('propose'),
        });
    return items;
}
