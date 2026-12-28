import client, { silentRequestConfig, UPLOAD_REQUEST_TIMEOUT_MS } from './client';
import type { ActivityAttachment } from '@/types';

export interface NetworkBookmark {
    id: string | number;
    url: string;
    title: string;
    created: number;
}

export interface UpdateNetworkBookmarkInput {
    title?: string;
    position?: number;
}

export interface LinkPreview {
    title: string;
    description: string;
    image: string;
    url: string;
    domain: string;
}

export type NotificationEmailFrequency = 'immediate' | 'daily' | 'threedays' | 'weekly' | 'none';
export type NotificationGroupEmailFrequency = NotificationEmailFrequency | 'inherit';
export type NetworkDigestFrequency = 'daily' | 'threedays' | 'weekly' | 'never';
export type CourseNotificationFrequency =
    'all_posts' | 'announcements' | 'daily' | 'threedays' | 'weekly' | 'none';

export interface NotificationChannelPreferences {
    email_frequency: NotificationEmailFrequency;
    push_enabled: boolean;
    in_app_enabled: boolean;
}

export interface DirectMessageNotificationPreferences {
    email_frequency: NotificationEmailFrequency;
    push_enabled: boolean;
}

export interface SchedulingPollOrganizerNotificationPreferences {
    email_enabled: boolean;
    push_enabled: boolean;
    in_app_enabled: boolean;
}

/** A switch for each channel of one kind of update. */
export interface ChannelChoices {
    email_enabled: boolean;
    push_enabled: boolean;
    in_app_enabled: boolean;
}

export interface NotificationGroupOverride {
    email_frequency: NotificationGroupEmailFrequency;
    push_enabled: boolean | null;
    in_app_enabled: boolean | null;
}

/** Member privacy switches: message text in alerts and mail, the online list, and read receipts. */
export interface PrivacyNotificationPreferences {
    show_message_text: boolean;
    show_online: boolean;
    read_receipts: boolean;
}

export interface NotificationPreferences {
    schema_version: number;
    email_frequency: NotificationEmailFrequency;
    push_enabled: boolean;
    in_app_enabled: boolean;
    network_digest_frequency: NetworkDigestFrequency;
    comment_view_mode: 'flat' | 'threaded';
    messages: DirectMessageNotificationPreferences;
    scheduling_poll_organizer: SchedulingPollOrganizerNotificationPreferences;
    library_sharing?: ChannelChoices;
    coursework?: ChannelChoices;
    privacy?: PrivacyNotificationPreferences;
    groups: Record<number, NotificationGroupOverride>;
    courses: Record<number, CourseNotificationFrequency>;
    global_default?: NotificationEmailFrequency;
    messages_email_frequency?: NotificationEmailFrequency;
    email_subscriptions?: EmailSubscriptionProjection;
}

export type EmailSubscriptionSource =
    | 'preference'
    | 'mandatory'
    | 'suppression'
    | 'manual'
    | 'unsubscribe'
    | 'provider'
    | 'unavailable'
    | 'managed_in_calendar'
    | 'managed_elsewhere'
    | 'not_configured';

export interface EmailSubscriptionCategory {
    label: string;
    description: string;
    optional: boolean;
    mandatory: boolean;
    configurable: boolean;
    enabled: boolean;
    effective_enabled: boolean;
    source: EmailSubscriptionSource | string;
    reason: string;
    preference_key: string | null;
    manage_url: string;
    protected?: boolean;
    delivery_effective?: boolean;
    delivery_pause_reason?: string;
    calendar?: EmailCalendarProjection;
    composite?: EmailDigestCompositeProjection;
}

export interface EmailCalendarProjection {
    status?: string | null;
    criteria_active?: boolean;
    category_ids?: number[];
    organiser_names?: string[];
    timezone?: string;
    category_count?: number;
    organiser_count?: number;
    selection_summary?: {
        category_count: number;
        organiser_count: number;
        selected_count: number;
        categories_selected: boolean;
        organisers_selected: boolean;
    };
}

export interface EmailDigestContributor {
    policy_enabled: boolean;
    reason: string;
    preference_key: string | null;
    cadence?: string;
    configured_count?: number;
    configured_cadences?: Record<string, number>;
}

export interface EmailDigestCompositeProjection {
    whole_envelope: {
        paused: boolean;
        effective_enabled: boolean;
        delivery_allowed: boolean;
        content_policy_enabled: boolean;
        content_policy_reason: string;
        reason: string;
        source: EmailSubscriptionSource | string;
        precedence: string[];
    };
    contributors: {
        network: EmailDigestContributor;
        messages: EmailDigestContributor;
        groups_meetings: EmailDigestContributor;
        courses_sessions: EmailDigestContributor;
    };
}

export interface EmailSubscriptionProjection {
    schema_version: number;
    suppression_available: boolean;
    global_optional: EmailSubscriptionCategory;
    streams: Record<string, EmailSubscriptionCategory>;
}

