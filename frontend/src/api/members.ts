import client from './client';
import type { User } from '../types';
import type { FieldConstraints, ValueKind } from '@/features/directory/fields/schema';
import type { CoverPosition } from '@/shared/media/coverPosition';
import type { IconName } from '@/shared/components/Icon';

export interface MemberProfileCatalogueTokens {
    catalogue_revision: string;
    native_signature: string;
}

export type ProfileValueKind = Exclude<ValueKind, 'boolean' | 'email' | 'password'>;

export type XProfileFieldValue = string | string[] | number | null;

export interface XProfileFieldOption {
    id: number;
    name: string;
    value?: string;
}

export type ProfileVisibilityLevel = 'public' | 'loggedin' | 'friends' | 'adminsonly';

/** Who sees a field. Sent only to its owner and to administrators, who cannot change it. */
export interface ProfileFieldVisibility {
    level: ProfileVisibilityLevel;
    can_change: boolean;
    choices: ProfileVisibilityLevel[];
}

export type MemberProfileVisibility = Record<string, ProfileVisibilityLevel>;

/** Whose eyes members can look at their own profile through. */
export type ProfileViewer = 'member' | 'friend';

export interface XProfileField {
    id: number;
    name: string;
    description?: string;
    type: string;
    value: XProfileFieldValue;
    /** A choice answer in the reader's language, sent only when it differs from `value`. */
    display_value?: XProfileFieldValue;
    raw_value?: XProfileFieldValue;
    is_required: boolean;
    options?: XProfileFieldOption[];
    field_key?: string | null;
    semantic_role?: string | null;
    value_kind?: ProfileValueKind | null;
    editable?: boolean;
    archived?: boolean;
    applicable?: boolean;
    validation?: FieldConstraints;
    retired_choices?: string[];
    presentation?: { widget: string; width: 'full' | 'half' };
    visibility?: ProfileFieldVisibility;
    /** The answer says something about membership, such as "guest", and names no place. */
    value_is_status?: true;
}

export interface XProfileGroup {
    id: number;
    name: string;
    fields: XProfileField[];
}

export interface MemberBadge {
    id: string;
    label: string;
    icon: IconName;
}

/** The drawn cover a member chose; without one the page picks it from their number. */
/** A member's own picture. The addresses are signed for one reader; x and y are percentages. */
export interface CoverPicture extends CoverPosition {
    url: string;
    srcset: string;
    width: number;
    height: number;
}

/** One of the drawn covers by name, or the member's own picture. */
export type MemberCover = { art: string } | { picture: CoverPicture };

/** A Library book by its number, or another book as the member describes it. */
export type RecommendedBook = { why: string } & (
    { library_id: number } | { title: string; author: string; url: string }
);

/** Sent only where the Library is installed and this reader may see the list. */
export interface RecommendedBooks {
    items: RecommendedBook[];
    visibility?: ProfileFieldVisibility;
}

export interface MemberProfile extends User {
    slug: string;
    avatar?: string;
    /** Backwards-compatible alias of account_email for self/site-admin reads. */
    email?: string;
    /** Canonical WordPress account address; self/site-admin only. */
    account_email?: string;
    /** XProfile contact email, exposed according to profile visibility. */
    profile_email?: string;
    xprofile?: {
        bio?: string;
        location?: string;
    };
    xprofile_groups?: XProfileGroup[];
    profile_catalogue?: MemberProfileCatalogueTokens;
    profile_catalogue_available?: boolean;
    profile_semantics_managed?: boolean;
    friendship_status?: string | null;
    friendship_id?: number | null;
    entity_links?: {
        chapter?: string | null;
        organisation?: string | null;
    };
    member_types_display?: string[];
    member_badges?: MemberBadge[];
    cover?: MemberCover | null;
    recommended_books?: RecommendedBooks;
}

export type MemberProfileFields = Record<string, XProfileFieldValue>;

export interface UpdateMemberProfileResponse {
    success: boolean;
    updated: Array<string | number>;
    errors: Array<string | number>;
    status?: 'saved' | 'partial_failure';
    persisted?: string[];
    failed?: string[];
    pending?: string[];
    skipped?: string[];
    recoverable?: boolean;
    visibility?: { persisted: string[]; failed: string[]; pending: string[] };
}

export interface SuccessResponse {
    success: boolean;
}

export interface MemberType {
    id: number;
    name: string;
    slug: string;
    count: number;
    singular_name?: string;
    show_label?: boolean;
    is_custom?: boolean;
    member_count?: number;
}

export interface MemberTypeInput {
    name: string;
    slug?: string;
    singular_name?: string;
    show_label?: boolean;
}

export type MemberTypeUserAction = 'add' | 'remove';

export const getMember = (
    idOrSlug: number | string,
    viewAs?: ProfileViewer,
): Promise<MemberProfile> =>
    client
        .get<MemberProfile>(
            `iarf/v1/members/${idOrSlug}`,
            viewAs ? { params: { view_as: viewAs } } : undefined,
        )
        .then((res) => res.data);

