import { useLayoutEffect, useRef } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
    publishMeetingToCalendar,
    republishGroupMeetingActivity,
    syncMeetingCalendar,
    unpublishMeetingCalendar,
    updateGroupMeeting,
} from '@/api';
import type {
    MeetingCalendarPublishInput,
    RepublishGroupMeetingActivityInput,
    UpdateGroupMeetingInput,
} from '@/api';
import type { MeetingNotificationAudience } from '@/api/meetingDrafts';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { warnCalendarNotUpdated } from './calendarWarning';

type Target = { groupId: number; meetingId: number };
type Command =
    | { kind: 'update'; payload: UpdateGroupMeetingInput }
    | { kind: 'participants'; ids: number[]; audience: MeetingNotificationAudience }
    | { kind: 'publish'; payload: MeetingCalendarPublishInput }
    | { kind: 'sync' | 'unpublish' }
    | { kind: 'republish'; payload: RepublishGroupMeetingActivityInput };
// What a command answered: the calendar warning of a meeting change, and whether an email was requested.
type CommandResult = { calendarWarning: string | null; emailRequested: boolean };
const NO_RESULT: CommandResult = { calendarWarning: null, emailRequested: false };
const messages = (): Record<string, string> => ({
    update: __('Could not update meeting', 'iarf-network'),
    participants: __('Could not update meeting participants', 'iarf-network'),
    publish: __('Could not publish calendar event', 'iarf-network'),
    sync: __('Could not sync calendar event', 'iarf-network'),
    unpublish: __('Could not unpublish calendar event', 'iarf-network'),
    republish: __('Could not republish meeting', 'iarf-network'),
});

export function useMeetingWorkspaceCommands(
    groupId: number,
    meetingId: number,
    onUpdated: () => void,
) {
    const queryClient = useQueryClient();
    const liveRef = useRef(false);
    const pendingRef = useRef(false);
    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);
    const refresh = ({ groupId, meetingId }: Target) => {
        void queryClient.invalidateQueries({ queryKey: ['group-meetings', groupId] });
        void queryClient.invalidateQueries({ queryKey: ['group-meeting', groupId, meetingId] });
    };
    const mutation = useMutation({
        mutationFn: async ({ target, command }: { target: Target; command: Command }) => {
            const { groupId, meetingId } = target;
            switch (command.kind) {
                case 'participants': {
                    const { setMeetingParticipants } = await import('@/api/meetingParticipants');
                    await setMeetingParticipants(groupId, meetingId, command.ids, command.audience);
                    return NO_RESULT;
                }
                case 'update':
                    const answer = await updateGroupMeeting(groupId, meetingId, command.payload);
                    return {
                        calendarWarning: answer.calendar_warning || null,
                        emailRequested: false,
                    };
                case 'publish':
                    await publishMeetingToCalendar(groupId, meetingId, command.payload);
                    return NO_RESULT;
                case 'sync':
                    await syncMeetingCalendar(groupId, meetingId);
                    return NO_RESULT;
                case 'unpublish':
                    await unpublishMeetingCalendar(groupId, meetingId);
                    return NO_RESULT;
                case 'republish':
                    return {
                        calendarWarning: null,
                        emailRequested: !!(
                            await republishGroupMeetingActivity(groupId, meetingId, command.payload)
                        ).email_notification_requested,
                    };
            }
        },
        onSuccess: (result, { target, command }) => {
            if (command.kind === 'participants') {
                void queryClient.invalidateQueries({
                    queryKey: ['meeting-participants', target.groupId, target.meetingId],
                });
                void queryClient.invalidateQueries({
                    queryKey: ['shared-meeting-access', target.groupId, target.meetingId],
                });
            } else refresh(target);
            if (!liveRef.current) return;
            if (command.kind === 'update') {
                onUpdated();
                if (result.calendarWarning)
                    warnCalendarNotUpdated(result.calendarWarning, {
                        title: __(
                            'Meeting updated, but the calendar entry was not',
                            'iarf-network',
                        ),
                        groupId: target.groupId,
                        meetingId: target.meetingId,
                        onSynced: () => refresh(target),
                    });
                else toast.success(__('Meeting updated', 'iarf-network'));
            }
            if (command.kind === 'participants') {
                refresh(target);
                onUpdated();
                toast.success(__('Meeting participants updated', 'iarf-network'));
            }
            if (command.kind === 'republish')
                toast.success(
                    result.emailRequested
                        ? __('Meeting republished; reminder email requested.', 'iarf-network')
                        : __('Meeting republished in the group feed.', 'iarf-network'),
                );
        },
        onError: (error: unknown, { command }) => {
            if (liveRef.current) toast.error(getApiErrorMessage(error, messages()[command.kind]));
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const execute = (command: Command) => {
        if (!liveRef.current || pendingRef.current || !meetingId) return;
        pendingRef.current = true;
        mutation.mutate({ target: { groupId, meetingId }, command });
    };
    return {
        isPending: mutation.isPending,
        canNavigate: () => liveRef.current && !pendingRef.current,
        refreshMeeting: () => refresh({ groupId, meetingId }),
        updateMutation: {
            isPending: mutation.isPending,
            mutate: (payload: UpdateGroupMeetingInput) => execute({ kind: 'update', payload }),
        },
        participantMutation: {
            isPending: mutation.isPending,
            mutate: (value: { ids: number[]; audience: MeetingNotificationAudience }) =>
                execute({ kind: 'participants', ...value }),
        },
        publishMutation: {
            isPending: mutation.isPending,
            mutate: (payload: MeetingCalendarPublishInput) => execute({ kind: 'publish', payload }),
        },
        syncMutation: { isPending: mutation.isPending, mutate: () => execute({ kind: 'sync' }) },
        unpublishMutation: {
            isPending: mutation.isPending,
            mutate: () => execute({ kind: 'unpublish' }),
        },
        republishMutation: {
            isPending: mutation.isPending,
            mutate: (payload: RepublishGroupMeetingActivityInput) =>
                execute({ kind: 'republish', payload }),
        },
    };
}
