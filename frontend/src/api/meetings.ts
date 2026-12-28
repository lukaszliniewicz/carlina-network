import client from './client';

export type MeetingArtifactKind =
    'agenda' | 'minutes' | 'transcript' | 'recording' | 'package' | 'substantive' | 'other';
export type MeetingCalendarAudience = 'network_members' | 'public';
export type MeetingStorageProvider = 'gdrive' | 'local';

export interface MeetingReminderSettings {
    enabled: boolean;
    days_before: number[];
    audience: 'group' | 'selected';
    channels: Array<'email' | 'in_app' | 'push'>;
}

export const defaultMeetingReminders = (): MeetingReminderSettings => ({
    enabled: false,
    days_before: [3, 1],
    audience: 'group',
    channels: ['email', 'in_app', 'push'],
});

export interface MeetingArtifact {
    id: number;
    meeting_id: number;
    group_id: number;
    kind: MeetingArtifactKind;
    title: string;
    provider: 'gdrive' | 'local' | 'external';
    origin?: string;
    file_id?: string;
    file_name?: string;
    mime_type?: string;
    url?: string;
    download_url?: string;
    is_image?: boolean;
    preview_status?: string;
    preview_profiles?: string[];
    preview_thumbnail_url?: string;
    preview_url?: string;
    size?: number;
    created_by?: number;
    created_at?: string;
    shared_with_calendar: boolean;
    sort_order: number;
}

export interface MeetingType {
    id: number;
    group_id: number;
    name: string;
    slug: string;
    color: string;
    description?: string;
    default_export_to_calendar: boolean;
    default_calendar_audience: MeetingCalendarAudience;
    default_calendar_category_id: number;
    default_share_zoom: boolean;
    default_shared_artifacts: string[];
    sort_order: number;
}

export interface MeetingTypeInput {
    name: string;
    slug: string;
    color: string;
    description: string;
    default_export_to_calendar: boolean;
    default_calendar_audience: MeetingCalendarAudience;
    default_calendar_category_id: number | string;
    default_share_zoom: boolean;
    default_shared_artifacts: string[];
    sort_order: number;
}

export interface MeetingParticipant {
    user_id: number;
    name: string;
    mention_name?: string;
    avatar_urls?: { thumb?: string; full?: string };
    role: string;
    status: string;
    invited_by?: number;
    created_at?: string | null;
}

/** Changes to a meeting or its documents say here whether the calendar entry could not follow. */
export type MeetingCalendarAnswer = { calendar_warning?: string | null };

export type MeetingPhase = 'upcoming' | 'now' | 'past';

export interface GroupMeeting {
    notification_audience?: 'group' | 'selected';
    reminders?: MeetingReminderSettings;
    id: number;
    group_id: number;
    type_id: number;
    type_name?: string;
    type_slug?: string;
    type_color?: string;
    title: string;
    description?: string;
    /** The description as the window shows it; `description` is what editing sends. */
    description_html?: string | null;
    announcement?: string;
    status?: 'scheduled' | 'polling' | string;
    start_at: string | null;
    timezone: string;
    duration_minutes: number;
    ends_at?: string | null;
    phase?: MeetingPhase;
    scheduling_poll_id?: number;
    scheduled_poll_option?: string;
    zoom_meeting_id?: string;
    zoom_join_url?: string;
    zoom_passcode?: string;
    zoom_created: boolean;
    storage_provider: MeetingStorageProvider;
    gdrive_parent_id?: string;
    gdrive_folder_id?: string;
    gdrive_folder_name?: string;
    gdrive_folder_url?: string;
    calendar_event_id?: number;
    calendar_category_id?: number;
    export_to_calendar: boolean;
    calendar_audience: MeetingCalendarAudience;
    share_zoom_with_calendar: boolean;
    notify_all: boolean;
    publish_activity: boolean;
    activity_id?: number;
    activity_republished?: boolean;
    activity_created?: boolean;
    email_notification_requested?: boolean;
    created_by?: number;
    created_at?: string;
    updated_at?: string;
    can_manage: boolean;
    artifacts?: MeetingArtifact[];
    calendar_warning?: string;
}

export interface MeetingListParams {
    scope?: 'all' | 'upcoming' | 'past';
    type_id?: number;
    per_page?: number;
    page?: number;
}

export interface MeetingPage {
    items: GroupMeeting[];
    has_more: boolean;
    page: number;
    per_page: number;
}

export interface PersonalMeetingParticipant {
    user_id: number;
    name: string;
    status: string;
}

export interface PersonalMeeting {
    id: number;
    /** Only the owner gets the invited people, and only when the meeting is read alone. */
    participants?: PersonalMeetingParticipant[];
    scope: 'personal';
    title: string;
    description: string;
    agenda: string;
    status: string;
    start_at: string;
    timezone: string;
    duration_minutes: number;
    zoom_join_url?: string;
    zoom_created: boolean;
    owner_user_id: number;
    can_manage: boolean;
    can_view: boolean;
    created_at?: string;
    updated_at?: string;
}

