import client from './client';
import type { Theme } from '../types';
import type { DocsOpenTo } from './docs';

export interface GroupDriveFolder {
    id: string;
    name: string;
}

export interface GroupDrive {
    id: number;
    name: string;
    slug?: string;
    status?: string;
    gdrive_folders: GroupDriveFolder[];
    docs_enabled: boolean;
    /** The group's own choice of who may open its files, or '' where it follows the site. */
    docs_open_to?: DocsOpenTo | '';
    /** The site's answer, which groups that follow it use. */
    site_docs_open_to?: DocsOpenTo;
}

export interface MemberType {
    id: number;
    name: string;
    slug: string;
    count: number;
    singular_name?: string;
    show_label?: boolean;
    is_custom?: boolean;
}

export interface GroupType {
    id?: number;
    name: string;
    slug: string;
    count?: number;
    is_system?: boolean;
    is_custom?: boolean;
    group_count?: number;
}

export interface GroupTypeFormData {
    name: string;
    slug?: string;
}

export interface GroupTypeGroup {
    id: number;
    name: string;
    status: string;
    avatar?: string;
}

export type GroupTypeMembershipAction = 'add' | 'remove';

export interface AdminSuccessResponse {
    success: boolean;
    email_sent?: boolean;
    email_status?: 'sent' | 'failed' | 'processing' | 'skipped' | '';
}

export type NetworkRedirectOrigin = 'automatic_group_page' | 'manual';

export interface NetworkRedirect {
    id: number;
    source_path: string;
    target_path: string;
    origin: NetworkRedirectOrigin;
    origin_label: string;
    group_id: number;
    page_id: number;
    is_enabled: boolean;
    is_permanent: boolean;
    is_editable: boolean;
    created_at: string;
    updated_at: string;
}

export interface NetworkRedirectInput {
    source_path?: string;
    target_path: string;
    is_enabled?: boolean;
    is_permanent?: boolean;
}

export interface NetworkRedirectAuditMatch {
    content_type: 'wp_post' | 'bp_activity';
    content_id: number;
    content_status: string;
    content_label: string;
    post_type?: string;
    group_id?: number;
    source_path: string;
    target_path: string;
    redirect_id: number;
}

export interface NetworkRedirectAudit {
    count: number;
    matches: NetworkRedirectAuditMatch[];
}

export interface AdminZoomSettings {
    account_id: string;
    client_id: string;
    host_user: string;
    host_user_managed: boolean;
    waiting_room: boolean;
    join_before_host: boolean;
    client_secret: '';
    webhook_secret: '';
    client_secret_configured: boolean;
    webhook_secret_configured: boolean;
    client_secret_managed: boolean;
    webhook_secret_managed: boolean;
}

export interface AdminZoomSettingsUpdate {
    account_id: string;
    client_id: string;
    host_user: string;
    waiting_room: boolean;
    join_before_host: boolean;
}

export interface AdminEmailBrand {
    organisation_name: string;
    legal_name: string;
    postal_address: string;
    logo_url: string;
    support_email: string;
    preference_center_url: string;
}

export interface AdminEmailIdentity {
    from_name: string;
    from_address: string;
    fixed_reply_to: string;
    list_id: string;
}

export interface AdminEmailStream {
    identity: 'account' | 'notifications' | 'updates' | 'newsletter';
    transport: 'wp_mail';
    enabled: boolean;
}

export interface AdminEmailSettings {
    readonly revision?: string;
    schema_version: number;
    brand: AdminEmailBrand;
    identities: Record<string, AdminEmailIdentity>;
    streams: Record<string, AdminEmailStream>;
    locks: Record<string, string>;
}

