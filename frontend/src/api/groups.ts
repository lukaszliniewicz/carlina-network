import client from './client';
import type { PeopleAnswer } from './people';
import type { Group, GroupPage, GroupPageStatus, GroupPageType, Theme } from '../types';

export interface GroupPageFormData {
    title: string;
    content: string;
    code_mode: boolean;
    parent_id: number;
    page_type: GroupPageType;
    custom_link: string;
    /** Optional explicit standard-page permalink segment. Blank means omit. */
    navigation_slug?: string;
    status: Exclude<GroupPageStatus, 'trash'>;
}

export interface CreateGroupInput {
    name: string;
    description: string;
    status: 'public' | 'private' | 'hidden';
}

export interface GroupPagePreview {
    render_mode?: 'sandboxed_html' | 'rendered';
    sandbox_document?: string;
    rendered?: string;
}

export interface GroupPageRevision {
    id: number;
    created_at: string;
    author_name?: string;
}

export interface GroupPageRevisionsResponse {
    revisions: GroupPageRevision[];
}

export interface GroupInvitation {
    id: number;
    group_id: number;
    group_name: string;
    group_avatar?: string;
    inviter_name: string;
    date_modified?: string;
    message?: { rendered: string };
}

export interface TopicInvitation {
    id: string;
    group_id: number;
    group_name: string;
    group_slug: string;
    group_avatar?: string;
    topic_title: string;
    root_id?: number;
    post_count: number;
    last_active?: string | null;
    granted_by: number;
    inviter_name: string;
    source_activity_id: number;
    updated_at?: string | null;
    message?: { rendered: string };
    access_mode: 'topic_guest';
}

export interface GroupDriveSearchResult {
    id: string;
    name: string;
    webViewLink?: string;
}

export type GroupStatus = 'public' | 'private' | 'hidden';

export interface GroupSummary {
    id: number;
    name: string;
    slug: string;
    status: GroupStatus;
    total_member_count: number;
    avatar?: string;
}

export interface GroupSettingsFeature {
    id: string;
    label: string;
    /** One line about what the feature adds, translated by the server. */
    description: string;
    value: boolean;
}

export interface GroupParentRelationship {
    id: number;
    status: 'active' | 'pending';
    is_primary: boolean;
    requested_by: number;
    approved_by: number;
    created_at: string;
    activated_at?: string | null;
    parent_group: GroupSummary;
}

export interface GroupIncomingParentRequest {
    id: number;
    status: 'pending';
    requested_by: number;
    created_at: string;
    child_group: GroupSummary;
}

export interface GroupHierarchyData {
    is_subgroup: boolean;
    parent_group: GroupSummary | null;
    parent_groups: GroupSummary[];
    parent_count: number;
    subgroups: GroupSummary[];
    subgroup_count: number;
    membership_counts?: {
        direct: number;
        inherited: number;
        total: number;
    };
    parent_relationships?: GroupParentRelationship[];
    incoming_parent_requests?: GroupIncomingParentRequest[];
}

export interface GroupSettings {
    id: number;
    name: string;
    description: string;
    slug: string;
    status: GroupStatus;
    features: GroupSettingsFeature[];
    gdrive_folders: Array<{ id: string; name: string }>;
    meeting_gdrive_parent: { id: string; name: string };
    meetings_intro: string;
    docs_enabled: boolean;
    task_settings: {
        feed_widget_enabled: boolean;
        preview_count: 3 | 5 | 8;
    } | null;
    hierarchy: GroupHierarchyData;
    iarf_settings: {
        forum_themes: Theme[];
    };
}

export interface GroupSettingsUpdate {
    name?: string;
    description?: string;
    status?: GroupStatus;
    features?: Record<string, boolean>;
    task_settings?: {
        feed_widget_enabled: boolean;
        preview_count: 3 | 5 | 8;
    };
    parent_group_id?: number;
    forum_themes?: Theme[];
    meetings_intro?: string;
    meeting_gdrive_parent?: { id: string; name: string };
}

export interface GroupSettingsUpdateResponse {
    success: boolean;
    hierarchy: GroupHierarchyData;
    /** Answered only by a save that carries the discussion themes. */
    forum_posts_moved?: number;
    forum_themes?: Theme[];
}

export interface GroupParentOption extends GroupSummary {
    relationship_status?: 'active' | 'pending' | null;
}

export interface GroupMembershipRequest {
    id: number;
    user_id: number;
    user_name?: string;
    user_avatar?: { full?: string; thumb?: string };
    date_modified?: string;
    message?: { raw?: string; rendered?: string };
}

export const getGroupSettings = (id: number): Promise<GroupSettings> =>
    client.get<GroupSettings>(`iarf/v1/groups/${id}/settings`).then((res) => res.data);

export const getGroupParentOptions = (id: number): Promise<GroupParentOption[]> =>
    client.get<GroupParentOption[]>(`iarf/v1/groups/${id}/parent-options`).then((res) => res.data);