export const updateMemberProfile = (
    id: number,
    fields: MemberProfileFields,
    tokens?: MemberProfileCatalogueTokens,
    visibility?: MemberProfileVisibility,
): Promise<UpdateMemberProfileResponse> =>
    client
        .post<UpdateMemberProfileResponse>(`iarf/v1/members/${id}/profile`, {
            fields,
            ...(visibility && { visibility }),
            ...tokens,
        })
        .then((res) => res.data);

export const chooseCover = (id: number, art: string): Promise<MemberCover> =>
    client
        .put<{ cover: MemberCover }>(`iarf/v1/members/${id}/cover`, { art })
        .then((res) => res.data.cover);

export const uploadCover = (
    id: number,
    picture: File,
    { x, y }: CoverPosition,
): Promise<MemberCover> => {
    const form = new FormData();
    form.append('file', picture);
    form.append('x', String(Math.round(x)));
    form.append('y', String(Math.round(y)));
    return client
        .post<{ cover: MemberCover }>(`iarf/v1/members/${id}/cover/picture`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((res) => res.data.cover);
};

export const moveCover = (id: number, { x, y }: CoverPosition): Promise<MemberCover> =>
    client
        .put<{ cover: MemberCover }>(`iarf/v1/members/${id}/cover`, {
            position: { x: Math.round(x), y: Math.round(y) },
        })
        .then((res) => res.data.cover);

/** Back to the drawing the member would have without choosing one. */
export const resetCover = (id: number): Promise<null> =>
    client.delete(`iarf/v1/members/${id}/cover`).then(() => null);

export const saveRecommendedBooks = (
    id: number,
    items: RecommendedBook[],
    visibility: ProfileVisibilityLevel,
): Promise<RecommendedBooks> =>
    client
        .put<{ recommended_books: RecommendedBooks }>(`iarf/v1/members/${id}/recommended-books`, {
            items,
            visibility,
        })
        .then((res) => res.data.recommended_books);

export const uploadAvatar = (id: number, file: File): Promise<unknown> => {
    const formData = new FormData();
    formData.append('file', file);
    formData.append('action', 'bp_avatar_upload');
    return client
        .post<unknown>(`buddypress/v1/members/${id}/avatar`, formData, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
        .then((res) => res.data);
};

export const deleteAvatar = (id: number): Promise<unknown> =>
    client.delete<unknown>(`buddypress/v1/members/${id}/avatar`).then((res) => res.data);

/** A request that waits for the reader's answer. */
export interface FriendRequest {
    id: number;
    user_id: number;
    name: string;
    slug: string;
    avatar: string;
    card: Array<{ label: string; icon: string }>;
    date: string | null;
}

export const getFriendRequests = (): Promise<FriendRequest[]> =>
    client.get<FriendRequest[]>('iarf/v1/members/me/friend-requests').then((res) => res.data);

export const addFriend = (friendId: number): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>('iarf/v1/friends/add', { friend_id: friendId })
        .then((res) => res.data);

export const removeFriend = (friendId: number): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>('iarf/v1/friends/remove', { friend_id: friendId })
        .then((res) => res.data);

/** Declines a request, or takes one's own back. A friendship that has begun in the meantime stays. */
export const dropFriendRequest = (friendId: number): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>('iarf/v1/friends/remove', {
            friend_id: friendId,
            request_only: true,
        })
        .then((res) => res.data);

export const acceptFriend = (friendId: number): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>('iarf/v1/friends/accept', { friend_id: friendId })
        .then((res) => res.data);

export const getMemberTypes = (): Promise<MemberType[]> =>
    client.get<MemberType[]>('iarf/v1/admin/member-types').then((res) => res.data);

export const createMemberType = (data: MemberTypeInput): Promise<SuccessResponse> =>
    client.post<SuccessResponse>('iarf/v1/admin/member-types', data).then((res) => res.data);

/** Changes the label settings of a member type that exists. Creating one never replaces it. */
export const updateMemberType = (
    slug: string,
    data: Omit<MemberTypeInput, 'slug'>,
): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>('iarf/v1/admin/member-types', { ...data, slug, update: true })
        .then((res) => res.data);

export const deleteMemberType = (slug: string): Promise<SuccessResponse> =>
    client.delete<SuccessResponse>(`iarf/v1/admin/member-types/${slug}`).then((res) => res.data);

export const getMemberTypeUsers = (slug: string): Promise<User[]> =>
    client.get<User[]>(`iarf/v1/admin/member-types/${slug}/members`).then((res) => res.data);

export const updateMemberTypeUser = (
    slug: string,
    userId: number,
    action: MemberTypeUserAction,
): Promise<SuccessResponse> =>
    client
        .post<SuccessResponse>(`iarf/v1/admin/member-types/${slug}/members`, {
            user_id: userId,
            action,
        })
        .then((res) => res.data);
