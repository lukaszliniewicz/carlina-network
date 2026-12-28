import { useQuery } from '@tanstack/react-query';
import { getGroupSettings } from '@/api/groups';
import { useLmsConnectionsQuery } from '@/features/lms/useLmsConnections';
import { meetingEditorStart, type MeetingEditorStart } from './newDraftStoragePolicy';

/**
 * Whether the meeting editor for a group can open. A new draft waits for the group's settings and the site's
 * connections, which decide where its files go. An existing draft does not wait for either.
 */
export function useMeetingEditorStart(
    groupId: number,
    draftId: number | undefined,
): MeetingEditorStart {
    const settings = useQuery({
        queryKey: ['group-settings', groupId],
        staleTime: 0,
        queryFn: () => getGroupSettings(groupId),
    });
    const connections = useLmsConnectionsQuery();
    return meetingEditorStart({ draftId, settings, connections });
}