export interface AdminEmailDiagnostics {
    healthy: boolean;
    identities: Record<string, AdminEmailIdentity>;
    identity_errors: Record<string, Record<string, string>>;
    streams: Record<string, string>;
    stream_effective_identities: Record<
        string,
        { identity: string; values: AdminEmailIdentity | null }
    >;
    allowed_from_domains: string[];
    transport: {
        active: string;
        wp_mail_available: boolean;
        wp_mail_smtp_detected: boolean;
        provider_credentials_managed_externally: boolean;
    };
    schema: {
        suppression_ready: boolean;
        suppression_repository_available: boolean;
        unsubscribe_token_store_available: boolean;
        unsubscribe_enabled: boolean;
    };
    reply: {
        current_domain: string;
        accepted_domains: string[];
        issuance_configured: boolean;
        warnings?: string[];
    };
    alignment_warnings: string[];
    critical_errors?: string[];
    suppression_summary?: AdminEmailSuppressionSummary;
    last_test: { status: string; code: string; stream: string; at: string } | null;
}

export interface AdminEmailResponse {
    settings: AdminEmailSettings;
    diagnostics: AdminEmailDiagnostics;
}

export interface AdminEmailTestOutcome {
    status: 'accepted' | 'failed' | 'skipped';
    code: string;
    stream: string;
    at: string;
}

export interface AdminEmailSuppressionSummary {
    available: boolean;
    schema_ready: boolean;
    reason: string;
    total: number;
    by_scope: Array<{ scope: string; reason: string; count: number }>;
}

export interface GlobalSettings {
    feed_image_style?: string;
    forum_themes?: Theme[];
}

export type GlobalSettingsUpdate = Partial<GlobalSettings>;

export interface AdminStatsExcludedUser {
    id: number;
    name: string;
    avatar: string;
}

export interface AdminStatsTotals {
    active_users: number;
    visit: number;
    post_global: number;
    post_group: number;
    comment: number;
    items_viewed: number;
    total_registered: number;
}

export interface AdminStatsChartPoint {
    date: string;
    visit?: number;
    post_global?: number;
    post_group?: number;
    comment?: number;
    items_viewed?: number;
}

export interface AdminStatsSearchTerm {
    term: string;
    count: number;
}

export interface AdminStatsPeriod {
    start: string;
    end: string;
    active_users: number;
    items_viewed: number;
    post_global: number;
    post_group: number;
    comment: number;
}

export interface AdminStatsOverview {
    periods?: { week: AdminStatsPeriod[]; month: AdminStatsPeriod[] };
    chart: AdminStatsChartPoint[];
    totals: AdminStatsTotals;
    top_searches: AdminStatsSearchTerm[];
}

export interface AdminStatsActivity {
    reference_id: number;
    reference_label: string | null;
    id: number;
    user_name: string;
    user_avatar: string;
    event_type: string;
    created_at: string;
    meta: unknown;
}

/** A page of the log, newest first. */
export interface AdminStatsActivityPage {
    items: AdminStatsActivity[];
    has_more: boolean;
}

export interface AdminStatsUser {
    id: number;
    name: string;
    email: string;
    avatar: string;
    registered: string;
    /** When they last used the site; empty for somebody who never has. */
    last_login: string | null;
    /** True when the member has turned off "Show when I am online", so the last login is not shared. */
    last_login_hidden?: boolean;
    roles: string[];
}

export interface AdminStatsUsersResponse {
    users: AdminStatsUser[];
    total: number;
    pages: number;
}

export interface AdminStatsBreakdown {
    field_key: string;
    label: string;
    values: Array<{ value: string; label: string; count: number }>;
}

export interface AdminStatsDigestBreakdown {
    name: string;
    value: number;
}

export interface AdminStatsDemographics {
    /** One for each filter in the directory's configuration. */
    demographics: AdminStatsBreakdown[];
    digests: AdminStatsDigestBreakdown[];
}

export type AdminStatsUserSort = 'last_login' | 'registered';

export interface AdminCommandPreview<T = Record<string, unknown>> {
    command: string;
    preview: T;
    confirmation_token: string;
}

export const previewAdminCommand = <T = Record<string, unknown>>(
    path: string,
    payload: Record<string, unknown> = {},
): Promise<AdminCommandPreview<T>> =>
    client
        .post<AdminCommandPreview<T>>(path, {
            ...payload,
            _command_mode: 'preview',
        })
        .then((res) => res.data);

