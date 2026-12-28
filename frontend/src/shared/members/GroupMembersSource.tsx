import { useId, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getGroupMembersPage, getGroupsWithReadableMembers } from '@/api/groups';
import SelectField from '@/shared/components/ui/SelectField';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { LoadMembers } from './useMemberSelection';

/** Adds everyone from one group to the selection, as far as the group lets this person see its members. */
export default function GroupMembersSource({
    addPages,
}: {
    addPages: (load: LoadMembers) => Promise<void>;
}) {
    const fieldId = useId();
    const [chosen, setChosen] = useState('');
    const { data: groups = [] } = useQuery({
        queryKey: ['groups-with-readable-members', window.IARF_Settings?.user_id],
        queryFn: ({ signal }) => getGroupsWithReadableMembers(signal),
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    if (groups.length === 0) return null;

    const addGroup = async (groupId: string) => {
        setChosen(groupId);
        await addPages((page, signal) => getGroupMembersPage(Number(groupId), page, signal));
        // Back to the prompt, so that the same group can be chosen again.
        setChosen('');
    };

    return (
        <div className="mt-3">
            <label htmlFor={fieldId} className="mb-1 block text-xs font-bold text-gray-600">
                {__('Add everyone from a group', 'iarf-network')}
            </label>
            <SelectField
                id={fieldId}
                fieldSize="sm"
                value={chosen}
                onChange={(event) => void addGroup(event.target.value)}
            >
                <option value="" disabled>
                    {__('Choose a group…', 'iarf-network')}
                </option>
                {groups.map((group) => (
                    <option key={group.id} value={group.id}>
                        {group.name}
                    </option>
                ))}
            </SelectField>
        </div>
    );
}
