import client, { silentRequestConfig } from './client';
import type { CreateGroupMeetingInput, MeetingArtifactKind } from './meetings';

export type MeetingNotificationAudience = 'group' | 'selected';
export type MeetingDraftPayload = Omit<
    CreateGroupMeetingInput,
    'title' | 'schedule_mode' | 'start_at' | 'poll'
> & {
    poll?: {
        title?: string;
        description?: string;
        poll_options: Array<string | { value?: string; label?: string; start_at?: string }>;
        settings?: {
            timezone?: string;
            require_login?: boolean;
            allow_vote_editing?: boolean;
            duration_minutes?: number;
        };
    };
    title: string;
    schedule_mode: 'undecided' | 'date' | 'poll';
    start_at: string | null;
    timezone: string;
    participant_user_ids: number[];
    notification_audience: MeetingNotificationAudience;
    /** Further dates for the same meeting. Null takes them away; most drafts have no such field. */
    repeat?: {
        rhythm: 'weekly' | 'fortnightly' | 'four_weeks' | 'monthly';
        also_at: string[];
    } | null;
};
export interface MeetingDraftResource {
    id: number;
    draft_id: number;
    group_id: number;
    revision: number;
    state: 'draft' | 'publishing' | 'published';
    payload: MeetingDraftPayload;
    publication_operation_id: number | null;
    published_meeting_id: number | null;
    updated_at: string;
    updated_by: number;
}
export interface MeetingDraftDocument {
    id: string;
    name: string;
    webViewLink: string;
    kind: MeetingArtifactKind;
}
export interface MeetingDraftDocumentResult {
    document: MeetingDraftDocument;
    draft: MeetingDraftResource;
}
export interface CreateMeetingDraftDocumentInput {
    expected_revision: number;
    title: string;
    kind: MeetingArtifactKind;
    idempotency_key: string;
}
export type MeetingDraftSummary = Omit<MeetingDraftResource, 'payload'> & {
    title: string;
    schedule_mode: MeetingDraftPayload['schedule_mode'];
    start_at: string | null;
    timezone?: string;
    /** Its publication stopped and waits for somebody. */
    stopped?: boolean;
};
export interface MeetingDraftPage {
    items: MeetingDraftSummary[];
    has_more: boolean;
    page: number;
    per_page: number;
}
export interface MeetingPublicationPreview {
    ready: boolean;
    errors: Array<{ path?: string; field?: string; code: string; message: string }>;
    /** The problems that stop publishing, each with the path of its field in the draft. */
    blockers?: Array<{ code: string; field: string; message: string }>;
    warnings: Array<string | { message: string }>;
    effects: Record<string, unknown>;
    effective_payload: MeetingDraftPayload;
    preview_hash: string;
}
export interface MeetingPublicationReceipt {
    draft_id: number;
    revision: number;
    operation_id: number;
    state: 'draft' | 'queued' | 'running' | 'needs_attention' | 'completed' | 'abandoned';
    meeting_id: number | null;
    recommended_action?: string;
    errors?: Array<string | { message: string }>;
    warnings?: Array<string | { code?: string; message: string }>;
    status_url?: string;
    steps?: Array<{ key: string; state: 'done' | 'started' | 'waiting' }>;
    can_resolve?: boolean;
    /** How many further meetings the publication started. */
    repeats?: number;
}
const base = (groupId: number) => `iarf/v1/groups/${groupId}/meeting-drafts`;
const path = (groupId: number, draftId: number) => `${base(groupId)}/${draftId}`;
const privateRead = (signal?: AbortSignal) => ({
    ...silentRequestConfig(),
    signal,
    headers: { 'Cache-Control': 'no-store', 'X-IARF-Silent': '1' },
});
export const listMeetingDrafts = (groupId: number, page = 1, signal?: AbortSignal) =>
    client
        .get<MeetingDraftPage>(base(groupId), {
            ...privateRead(signal),
            params: { page, per_page: 25 },
        })
        .then((r) => r.data);
export const getMeetingDraft = (groupId: number, draftId: number, signal?: AbortSignal) =>
    client
        .get<MeetingDraftResource>(path(groupId, draftId), privateRead(signal))
        .then((r) => r.data);
export const createMeetingDraft = (groupId: number, payload: MeetingDraftPayload, key: string) =>
    client
        .post<MeetingDraftResource>(
            base(groupId),
            { ...payload, idempotency_key: key },
            { headers: { 'Idempotency-Key': key } },
        )
        .then((r) => r.data);
export const saveMeetingDraft = (
    groupId: number,
    draftId: number,
    revision: number,
    payload: MeetingDraftPayload,
) =>
    client
        .patch<MeetingDraftResource>(path(groupId, draftId), {
            ...payload,
            expected_revision: revision,
        })
        .then((r) => r.data);
export const deleteMeetingDraft = (groupId: number, draftId: number, revision: number) =>
    client
        .delete(path(groupId, draftId), { data: { expected_revision: revision } })
        .then((r) => r.data);
export const createMeetingDraftDocument = (
    groupId: number,
    draftId: number,
    payload: CreateMeetingDraftDocumentInput,
) =>
    client
        .post<MeetingDraftDocumentResult>(`${path(groupId, draftId)}/documents`, payload, {
            headers: { 'Idempotency-Key': payload.idempotency_key },
        })
        .then((r) => r.data);
export const previewMeetingDraft = (groupId: number, draftId: number, revision: number) =>
    client
        .post<MeetingPublicationPreview>(`${path(groupId, draftId)}/publication-preview`, {
            expected_revision: revision,
        })
        .then((r) => r.data);
export const publishMeetingDraft = (
    groupId: number,
    draftId: number,
    revision: number,
    hash: string,
    key: string,
) =>
    client
        .post<MeetingPublicationReceipt>(
            `${path(groupId, draftId)}/publish`,
            { expected_revision: revision, preview_hash: hash, idempotency_key: key },
            { ...silentRequestConfig(), headers: { 'Idempotency-Key': key } },
        )
        .then((r) => r.data);
export const getMeetingDraftPublication = (
    groupId: number,
    draftId: number,
    signal?: AbortSignal,
) =>
    client
        .get<MeetingPublicationReceipt>(
            `${path(groupId, draftId)}/publication`,
            privateRead(signal),
        )
        .then((r) => r.data);
export const retryMeetingDraftPublication = (groupId: number, draftId: number) =>
    client
        .post<MeetingPublicationReceipt>(`${path(groupId, draftId)}/publication/retry`, {})
        .then((r) => r.data);
export const resolveMeetingDraftPublication = (
    groupId: number,
    draftId: number,
    action: 'resume' | 'abandon',
) =>
    client
        .post<MeetingPublicationReceipt>(`${path(groupId, draftId)}/publication/resolve`, {
            action,
        })
        .then((r) => r.data);