export interface NotificationPreferencesUpdate {
    email_frequency?: NotificationEmailFrequency;
    push_enabled?: boolean;
    in_app_enabled?: boolean;
    network_digest_frequency?: NetworkDigestFrequency;
    comment_view_mode?: 'flat' | 'threaded';
    messages?: Partial<DirectMessageNotificationPreferences>;
    scheduling_poll_organizer?: Partial<SchedulingPollOrganizerNotificationPreferences>;
    library_sharing?: Partial<ChannelChoices>;
    coursework?: Partial<ChannelChoices>;
    privacy?: Partial<PrivacyNotificationPreferences>;
    groups?: Record<number, Partial<NotificationGroupOverride>>;
    courses?: Record<number, CourseNotificationFrequency>;
    email_subscriptions?: {
        global_optional?: boolean;
        streams?: Record<string, boolean>;
    };
}

export interface SubmitArticleInput {
    title: string;
    content: string;
    featured_image?: string;
}

export interface MediaLibrarySize {
    source_url: string;
    width?: number;
    height?: number;
}

export interface MediaLibraryItem {
    id: number;
    source_url: string;
    url?: string;
    mime_type?: string;
    mime?: string;
    type?: string;
    media_type?: string;
    slug?: string;
    filename?: string;
    title?: string | { rendered?: string };
    caption?: string | { rendered?: string };
    alt_text?: string;
    thumbnail?: string | null;
    thumbnail_url?: string;
    thumbnail_path?: string;
    width?: number;
    height?: number;
    attachment_id?: number;
    original_url?: string;
    card_url?: string;
    download_url?: string;
    selectedUrl?: string;
    selectedSize?: string;
    iarf_media_kind?: 'photo' | 'diagram' | 'file';
    iarf_viewer_url?: string;
    iarf_network_file_url?: string;
    iarf_download_url?: string;
    iarf_activity_ref_count?: number;
    media_details?: {
        width?: number;
        height?: number;
        file?: string;
        sizes?: Record<string, MediaLibrarySize | undefined>;
    };
}

export interface MediaQueryParams {
    search?: string;
    per_page?: number;
    media_type?: string;
    page?: number;
}

export const getMedia = (params: MediaQueryParams): Promise<MediaLibraryItem[]> =>
    client.get<MediaLibraryItem[]>('wp/v2/media', { params }).then((res) => res.data);

export const uploadMedia = async (
    file: File,
    options: { silent?: boolean } = {},
): Promise<MediaLibraryItem> => {
    const { convertHeicToJpeg } = await import('@/shared/utils/heic');
    const uploadFile = await convertHeicToJpeg(file);
    const formData = new FormData();
    formData.append('file', uploadFile);
    return client
        .post<MediaLibraryItem>(
            'iarf/v1/media/upload',
            formData,
            options.silent
                ? silentRequestConfig(UPLOAD_REQUEST_TIMEOUT_MS)
                : { timeout: UPLOAD_REQUEST_TIMEOUT_MS },
        )
        .then((res) => res.data);
};

export const updateMedia = (
    id: number,
    data: { title?: string; alt_text?: string; caption?: string },
): Promise<MediaLibraryItem> =>
    client.post<MediaLibraryItem>(`wp/v2/media/${id}`, data).then((res) => res.data);

export const deleteMedia = (id: number): Promise<{ deleted?: boolean }> =>
    client
        .delete<{ deleted?: boolean }>(`wp/v2/media/${id}`, { params: { force: true } })
        .then((res) => res.data);

export const getBookmarks = (): Promise<NetworkBookmark[]> =>
    client.get<NetworkBookmark[]>('iarf/v1/bookmarks').then((res) => res.data);

export const deleteBookmark = (id: string | number): Promise<{ deleted?: boolean }> =>
    client.delete<{ deleted?: boolean }>(`iarf/v1/bookmarks/${id}`).then((res) => res.data);

export const submitArticle = (data: SubmitArticleInput): Promise<{ success?: boolean }> =>
    client.post<{ success?: boolean }>('iarf/v1/submit-article', data).then((res) => res.data);

export const getNotificationPrefs = (): Promise<NotificationPreferences> =>
    client.get<NotificationPreferences>('iarf/v1/members/me/notifications').then((res) => res.data);

export const updateNotificationPrefs = (
    data: NotificationPreferencesUpdate,
): Promise<NotificationPreferences> =>
    client
        .post<NotificationPreferences | { preferences?: NotificationPreferences }>(
            'iarf/v1/members/me/notifications',
            data,
        )
        .then((res) =>
            'preferences' in res.data && res.data.preferences
                ? res.data.preferences
                : (res.data as NotificationPreferences),
        );

export const getLinkPreview = (url: string): Promise<LinkPreview> =>
    client.get<LinkPreview>('iarf/v1/link-preview', { params: { url } }).then((res) => res.data);

/** Copies the picture of a link preview into the author's uploads; the picture address must come from that preview. */
export const copyLinkPreviewPicture = (pictureUrl: string): Promise<ActivityAttachment> =>
    client
        .post<ActivityAttachment>('iarf/v1/link-preview/image', { url: pictureUrl })
        .then((res) => res.data);
