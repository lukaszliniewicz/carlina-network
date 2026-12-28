import client from './client';
import type { MeetingParticipant } from './meetings';

export const setMeetingParticipants = (
    groupId: number,
    meetingId: number,
    userIds: number[],
    notificationAudience: 'group' | 'selected',
): Promise<MeetingParticipant[]> =>
    client
        .put<MeetingParticipant[]>(`iarf/v1/groups/${groupId}/meetings/${meetingId}/participants`, {
            user_ids: userIds,
            notification_audience: notificationAudience,
        })
        .then((response) => response.data);
