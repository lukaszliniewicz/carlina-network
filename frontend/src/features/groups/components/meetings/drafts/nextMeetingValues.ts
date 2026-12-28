import type {
    GroupMeeting,
    MeetingParticipant,
    MeetingStorageProvider,
    MeetingType,
} from '@/api/meetings';
import { emptyMeetingEditor, type MeetingEditorValues } from './meetingDraftValues.ts';
import { nextMeetingDate } from './nextMeetingDates.ts';

/** An earlier meeting and what is known around it, for a form that is filled in from it. */
export interface NextMeetingSource {
    meeting: GroupMeeting;
    participants: MeetingParticipant[];
    /** The folders the group offers, and the one it uses when nothing is chosen. */
    folders?: Array<{ id: string }>;
    usualFolder?: string;
}

/** The post of a meeting planned for several dates ends with a line that names them: they are not the next one's. */
const withoutFurtherDates = (text: string) =>
    text.replace(/\s*<p class="iarf-further-dates">.*?<\/p>/gs, '');

/**
 * The form for the next meeting: the settings of an earlier one with a suggested date. What belongs to that
 * one occasion stays with it: documents, minutes, replies, the poll and a Zoom link that was generated for it.
 * Whether it had a post does not carry over either: only the first of several dates has one, and it can be deleted.
 */
export function nextMeetingValues(
    { meeting, participants, folders = [], usualFolder }: NextMeetingSource,
    types: MeetingType[],
    storage: MeetingStorageProvider | undefined,
    now?: Date,
): MeetingEditorValues {
    const type =
        types.find((candidate) => candidate.id === meeting.type_id) ??
        (types.length === 1 ? types[0] : undefined);
    const blank = emptyMeetingEditor(type, storage);
    const folder = meeting.gdrive_parent_id || '';
    const keepsFolder =
        blank.storage_provider === 'gdrive' &&
        folder !== usualFolder &&
        folders.some((offered) => offered.id === folder);
    return {
        ...blank,
        title: meeting.title,
        description: meeting.description || '',
        announcement: withoutFurtherDates(meeting.announcement || ''),
        schedule_mode: 'date',
        start_at: nextMeetingDate(meeting.start_at, meeting.timezone, 'monthly', now),
        timezone: meeting.timezone,
        duration_minutes: meeting.duration_minutes,
        gdrive_parent_id: keepsFolder ? folder : '',
        create_agenda:
            blank.storage_provider === 'gdrive' &&
            (meeting.artifacts || []).some(
                (artifact) => artifact.kind === 'agenda' && artifact.origin === 'created_google',
            ),
        generate_zoom: meeting.zoom_created,
        // A link somebody typed is usually a standing room; a generated one ends with its meeting.
        zoom_join_url: meeting.zoom_created ? '' : meeting.zoom_join_url || '',
        zoom_passcode: meeting.zoom_created ? '' : meeting.zoom_passcode || '',
        export_to_calendar: meeting.export_to_calendar,
        calendar_category_id: meeting.calendar_category_id || 0,
        calendar_audience: meeting.calendar_audience,
        share_zoom_with_calendar: meeting.share_zoom_with_calendar,
        notify_all: meeting.notify_all,
        notification_audience: meeting.notification_audience || 'group',
        reminders: meeting.reminders || blank.reminders,
        participant_user_ids: participants.map((participant) => participant.user_id),
    };
}