export interface MemberPlannedMeetingGroup {
    id: number;
    name: string;
    slug: string;
    avatar_url?: string | null;
}

export interface MemberPlannedMeeting {
    key: string;
    meeting_id: number;
    kind: 'group' | 'personal';
    title: string;
    status: 'scheduled' | 'polling';
    start_at: string | null;
    timezone: string;
    duration_minutes: number;
    access: 'group_member' | 'meeting_guest' | 'private_owner' | 'private_guest';
    can_manage: boolean;
    group?: MemberPlannedMeetingGroup | null;
    scheduling_poll_id?: number | null;
}

export interface MemberPlannedMeetingsResponse {
    items: MemberPlannedMeeting[];
    meta: {
        page?: number;
        per_page?: number;
        total?: number;
        total_pages?: number;
        has_more?: boolean;
    };
}

export interface MemberPlannedMeetingsParams {
    view?: 'planned';
    page?: number;
    per_page?: number;
}
export interface CreatePersonalMeetingInput {
    title: string;
    start_at: string;
    timezone: string;
    duration_minutes: number;
    description?: string;
    agenda?: string;
    zoom_join_url?: string;
    generate_zoom?: boolean;
    participant_user_ids?: number[];
    idempotency_key: string;
}

export interface MeetingPollInput {
    title?: string;
    description?: string;
    poll_options: string[];
    settings?: {
        timezone?: string;
        require_login?: boolean;
        allow_vote_editing?: boolean;
        duration_minutes?: number;
    };
}

export interface MeetingArtifactCreateInput {
    kind?: MeetingArtifactKind;
    title?: string;
    shared_with_calendar?: boolean;
    gdrive_file_id?: string;
    link_existing?: boolean;
    create_shortcut?: boolean;
    create_google_file?: boolean;
    google_type?: 'doc' | 'sheet';
    origin?: string;
    provider?: 'gdrive' | 'external';
    url?: string;
}

export interface MeetingArtifactUploadInput {
    kind?: MeetingArtifactKind;
    title?: string;
    shared_with_calendar?: boolean;
    provider?: MeetingStorageProvider;
    storage_provider?: MeetingStorageProvider;
}

export interface MeetingArtifactUpdateInput {
    title?: string;
    kind?: MeetingArtifactKind;
    shared_with_calendar?: boolean;
    sort_order?: number;
}

export interface MeetingWriteInput {
    reminders?: MeetingReminderSettings;
    title?: string;
    description?: string;
    announcement?: string;
    type_id?: number;
    start_at?: string;
    timezone?: string;
    duration_minutes?: number;
    storage_provider?: MeetingStorageProvider;
    gdrive_parent_id?: string;
    generate_zoom?: boolean;
    zoom_join_url?: string;
    zoom_passcode?: string;
    export_to_calendar?: boolean;
    calendar_audience?: MeetingCalendarAudience;
    share_zoom_with_calendar?: boolean;
    calendar_category_id?: number;
    notify_all?: boolean;
}

export interface CreateGroupMeetingInput extends MeetingWriteInput {
    notification_audience?: 'group' | 'selected';
    title: string;
    participant_user_ids?: number[];
    schedule_mode?: 'date' | 'poll';
    create_agenda?: boolean;
    publish_activity?: boolean;
    send_notifications?: boolean;
    send_email_notifications?: boolean;
    disable_email_notifications?: boolean;
    notification_subject?: string;
    poll?: MeetingPollInput;
    artifacts?: MeetingArtifactCreateInput[];
}

export interface UpdateGroupMeetingInput extends MeetingWriteInput {
    send_schedule_notification?: boolean;
    notification_subject?: string;
}

export interface RepublishGroupMeetingActivityInput {
    send_email_notifications?: boolean;
    notification_occurrence_key?: string;
    notification_subject?: string;
}

export interface MeetingCalendarPublishInput {
    calendar_audience?: MeetingCalendarAudience;
    share_zoom_with_calendar?: boolean;
    calendar_category_id?: number;
}

export interface MeetingDriveSearchResult {
    id: string;
    name: string;
    url?: string;
    mime?: string;
    thumbnail?: string;
    modified?: string;
    parents?: string[];
}

export interface MeetingDeleteResponse extends MeetingCalendarAnswer {
    success: boolean;
}

export const getGroupMeetings = (
    groupId: number,
    params: MeetingListParams = {},
): Promise<GroupMeeting[]> =>
    client
        .get<GroupMeeting[]>(`iarf/v1/groups/${groupId}/meetings`, { params })
        .then((res) => res.data);