export const executeConfirmedAdminCommand = <T = Record<string, unknown>>(
    path: string,
    payload: Record<string, unknown>,
    confirmationToken: string,
): Promise<T> =>
    client
        .post<T>(path, {
            ...payload,
            _confirmation_token: confirmationToken,
        })
        .then((res) => res.data);

export interface AdminStatsSettings {
    raw_retention_days: number;
    min_raw_retention_days: number;
    max_raw_retention_days: number;
}
export const getAdminStatsSettings = (): Promise<AdminStatsSettings> =>
    client.get<AdminStatsSettings>('iarf/v1/admin/stats/settings').then((res) => res.data);
export const updateAdminStatsSettings = (days: number): Promise<AdminStatsSettings> =>
    client
        .post<AdminStatsSettings>('iarf/v1/admin/stats/settings', { raw_retention_days: days })
        .then((res) => res.data);

export const getAdminStatsPreferences = (): Promise<AdminStatsExcludedUser[]> =>
    client.get<AdminStatsExcludedUser[]>('iarf/v1/admin/stats/prefs').then((res) => res.data);

export const updateAdminStatsPreferences = (excludedIds: number[]): Promise<{ success: boolean }> =>
    client
        .post<{ success: boolean }>('iarf/v1/admin/stats/prefs', {
            excluded_ids: excludedIds,
        })
        .then((res) => res.data);

export const getAdminStatsOverview = (days: number): Promise<AdminStatsOverview> =>
    client
        .get<AdminStatsOverview>('iarf/v1/admin/stats/overview', {
            params: { days },
        })
        .then((res) => res.data);

export const getAdminStatsActivity = (page = 1): Promise<AdminStatsActivityPage> =>
    client
        .get<AdminStatsActivityPage>('iarf/v1/admin/stats/activity', { params: { page } })
        .then((res) => res.data);

export const getAdminStatsUsers = (
    page: number,
    orderby: AdminStatsUserSort,
    search: string,
): Promise<AdminStatsUsersResponse> =>
    client
        .get<AdminStatsUsersResponse>('iarf/v1/admin/stats/users', {
            params: { page, orderby, search },
        })
        .then((res) => res.data);

export const getAdminStatsDemographics = (): Promise<AdminStatsDemographics> =>
    client.get<AdminStatsDemographics>('iarf/v1/admin/stats/demographics').then((res) => res.data);

export const getNetworkRedirects = (search = ''): Promise<NetworkRedirect[]> =>
    client
        .get<NetworkRedirect[]>('iarf/v1/admin/redirects', { params: search ? { search } : {} })
        .then((res) => res.data);

export const createNetworkRedirect = (data: NetworkRedirectInput): Promise<NetworkRedirect> =>
    client.post<NetworkRedirect>('iarf/v1/admin/redirects', data).then((res) => res.data);

export const updateNetworkRedirect = (
    id: number,
    data: NetworkRedirectInput,
): Promise<NetworkRedirect> =>
    client.post<NetworkRedirect>(`iarf/v1/admin/redirects/${id}`, data).then((res) => res.data);

export const deleteNetworkRedirect = (id: number): Promise<AdminSuccessResponse> =>
    client.delete<AdminSuccessResponse>(`iarf/v1/admin/redirects/${id}`).then((res) => res.data);

export const auditNetworkRedirects = (): Promise<NetworkRedirectAudit> =>
    client.get<NetworkRedirectAudit>('iarf/v1/admin/redirects/audit').then((res) => res.data);

export const adminGetGroupsDrive = (): Promise<GroupDrive[]> =>
    client.get<GroupDrive[]>('iarf/v1/admin/groups-drive').then((res) => res.data);

export const adminSetDocsAccess = (openTo: DocsOpenTo): Promise<AdminSuccessResponse> =>
    client
        .post<AdminSuccessResponse>('iarf/v1/admin/docs-access', { open_to: openTo })
        .then((res) => res.data);

