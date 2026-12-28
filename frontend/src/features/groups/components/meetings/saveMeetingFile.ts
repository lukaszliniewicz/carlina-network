import { downloadMeetingIcs, type GroupMeeting } from '@/api';
import { toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';

/** Downloads the meeting as a calendar file, and says so when it cannot. */
export const saveMeetingFile = (groupId: number, meeting: GroupMeeting): void => {
    void downloadMeetingIcs(groupId, meeting.id, `${meeting.title || 'meeting'}.ics`).catch(() =>
        toast.error(__('Could not download the calendar file.', 'iarf-network')),
    );
};
