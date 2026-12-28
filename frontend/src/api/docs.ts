import client from './client';

/** Who may open a group's files: anyone with the link, or the group's members with a Google account. */
export type DocsOpenTo = 'anyone' | 'members';

/** Who may change the items in a folder: administrators, the members who uploaded them, or all members. */
export type DocsChangePolicy = 'admins' | 'members_own' | 'all_members';

export interface DocItem {
    id: string;
    name: string;
    type: 'file' | 'folder';
    mimeType?: string;
    size?: number;
    modifiedTime?: string;
    iconLink?: string;
    webViewLink?: string;
    thumbnailLink?: string;
    /** What this person may do with the entry, as the server decided it. */
    can_change?: boolean;
    can_share?: boolean;
    can_unshare?: boolean;
    /** Folders only: the group's own choice for the folder, and the choice that applies to it. */
    change_policy?: DocsChangePolicy | null;
    change_effective?: DocsChangePolicy;
}

export interface DocLocation {
    id: string | null;
    name: string;
    change_policy?: DocsChangePolicy | null;
    change_effective?: DocsChangePolicy;
}

/** A member Google did not give access to, by name, for the group's managers. An empty name is Drive as a whole. */
export interface DocSharingProblem {
    user_id: number;
    name: string;
    reason: string;
}

export interface GroupDocsResponse {
    files: DocItem[];
    current?: DocLocation | null;
    ancestry?: Array<DocLocation & { id: string }>;
    open_to?: DocsOpenTo;
    /** The group's own choice, or '' where it follows the site. */
    open_to_group?: DocsOpenTo | '';
    /** The site's setting, which a group that follows the site takes. */
    site_open_to?: DocsOpenTo;
    can_administer?: boolean;
    sharing_problems?: DocSharingProblem[];
}

export type GroupDocsResult = DocItem[] | GroupDocsResponse;
export type GoogleFileType = 'doc' | 'sheet' | 'slide';

export interface GroupDocDeleteResponse {
    deleted?: boolean;
    id?: string;
}

export interface GroupDocShareResponse {
    webViewLink?: string;
}

export const getGroupDocs = (
    groupId: number,
    folderId: string | null = null,
): Promise<GroupDocsResult> =>
    client
        .get<GroupDocsResult>(`iarf/v1/groups/${groupId}/docs`, { params: { folder_id: folderId } })
        .then((res) => res.data);

export const createGroupFolder = (
    groupId: number,
    name: string,
    parentId: string | null,
): Promise<DocItem> =>
    client
        .post<DocItem>(`iarf/v1/groups/${groupId}/docs/folder`, { name, parent_id: parentId })
        .then((res) => res.data);

export const createGroupGoogleFile = (
    groupId: number,
    name: string,
    type: GoogleFileType,
    parentId: string | null,
): Promise<DocItem> =>
    client
        .post<DocItem>(`iarf/v1/groups/${groupId}/docs/create-file`, {
            name,
            type,
            parent_id: parentId,
        })
        .then((res) => res.data);

/** A file the server did not store, with the code of its reason. */
export interface GroupDocUploadFailure {
    name: string;
    code: string;
}

/** The answer for one file sent: what was stored, and what was not. */
export interface GroupDocUploadAnswer {
    uploaded: DocItem[];
    failed: GroupDocUploadFailure[];
}

export const uploadGroupDoc = (
    groupId: number,
    file: File,
    parentId: string | null,
): Promise<GroupDocUploadAnswer> => {
    const formData = new FormData();
    formData.append('file', file);
    if (parentId) formData.append('parent_id', parentId);
    return client
        .post<GroupDocUploadAnswer>(`iarf/v1/groups/${groupId}/docs/upload`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((res) => res.data);
};

export const deleteGroupDoc = (groupId: number, fileId: string): Promise<GroupDocDeleteResponse> =>
    client
        .delete<GroupDocDeleteResponse>(`iarf/v1/groups/${groupId}/docs/${fileId}`)
        .then((res) => res.data);

export const renameGroupDoc = (groupId: number, fileId: string, name: string): Promise<DocItem> =>
    client
        .post<DocItem>(`iarf/v1/groups/${groupId}/docs/${fileId}/rename`, { name })
        .then((res) => res.data);

export const moveGroupDoc = (
    groupId: number,
    fileId: string,
    newParentId: string | null,
): Promise<DocItem> =>
    client
        .post<DocItem>(`iarf/v1/groups/${groupId}/docs/${fileId}/move`, {
            new_parent_id: newParentId,
        })
        .then((res) => res.data);

export const shareGroupDoc = (groupId: number, fileId: string): Promise<GroupDocShareResponse> =>
    client
        .post<GroupDocShareResponse>(`iarf/v1/groups/${groupId}/docs/${fileId}/share`)
        .then((res) => res.data);

export const unshareGroupDoc = (groupId: number, fileId: string): Promise<{ success?: boolean }> =>
    client
        .delete<{ success?: boolean }>(`iarf/v1/groups/${groupId}/docs/${fileId}/share`)
        .then((res) => res.data);

/** Asks Google again for one member whose grant or removal it refused. */
export const retryGroupDocsSharing = (
    groupId: number,
    userId: number,
): Promise<{ retried?: boolean }> =>
    client
        .post<{ retried?: boolean }>(`iarf/v1/groups/${groupId}/docs/sharing/retry`, {
            user_id: userId,
        })
        .then((res) => res.data);

/** A blank value makes the group follow the site again. */
export const setGroupDocsAccess = (
    groupId: number,
    openTo: DocsOpenTo | '',
): Promise<{ open_to?: DocsOpenTo }> =>
    client
        .post<{ open_to?: DocsOpenTo }>(`iarf/v1/groups/${groupId}/docs/access`, {
            open_to: openTo,
        })
        .then((res) => res.data);

export const setGroupDocsChangePolicy = (
    groupId: number,
    folderId: string,
    policy: DocsChangePolicy | 'inherit',
): Promise<{ change_policy?: DocsChangePolicy | null }> =>
    client
        .post<{ change_policy?: DocsChangePolicy | null }>(
            `iarf/v1/groups/${groupId}/docs/${folderId}/change-policy`,
            { policy },
        )
        .then((res) => res.data);
