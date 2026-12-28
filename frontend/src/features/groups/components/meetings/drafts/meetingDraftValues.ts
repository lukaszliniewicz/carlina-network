import type { MeetingDraftPayload } from '@/api/meetingDrafts';
import type {
    MeetingArtifactCreateInput,
    MeetingStorageProvider,
    MeetingType,
} from '@/api/meetings';
import { getUserTimezone } from '../../../../../shared/utils/timezone.ts';
import type { MeetingArtifactDraft } from '../meetingModels';

/** Editor values are private in-memory state; saved resources carry identity and revision. */
export type MeetingEditorValues = MeetingDraftPayload;

/** The minutes typed into the duration field: digits only. Anything else is no number. */
export const parseDurationText = (text: string): number | null =>
    /^\d+$/.test(text.trim()) ? Number(text.trim()) : null;
export const isValidDuration = (minutes: number | undefined): boolean =>
    minutes !== undefined && Number.isInteger(minutes) && minutes >= 1 && minutes <= 1440;

export function emptyMeetingEditor(
    type?: MeetingType,
    storageProvider: MeetingStorageProvider = 'local',
): MeetingEditorValues {
    return {
        title: '',
        description: '',
        announcement: '',
        type_id: type?.id || 0,
        schedule_mode: 'undecided',
        start_at: null,
        timezone: getUserTimezone(),
        duration_minutes: 60,
        storage_provider: storageProvider,
        gdrive_parent_id: '',
        create_agenda: false,
        generate_zoom: false,
        zoom_join_url: '',
        zoom_passcode: '',
        export_to_calendar: Boolean(type?.default_export_to_calendar),
        calendar_category_id: type?.default_calendar_category_id || 0,
        calendar_audience: type?.default_calendar_audience || 'network_members',
        share_zoom_with_calendar: type?.default_share_zoom ?? true,
        publish_activity: true,
        send_notifications: true,
        send_email_notifications: true,
        notification_subject: '',
        notify_all: false,
        notification_audience: 'group',
        reminders: {
            enabled: false,
            days_before: [3, 1],
            audience: 'group',
            channels: ['email', 'in_app', 'push'],
        },
        participant_user_ids: [],
        artifacts: [],
        poll: { poll_options: [], settings: { require_login: false, allow_vote_editing: true } },
    };
}
export const artifactEditorValues = (
    artifacts: MeetingArtifactCreateInput[],
): MeetingArtifactDraft[] =>
    artifacts.map((a) => ({
        kind: a.kind || 'other',
        title: a.title || '',
        gdrive_file_id: a.gdrive_file_id || '',
        url: a.url || '',
        shared_with_calendar: a.shared_with_calendar ?? false,
        source:
            a.provider === 'external'
                ? 'external'
                : a.create_google_file
                  ? 'google_doc'
                  : a.link_existing
                    ? 'drive_link'
                    : a.create_shortcut
                      ? 'drive_shortcut'
                      : 'drive_copy',
        google_type: a.google_type,
        origin: a.origin,
    }));
// The Google type and the origin are kept as they were saved: without them a sheet becomes a document.
export const artifactPayload = (artifacts: MeetingArtifactDraft[]): MeetingArtifactCreateInput[] =>
    artifacts.map((a) => ({
        kind: a.kind,
        title: a.title,
        gdrive_file_id: a.gdrive_file_id,
        url: a.url,
        provider: a.source === 'external' ? 'external' : 'gdrive',
        create_google_file: a.source === 'google_doc',
        link_existing: a.source === 'drive_link',
        create_shortcut: a.source === 'drive_shortcut',
        shared_with_calendar: a.shared_with_calendar ?? false,
        ...(a.source === 'google_doc' && a.google_type ? { google_type: a.google_type } : {}),
        ...(a.origin ? { origin: a.origin } : {}),
    }));

/** The body a draft is created or saved with: the editor values, the poll taking the meeting's own timezone and length. */
export function meetingDraftPayload(values: MeetingEditorValues) {
    return {
        ...values,
        poll: {
            ...values.poll,
            poll_options: values.poll?.poll_options || [],
            settings: {
                ...values.poll?.settings,
                timezone: values.timezone,
                duration_minutes: values.duration_minutes,
            },
        },
    };
}