export const getGroupMeetingsPage = async (
    groupId: number,
    params: MeetingListParams,
    signal?: AbortSignal,
): Promise<MeetingPage> => {
    const response = await client.get<GroupMeeting[]>(`iarf/v1/groups/${groupId}/meetings`, {
        params,
        signal,
    });
    const perPage = Math.max(1, Math.min(100, params.per_page ?? 25));
    const hasMore = response.headers['x-iarf-has-more'];
    return {
        items: response.data,
        // Older servers still return the same array; a full page needs one
        // further request to discover its end when the lookahead header is absent.
        has_more: hasMore === undefined ? response.data.length === perPage : hasMore === 'true',
        page: params.page ?? 1,
        per_page: perPage,
    };
};

export const getGroupMeeting = (groupId: number, meetingId: number): Promise<GroupMeeting> =>
    client
        .get<GroupMeeting>(`iarf/v1/groups/${groupId}/meetings/${meetingId}`)
        .then((res) => res.data);

export const getPersonalMeeting = (meetingId: number): Promise<PersonalMeeting> =>
    client
        .get<PersonalMeeting>(`iarf/v1/members/me/personal-meetings/${meetingId}`)
        .then((res) => res.data);

export type UpdatePersonalMeetingInput = Partial<{
    title: string;
    description: string;
    agenda: string;
    start_at: string;
    timezone: string;
    duration_minutes: number;
    zoom_join_url: string;
}>;

export const updatePersonalMeeting = (
    meetingId: number,
    data: UpdatePersonalMeetingInput,
): Promise<PersonalMeeting> =>
    client
        .patch<PersonalMeeting>(`iarf/v1/members/me/personal-meetings/${meetingId}`, data)
        .then((res) => res.data);

export const deletePersonalMeeting = (meetingId: number): Promise<void> =>
    client.delete(`iarf/v1/members/me/personal-meetings/${meetingId}`).then(() => undefined);

export const replacePersonalMeetingParticipants = (
    meetingId: number,
    userIds: number[],
): Promise<PersonalMeeting> =>
    client
        .put<PersonalMeeting>(`iarf/v1/members/me/personal-meetings/${meetingId}/participants`, {
            user_ids: userIds,
        })
        .then((res) => res.data);

export const getMemberPlannedMeetings = (
    params: MemberPlannedMeetingsParams = { view: 'planned', page: 1, per_page: 100 },
): Promise<MemberPlannedMeetingsResponse> =>
    client
        .get<MemberPlannedMeetingsResponse>('iarf/v1/members/me/meetings', { params })
        .then((res) => res.data);

export const createPersonalMeeting = (data: CreatePersonalMeetingInput): Promise<PersonalMeeting> =>
    client
        .post<PersonalMeeting>('iarf/v1/members/me/personal-meetings', data, {
            headers: { 'Idempotency-Key': data.idempotency_key },
        })
        .then((res) => res.data);

export const updateGroupMeeting = (
    groupId: number,
    meetingId: number,
    data: UpdateGroupMeetingInput,
): Promise<GroupMeeting & MeetingCalendarAnswer> =>
    client
        .put<GroupMeeting & MeetingCalendarAnswer>(
            `iarf/v1/groups/${groupId}/meetings/${meetingId}`,
            data,
        )
        .then((res) => res.data);

export const deleteGroupMeeting = (
    groupId: number,
    meetingId: number,
): Promise<MeetingDeleteResponse> =>
    client
        .delete<MeetingDeleteResponse>(`iarf/v1/groups/${groupId}/meetings/${meetingId}`)
        .then((res) => res.data);

export const getMeetingParticipants = (
    groupId: number,
    meetingId: number,
): Promise<MeetingParticipant[]> =>
    client
        .get<MeetingParticipant[]>(`iarf/v1/groups/${groupId}/meetings/${meetingId}/participants`)
        .then((res) => res.data);

export const getMeetingTypes = (groupId: number): Promise<MeetingType[]> =>
    client.get<MeetingType[]>(`iarf/v1/groups/${groupId}/meeting-types`).then((res) => res.data);

export const saveMeetingType = (
    groupId: number,
    data: MeetingTypeInput,
    typeId?: number,
): Promise<MeetingType> => {
    if (typeId)
        return client
            .put<MeetingType>(`iarf/v1/groups/${groupId}/meeting-types/${typeId}`, data)
            .then((res) => res.data);
    return client
        .post<MeetingType>(`iarf/v1/groups/${groupId}/meeting-types`, data)
        .then((res) => res.data);
};

export const deleteMeetingType = (
    groupId: number,
    typeId: number,
): Promise<MeetingDeleteResponse> =>
    client
        .delete<MeetingDeleteResponse>(`iarf/v1/groups/${groupId}/meeting-types/${typeId}`)
        .then((res) => res.data);