export const adminUpdateGroupDrive = (
    groupId: number,
    folders: GroupDriveFolder[],
    enabled: boolean,
): Promise<AdminSuccessResponse> =>
    client
        .post<AdminSuccessResponse>(`iarf/v1/admin/groups/${groupId}/drive`, {
            gdrive_folders: folders,
            docs_enabled: enabled,
        })
        .then((res) => res.data);

export const adminApproveUser = (id: number): Promise<AdminSuccessResponse> =>
    client.post<AdminSuccessResponse>(`iarf/v1/admin/users/${id}/approve`).then((res) => res.data);

export const adminRejectUser = (id: number): Promise<AdminSuccessResponse> =>
    client.post<AdminSuccessResponse>(`iarf/v1/admin/users/${id}/reject`).then((res) => res.data);

export const adminDeleteUser = (id: number): Promise<AdminSuccessResponse> =>
    client.delete<AdminSuccessResponse>(`iarf/v1/admin/users/${id}`).then((res) => res.data);

export const getGroupTypes = (): Promise<GroupType[]> =>
    client.get<GroupType[]>('iarf/v1/admin/group-types').then((res) => res.data);

export const createGroupType = (data: GroupTypeFormData): Promise<AdminSuccessResponse> =>
    client.post<AdminSuccessResponse>('iarf/v1/admin/group-types', data).then((res) => res.data);

export const deleteGroupType = (slug: string): Promise<AdminSuccessResponse> =>
    client
        .delete<AdminSuccessResponse>(`iarf/v1/admin/group-types/${slug}`)
        .then((res) => res.data);

export const getGroupTypeGroups = (slug: string): Promise<GroupTypeGroup[]> =>
    client
        .get<GroupTypeGroup[]>(`iarf/v1/admin/group-types/${slug}/groups`)
        .then((res) => res.data);

export const updateGroupTypeGroup = (
    slug: string,
    groupId: number,
    action: GroupTypeMembershipAction,
): Promise<AdminSuccessResponse> =>
    client
        .post<AdminSuccessResponse>(`iarf/v1/admin/group-types/${slug}/groups`, {
            group_id: groupId,
            action,
        })
        .then((res) => res.data);

export const getGlobalSettings = (): Promise<GlobalSettings> =>
    client.get<GlobalSettings>('iarf/v1/admin/settings/global').then((res) => res.data);

export const updateGlobalSettings = (data: GlobalSettingsUpdate): Promise<AdminSuccessResponse> =>
    client
        .post<AdminSuccessResponse>('iarf/v1/admin/settings/global', data)
        .then((res) => res.data);

export const getAdminZoomSettings = (): Promise<AdminZoomSettings> =>
    client.get<AdminZoomSettings>('iarf-lms/v1/admin/zoom-settings').then((res) => res.data);

export const updateAdminZoomSettings = (
    data: AdminZoomSettingsUpdate,
): Promise<AdminSuccessResponse> =>
    client
        .post<AdminSuccessResponse>('iarf-lms/v1/admin/zoom-settings', data)
        .then((res) => res.data);

export const getAdminEmailSettings = (): Promise<AdminEmailResponse> =>
    client.get<AdminEmailResponse>('iarf/v1/admin/email/settings').then((res) => res.data);

export const updateAdminEmailSettings = (
    data: Omit<AdminEmailSettings, 'locks' | 'revision'> & { expected_revision?: string },
): Promise<AdminEmailResponse> =>
    client.post<AdminEmailResponse>('iarf/v1/admin/email/settings', data).then((res) => res.data);

export const sendAdminEmailTest = (
    stream = 'account',
): Promise<{ success: boolean; outcome: AdminEmailTestOutcome; message: string }> =>
    client
        .post<{ success: boolean; outcome: AdminEmailTestOutcome; message: string }>(
            'iarf/v1/admin/email/test',
            { stream },
        )
        .then((res) => res.data);