export const getCreateGroupParentOptions = (): Promise<GroupParentOption[]> =>
    client.get<GroupParentOption[]>('iarf/v1/groups/parent-options').then((res) => res.data);

export const requestGroupParent = (id: number, parentId: number): Promise<GroupHierarchyData> =>
    client
        .post<GroupHierarchyData>(`iarf/v1/groups/${id}/parents`, { parent_id: parentId })
        .then((res) => res.data);

export const approveGroupParent = (id: number, parentId: number): Promise<GroupHierarchyData> =>
    client
        .post<GroupHierarchyData>(`iarf/v1/groups/${id}/parents/${parentId}/approve`)
        .then((res) => res.data);

export const removeGroupParent = (id: number, parentId: number): Promise<GroupHierarchyData> =>
    client
        .delete<GroupHierarchyData>(`iarf/v1/groups/${id}/parents/${parentId}`)
        .then((res) => res.data);

export const rejectGroupParent = (id: number, parentId: number): Promise<GroupHierarchyData> =>
    client
        .post<GroupHierarchyData>(`iarf/v1/groups/${id}/parents/${parentId}/reject`)
        .then((res) => res.data);

/** The groups somebody can take the members of: their own, and every group for a site administrator. */
export const getGroupsWithReadableMembers = (signal?: AbortSignal): Promise<Group[]> => {
    const { user_id, is_site_admin } = window.IARF_Settings || {};
    return client
        .get<Group[]>('buddypress/v1/groups', {
            params: {
                per_page: 100,
                type: 'alphabetical',
                ...(is_site_admin
                    ? { show_hidden: true }
                    : { user_id, status: 'public,private,hidden' }),
            },
            signal,
        })
        .then((res) => res.data);
};

interface GroupMemberSummary {
    id: number;
    name: string;
    mention_name?: string;
    avatar_urls?: { thumb?: string; full?: string };
}

/** A large page of a group's members, whatever their role. */
export const getGroupMembersPage = (
    groupId: number,
    page: number,
    signal?: AbortSignal,
): Promise<{ data: GroupMemberSummary[]; totalPages: number }> =>
    client
        .get<GroupMemberSummary[]>(`buddypress/v1/groups/${groupId}/members`, {
            params: { page, per_page: 100, roles: ['admin', 'mod', 'member'] },
            signal,
        })
        .then((res) => ({
            data: res.data,
            totalPages: Number(res.headers['x-wp-totalpages']) || 0,
        }));

export const createGroup = (data: CreateGroupInput): Promise<Group> =>
    client.post<Group>('buddypress/v1/groups', data).then((res) => res.data);

export const updateGroupSettings = (
    id: number,
    data: GroupSettingsUpdate,
): Promise<GroupSettingsUpdateResponse> =>
    client
        .post<GroupSettingsUpdateResponse>(`iarf/v1/groups/${id}/settings`, data)
        .then((res) => res.data);

export const searchGroupDriveFolders = (
    id: number,
    query: string,
): Promise<GroupDriveSearchResult[]> =>
    client
        .get<GroupDriveSearchResult[]>(`iarf/v1/groups/${id}/gdrive/search`, {
            params: { q: query },
        })
        .then((res) => res.data);

export const getGroupPages = (id: number): Promise<GroupPage[]> =>
    client.get<GroupPage[]>(`iarf/v1/groups/${id}/pages`).then((res) => res.data);

export const getGroupPagesForManagement = (id: number): Promise<GroupPage[]> =>
    client.get<GroupPage[]>(`iarf/v1/groups/${id}/pages/manage`).then((res) => res.data);

const withOptionalNavigationSlug = <T extends GroupPageFormData>(data: T): T => {
    const navigationSlug = data.navigation_slug?.trim();
    if (navigationSlug) return { ...data, navigation_slug: navigationSlug };
    const { navigation_slug: _navigationSlug, ...withoutNavigationSlug } = data;
    return withoutNavigationSlug as T;
};

export const createGroupPage = (id: number, data: GroupPageFormData): Promise<GroupPage> =>
    client
        .post<GroupPage>(`iarf/v1/groups/${id}/pages`, withOptionalNavigationSlug(data))
        .then((res) => res.data);

export const previewGroupPage = (id: number, data: GroupPageFormData): Promise<GroupPagePreview> =>
    client
        .post<GroupPagePreview>(
            `iarf/v1/groups/${id}/pages/preview`,
            withOptionalNavigationSlug(data),
        )
        .then((res) => res.data);

export const updateGroupPage = (
    pageId: number,
    data: GroupPageFormData & { expected_revision: string | number },
): Promise<GroupPage> =>
    client
        .post<GroupPage>(`iarf/v1/group-pages/${pageId}`, withOptionalNavigationSlug(data))
        .then((res) => res.data);