export const createMeetingArtifact = (
    groupId: number,
    meetingId: number,
    data: MeetingArtifactCreateInput,
): Promise<MeetingArtifact & MeetingCalendarAnswer> =>
    client
        .post<MeetingArtifact & MeetingCalendarAnswer>(
            `iarf/v1/groups/${groupId}/meetings/${meetingId}/artifacts`,
            data,
        )
        .then((res) => res.data);

export const uploadMeetingArtifact = (
    groupId: number,
    meetingId: number,
    file: File,
    data: MeetingArtifactUploadInput = {},
): Promise<MeetingArtifact & MeetingCalendarAnswer> => {
    const formData = new FormData();
    formData.append('file', file);
    Object.entries(data).forEach(([key, value]) => {
        if (value !== undefined && value !== null) formData.append(key, String(value));
    });
    return client
        .post<MeetingArtifact & MeetingCalendarAnswer>(
            `iarf/v1/groups/${groupId}/meetings/${meetingId}/artifacts/upload`,
            formData,
            {
                headers: { 'Content-Type': 'multipart/form-data' },
            },
        )
        .then((res) => res.data);
};

export const updateMeetingArtifact = (
    groupId: number,
    meetingId: number,
    artifactId: number,
    data: MeetingArtifactUpdateInput,
): Promise<MeetingArtifact & MeetingCalendarAnswer> =>
    client
        .put<MeetingArtifact & MeetingCalendarAnswer>(
            `iarf/v1/groups/${groupId}/meetings/${meetingId}/artifacts/${artifactId}`,
            data,
        )
        .then((res) => res.data);

export const deleteMeetingArtifact = (
    groupId: number,
    meetingId: number,
    artifactId: number,
): Promise<MeetingDeleteResponse> =>
    client
        .delete<MeetingDeleteResponse>(
            `iarf/v1/groups/${groupId}/meetings/${meetingId}/artifacts/${artifactId}`,
        )
        .then((res) => res.data);

export const publishMeetingToCalendar = (
    groupId: number,
    meetingId: number,
    data: MeetingCalendarPublishInput,
): Promise<GroupMeeting> =>
    client
        .post<GroupMeeting>(`iarf/v1/groups/${groupId}/meetings/${meetingId}/calendar`, data)
        .then((res) => res.data);

export const syncMeetingCalendar = (groupId: number, meetingId: number): Promise<GroupMeeting> =>
    client.put(`iarf/v1/groups/${groupId}/meetings/${meetingId}/calendar`).then((res) => res.data);

export const unpublishMeetingCalendar = (
    groupId: number,
    meetingId: number,
): Promise<GroupMeeting> =>
    client
        .delete(`iarf/v1/groups/${groupId}/meetings/${meetingId}/calendar`)
        .then((res) => res.data);

export function createMeetingRepublishNotificationOccurrenceKey(): string {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID();
    }
    if (typeof globalThis.crypto?.getRandomValues !== 'function') {
        throw new Error('Secure republish notification-key generation is unavailable.');
    }

    const bytes = new Uint8Array(16);
    globalThis.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export const republishGroupMeetingActivity = (
    groupId: number,
    meetingId: number,
    data: RepublishGroupMeetingActivityInput = {},
): Promise<GroupMeeting> =>
    client
        .post(`iarf/v1/groups/${groupId}/meetings/${meetingId}/activity`, data)
        .then((res) => res.data);

export const searchMeetingGDrive = (
    groupId: number,
    query: string,
): Promise<MeetingDriveSearchResult[]> =>
    client
        .get<MeetingDriveSearchResult[]>(`iarf/v1/groups/${groupId}/meetings-gdrive-search`, {
            params: { q: query },
        })
        .then((res) => res.data);

export async function downloadMeetingIcs(
    groupId: number | string,
    meetingId: number | string,
    suggestedFilename = 'meeting.ics',
): Promise<void> {
    const response = await client.get(`iarf/v1/groups/${groupId}/meetings/${meetingId}/ics`, {
        responseType: 'blob',
    });
    const blob =
        response.data instanceof Blob
            ? response.data
            : new Blob([response.data], { type: 'text/calendar;charset=utf-8' });
    const disposition = String(response.headers?.['content-disposition'] || '');
    const headerFilename = disposition.match(/filename\*?=(?:UTF-8'')?["']?([^"';\r\n]+)/i)?.[1];
    const filename = decodeURIComponent(headerFilename || suggestedFilename).replace(
        /[\\/:*?"<>|]+/g,
        '-',
    );
    const objectUrl = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = objectUrl;
    anchor.download = filename.endsWith('.ics') ? filename : `${filename}.ics`;
    anchor.hidden = true;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    URL.revokeObjectURL(objectUrl);
}
