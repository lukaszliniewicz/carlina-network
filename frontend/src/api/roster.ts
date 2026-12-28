import client from './client';

/** The token a guest's share link carries, and the one a proposal's own edit link carries. */
export const ROSTER_TOKEN_HEADER = 'X-IARF-Roster-Token';
export const ROSTER_ITEM_TOKEN_HEADER = 'X-IARF-Roster-Item-Token';

export type RosterContainerType = 'schedule' | 'duty_roster' | 'roster';
export type RosterPeriodType = 'daily' | 'weekly' | 'monthly';
export type RosterItemStatus = 'Planned' | 'Needs Speaker' | 'Confirmed' | 'Cancelled';
export type RosterItemType = 'single' | 'parent' | 'session' | 'course';
export type RosterView = 'upcoming' | 'past';

export interface RosterContainer {
    id: number;
    group_id: number;
    enabled?: boolean;
    container_type: RosterContainerType;
    period_type?: RosterPeriodType | null;
    name: string;
    item_name_singular: string;
    item_name_plural: string;
    name_field_label: string;
    role_fields: string[];
    guest_role_map?: string | null;
    one_per_weekend: boolean;
    enable_courses: boolean;
    notify_on_submission: boolean;
    guest_start_date?: string | null;
    guest_end_date?: string | null;
    contact_email?: string | null;
    reminder_hours_before?: number;
    share_token?: string | null;
    share_url?: string | null;
    can_manage?: boolean;
    description?: string;
    /** The group's name, where the server gives it to a share link. */
    group_name?: string | null;
}

export interface RosterParticipant {
    id?: number | string;
    name?: string;
    email?: string;
}

export type RosterParticipants = Record<string, RosterParticipant>;

export interface RosterItem {
    id: number;
    roster_id?: number;
    course_id?: number | null;
    course_name?: string;
    parent_id?: number | null;
    name: string;
    date?: string | null;
    date_local?: string | null;
    end_date?: string | null;
    end_date_local?: string | null;
    timezone?: string;
    zoom_link?: string;
    manager_id?: number;
    participants?: RosterParticipants;
    status?: RosterItemStatus;
    notes?: string;
    item_type?: RosterItemType;
    sessions?: RosterItem[];
    course_items?: RosterItem[];
    can_edit?: boolean;
    can_delete?: boolean;
}

export interface RosterContainerInput {
    name: string;
    container_type: RosterContainerType;
    period_type: RosterPeriodType | null;
    item_name_singular: string;
    item_name_plural: string;
    name_field_label: string;
    role_fields: string[];
    guest_role_map: string;
    guest_start_date: string | null;
    guest_end_date: string | null;
    one_per_weekend: boolean;
    enable_courses: boolean;
    notify_on_submission: boolean;
    enable_sharing: boolean;
    regenerate_token: boolean;
    contact_email: string;
    reminder_hours_before: number;
}

export interface GenerateRosterBlocksInput {
    /** ISO local calendar date, interpreted only with timezone below. */
    start_date: string;
    count: number;
    period_type: RosterPeriodType;
    /** Required IANA zone; duty periods are stored as explicit UTC boundaries. */
    timezone: string;
    idempotency_key?: string;
}

export interface RosterSessionInput {
    id?: number;
    /** Left out of a known session, the name or the time (with its zone) stays as stored. */
    name?: string;
    date?: string;
}

export interface RosterCourseItemInput {
    /** A known lesson keeps its columns; a lesson missing from the list is removed. */
    id?: number;
    name?: string;
    date?: string;
    sessions?: RosterSessionInput[];
}

export interface RosterItemInput {
    roster_id: number;
    name: string;
    timezone: string;
    zoom_link: string;
    notes: string;
    status: RosterItemStatus;
    /** Left out while unknown: the server then records the signed-in member. */
    manager_id?: number;
    participants: RosterParticipants;
    date?: string;
    end_date?: string;
    is_course?: boolean;
    items?: RosterCourseItemInput[];
    /** The lessons and sessions `items` was made from: the server answers 409 when others are stored. */
    known_ids?: number[];
    has_sessions?: boolean;
    sessions?: RosterSessionInput[];
    is_recurring?: boolean;
    recurrence_type?: string;
    recurrence_occurrences?: number;
}

export interface RosterMetadata {
    roster_id: number;
    group_id: number;
    description: string;
    /** Whether the current person may generate the roster's periods, as the server decides. */
    can_manage?: boolean;
}

export interface RosterRequestOptions {
    daysOfWeek?: number[];
    /** A guest's share token, sent instead of a signed-in session. */
    token?: string;
}

export interface DeleteResponse {
    deleted: boolean;
}

export interface RosterActionResponse {
    message?: string;
    roster_id?: number;
    created?: RosterPeriodBoundary[];
    existing?: RosterPeriodBoundary[];
    replayed?: boolean;
    timezone_contract?: string;
}

export interface RosterPeriodBoundary {
    id: number;
    local_start_date: string;
    local_end_date: string;
    start_local: string;
    end_local: string;
    start_utc: string;
    end_utc: string;
    timezone: string;
    period_type: RosterPeriodType;
}

export const getGroupContainers = (groupId: number): Promise<RosterContainer[]> =>
    client
        .get<RosterContainer[]>(`iarf-cal/v1/groups/${groupId}/containers`)
        .then((res) => res.data);

export const createGroupContainer = (
    groupId: number,
    data: RosterContainerInput,
): Promise<RosterContainer> =>
    client
        .post<RosterContainer>(`iarf-cal/v1/groups/${groupId}/containers`, data)
        .then((res) => res.data);