export const deleteGroupPage = (pageId: number, expectedRevision: string | number) =>
    client
        .delete(`iarf/v1/group-pages/${pageId}`, {
            params: { expected_revision: expectedRevision },
        })
        .then((res) => res.data);

export const restoreGroupPage = (pageId: number, expectedRevision: string | number) =>
    client
        .post(`iarf/v1/group-pages/${pageId}/restore`, {
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

export const getGroupPageRevisions = (pageId: number): Promise<GroupPageRevisionsResponse> =>
    client
        .get<GroupPageRevisionsResponse>(`iarf/v1/group-pages/${pageId}/revisions`)
        .then((res) => res.data);

export const restoreGroupPageRevision = (
    pageId: number,
    revisionId: number,
    expectedRevision: string | number,
) =>
    client
        .post(`iarf/v1/group-pages/${pageId}/revisions/${revisionId}/restore`, {
            expected_revision: expectedRevision,
        })
        .then((res) => res.data);

/** Invites up to 100 people in one request. Each is answered on their own. */
export const inviteUsersToGroup = (groupId: number, userIds: number[]): Promise<PeopleAnswer> =>
    client
        .post<PeopleAnswer>(`iarf/v1/groups/${groupId}/invites/bulk`, { user_ids: userIds })
        .then((res) => res.data);

/** Adds up to 100 people directly in one request. Each is answered on their own. */
export const addUsersToGroup = (groupId: number, userIds: number[]): Promise<PeopleAnswer> =>
    client
        .post<PeopleAnswer>(`iarf/v1/groups/${groupId}/add-members`, { user_ids: userIds })
        .then((res) => res.data);

export const getGroupInvites = (): Promise<GroupInvitation[]> =>
    client.get<GroupInvitation[]>('iarf/v1/members/me/group-invites').then((res) => res.data);

export const getTopicInvitations = (): Promise<TopicInvitation[]> =>
    client.get<TopicInvitation[]>('iarf/v1/members/me/topic-invitations').then((res) => res.data);

export const acceptGroupInvite = (groupId: number): Promise<{ success?: boolean }> =>
    client
        .post<{ success?: boolean }>(`iarf/v1/groups/invites/${groupId}/accept`)
        .then((res) => res.data);

export const rejectGroupInvite = (groupId: number): Promise<{ success?: boolean }> =>
    client
        .post<{ success?: boolean }>(`iarf/v1/groups/invites/${groupId}/reject`)
        .then((res) => res.data);

/** Every membership request of a group, a page of 100 at a time: without a page size the server sends ten. */
export const getGroupRequests = async (groupId: number): Promise<GroupMembershipRequest[]> => {
    const requests: GroupMembershipRequest[] = [];
    for (let page = 1; ; page += 1) {
        const res = await client.get<GroupMembershipRequest[]>(
            'buddypress/v1/groups/membership-requests',
            {
                params: { group_id: groupId, per_page: 100, page },
            },
        );
        requests.push(...res.data);
        const totalPages = Number(res.headers['x-wp-totalpages']) || 1;
        if (page >= totalPages || res.data.length === 0) return requests;
    }
};

export const createGroupRequest = (groupId: number, userId: number): Promise<unknown> =>
    client
        .post<unknown>('buddypress/v1/groups/membership-requests', {
            group_id: groupId,
            user_id: userId,
        })
        .then((res) => res.data);

export const joinGroup = (groupId: number, userId: number): Promise<unknown> =>
    client
        .post<unknown>(`buddypress/v1/groups/${groupId}/members`, { user_id: userId })
        .then((res) => res.data);

export const leaveGroup = (groupId: number, userId: number): Promise<unknown> =>
    client
        .delete<unknown>(`buddypress/v1/groups/${groupId}/members/${userId}`)
        .then((res) => res.data);

export const approveGroupRequest = (requestId: number): Promise<unknown> =>
    client
        .put<unknown>(`buddypress/v1/groups/membership-requests/${requestId}`)
        .then((res) => res.data);

export const rejectGroupRequest = (requestId: number): Promise<unknown> =>
    client
        .delete<unknown>(`buddypress/v1/groups/membership-requests/${requestId}`)
        .then((res) => res.data);

export const removeGroupMember = (groupId: number, userId: number) =>
    client.delete(`iarf/v1/groups/${groupId}/members/${userId}`).then((res) => res.data);

export const promoteGroupMember = (groupId: number, userId: number, role: string) =>
    client
        .post(`iarf/v1/groups/${groupId}/members/${userId}/promote`, { role })
        .then((res) => res.data);

export const uploadGroupAvatar = async (id: number, file: File): Promise<unknown> => {
    const { convertHeicToJpeg } = await import('@/shared/utils/heic');
    const uploadFile = await convertHeicToJpeg(file);
    const formData = new FormData();
    formData.append('file', uploadFile);
    formData.append('action', 'bp_avatar_upload');
    return client
        .post<unknown>(`buddypress/v1/groups/${id}/avatar`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((res) => res.data);
};
