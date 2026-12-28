import { lazy, Suspense } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getMeetingParticipants, type GroupMeeting } from '@/api/meetings';
import { getGroupSettings } from '@/api/groups';
import { LoadFailed } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import type { MeetingDraftWorkspaceProps } from './drafts/MeetingDraftWorkspace';
import { useMeetingEditorStart } from './drafts/useMeetingEditorStart';

// Keep draft preparation and its API dependencies behind the editor's loading boundary.
const Workspace = lazy(() =>
    import('./drafts/MeetingDraftWorkspace').then((module) => ({
        default: module.MeetingDraftWorkspace,
    })),
);

type MeetingFormModalProps = Omit<MeetingDraftWorkspaceProps, 'newDraftStorage' | 'source'> & {
    /** The meeting a new draft follows: the form opens with its settings and the next date. */
    after?: GroupMeeting;
};

export function MeetingFormModal({ after, ...props }: MeetingFormModalProps) {
    const start = useMeetingEditorStart(props.group.id, props.draftId);
    const participants = useQuery({
        queryKey: ['meeting-participants', props.group.id, after?.id || 0],
        staleTime: 0,
        queryFn: () => getMeetingParticipants(props.group.id, after!.id),
        enabled: Boolean(after),
    });
    // The same answer the editor's start waits for; read again here for the folders the group offers.
    const settings = useQuery({
        queryKey: ['group-settings', props.group.id],
        staleTime: 0,
        queryFn: () => getGroupSettings(props.group.id),
        enabled: Boolean(after),
    });
    if (start.status === 'failed')
        return (
            <LoadFailed
                query={start.query}
                message={__(
                    'The meeting editor could not open, because its settings could not be read.',
                    'iarf-network',
                )}
            />
        );
    // Without the list the form would quietly leave everybody out.
    if (participants.isLoadingError)
        return (
            <LoadFailed
                query={participants}
                message={__(
                    'The next meeting could not be prepared, because the people invited to this one could not be read.',
                    'iarf-network',
                )}
            />
        );
    const loading = <p role="status">{__('Loading meeting editor…', 'iarf-network')}</p>;
    if (start.status === 'pending' || (after && !participants.data)) return loading;
    const source =
        after && participants.data
            ? {
                  meeting: after,
                  participants: participants.data,
                  folders: settings.data?.gdrive_folders,
                  usualFolder: settings.data?.meeting_gdrive_parent?.id,
              }
            : undefined;
    const editorKey = `${props.group.id}:${props.draftId || 'new'}`;
    return (
        <Suspense fallback={loading}>
            <Workspace
                key={editorKey}
                {...props}
                source={source}
                newDraftStorage={start.newDraftStorage}
            />
        </Suspense>
    );
}