export const updateContainer = (id: number, data: RosterContainerInput): Promise<RosterContainer> =>
    client.post<RosterContainer>(`iarf-cal/v1/containers/${id}`, data).then((res) => res.data);

export const getRosterMetadata = (groupId: number, rosterId: number): Promise<RosterMetadata> =>
    client
        .get<RosterMetadata>(`iarf/v1/groups/${groupId}/rosters/${rosterId}/metadata`)
        .then((res) => res.data);

export const updateRosterMetadata = (
    groupId: number,
    rosterId: number,
    description: string,
): Promise<RosterMetadata> =>
    client
        .post<RosterMetadata>(`iarf/v1/groups/${groupId}/rosters/${rosterId}/metadata`, {
            description,
        })
        .then((res) => res.data);

export const deleteContainer = (id: number): Promise<DeleteResponse> =>
    client.delete<DeleteResponse>(`iarf-cal/v1/containers/${id}`).then((res) => res.data);

export const generateRosterBlocks = (
    id: number,
    data: GenerateRosterBlocksInput,
): Promise<RosterActionResponse> =>
    client
        .post<RosterActionResponse>(`iarf-cal/v1/rosters/${id}/generate`, data)
        .then((res) => res.data);

export const getRosterItems = (
    rosterId: number,
    view: RosterView = 'upcoming',
    options?: RosterRequestOptions,
): Promise<RosterItem[]> => {
    const params: Record<string, string> = { view };
    if (options?.daysOfWeek?.length) params.days_of_week = options.daysOfWeek.join(',');
    return client
        .get<RosterItem[]>(`iarf-cal/v1/rosters/${rosterId}/items`, {
            params,
            headers: options?.token ? { [ROSTER_TOKEN_HEADER]: options.token } : undefined,
        })
        .then((res) => res.data);
};

/** One item in full: a course with all its lessons, past ones included. */
export const getRosterItem = (id: number): Promise<RosterItem> =>
    client.get<RosterItem>(`iarf-cal/v1/rosters/items/${id}`).then((res) => res.data);

export const createRosterItem = (data: RosterItemInput): Promise<RosterItem> =>
    client.post<RosterItem>(`iarf-cal/v1/rosters/items`, data).then((res) => res.data);

export const updateRosterItem = (id: number, data: RosterItemInput): Promise<RosterItem> =>
    client.post<RosterItem>(`iarf-cal/v1/rosters/items/${id}`, data).then((res) => res.data);

export const deleteRosterItem = (id: number): Promise<DeleteResponse> =>
    client.delete<DeleteResponse>(`iarf-cal/v1/rosters/items/${id}`).then((res) => res.data);

/** `join` and `leave` are idempotent: sending one twice changes nothing. */
export type RosterVolunteerAction = 'join' | 'leave';

export const volunteerForRosterItem = (
    id: number,
    action: RosterVolunteerAction,
): Promise<RosterItem> =>
    client
        .post<RosterItem>(`iarf-cal/v1/rosters/items/${id}/volunteer`, { action })
        .then((res) => res.data);

/** What a guest may read and change: the share token, and the edit token of one proposal. */
export interface GuestItemAccess {
    token: string;
    itemToken: string;
}

/** A proposal from a guest: the title, time and time zone the guest chose, and the guest's own name. */
export interface RosterGuestItemInput {
    roster_id: number;
    name: string;
    date: string;
    timezone: string;
    zoom_link: string;
    /** Sent only with a new proposal: the server refuses notes on a change. */
    notes?: string;
    participants: RosterParticipants;
    guest_email?: string;
}

export interface RosterContactInput {
    name: string;
    email: string;
    message: string;
}

export const getRosterByShareToken = (token: string): Promise<RosterContainer> =>
    client
        .get<RosterContainer>(`iarf-cal/v1/rosters/token/${encodeURIComponent(token)}`, {
            headers: { [ROSTER_TOKEN_HEADER]: token },
        })
        .then((res) => res.data);

export const createGuestRosterItem = (
    token: string,
    data: RosterGuestItemInput,
): Promise<RosterItem> =>
    client
        .post<RosterItem>('iarf-cal/v1/rosters/items', data, {
            headers: { [ROSTER_TOKEN_HEADER]: token },
        })
        .then((res) => res.data);

const guestItemHeaders = (access: GuestItemAccess) => ({
    [ROSTER_TOKEN_HEADER]: access.token,
    [ROSTER_ITEM_TOKEN_HEADER]: access.itemToken,
});

export const getGuestRosterItem = (itemId: number, access: GuestItemAccess): Promise<RosterItem> =>
    client
        .get<RosterItem>(`iarf-cal/v1/rosters/items/${itemId}`, {
            headers: guestItemHeaders(access),
        })
        .then((res) => res.data);

export const updateGuestRosterItem = (
    itemId: number,
    access: GuestItemAccess,
    data: RosterGuestItemInput,
): Promise<RosterItem> =>
    client
        .put<RosterItem>(`iarf-cal/v1/rosters/items/${itemId}`, data, {
            headers: guestItemHeaders(access),
        })
        .then((res) => res.data);

export const sendRosterContactMessage = (
    rosterId: number,
    token: string,
    data: RosterContactInput,
): Promise<unknown> =>
    client
        .post(`iarf-cal/v1/rosters/${rosterId}/contact`, data, {
            headers: { [ROSTER_TOKEN_HEADER]: token },
        })
        .then((res) => res.data);
