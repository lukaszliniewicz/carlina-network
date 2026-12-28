import client, { silentRequestConfig } from './client';

export interface RegistrationPolicy {
    schema_version: 1;
    approval_mode: 'manual' | 'automatic';
    notifications: 'review' | 'native' | 'none';
    newsletter_integration: boolean;
    /** Kept in its own site option, not in the policy document: a sign-up waits for its address to be confirmed. */
    confirm_email: boolean;
}
export interface GoogleIdentitySettings {
    schema_version: 1;
    enabled: boolean;
    required_fields: string[];
    apply_to_existing: boolean;
}
export interface SettingsState<T> {
    settings: T;
    revision: string;
}
export interface GoogleSettingsState extends SettingsState<GoogleIdentitySettings> {
    provider: { configured: boolean; start_url: string; callback_url: string };
}
export const readRegistrationPolicy = (signal?: AbortSignal) =>
    client
        .get<SettingsState<RegistrationPolicy>>('iarf/v1/admin/registration-policy', {
            signal,
            ...silentRequestConfig(),
        })
        .then((r) => r.data);
export const saveRegistrationPolicy = (settings: RegistrationPolicy, revision: string) =>
    client
        .put<SettingsState<RegistrationPolicy>>(
            'iarf/v1/admin/registration-policy',
            { settings, revision },
            silentRequestConfig(),
        )
        .then((r) => r.data);
export const readGoogleSettings = (signal?: AbortSignal) =>
    client
        .get<GoogleSettingsState>('iarf/v1/admin/google-identity', {
            signal,
            ...silentRequestConfig(),
        })
        .then((r) => r.data);
export const saveGoogleSettings = (settings: GoogleIdentitySettings, revision: string) =>
    client
        .put<GoogleSettingsState>(
            'iarf/v1/admin/google-identity',
            { settings, revision },
            silentRequestConfig(),
        )
        .then((r) => r.data);

export interface SelectableGroup {
    id: number;
    name: string;
    status: 'public' | 'private' | 'hidden';
}
export interface NewMemberGroupsState {
    /** In the administrator's order. */
    chosen: number[];
    /** Every group of the site, by name. */
    groups: SelectableGroup[];
}
/** A 200 with anything else in it is a failed request, which costs its own panel and not the page. */
const withList =
    <T>(list: keyof T) =>
    ({ data }: { data: T }): T => {
        if (!Array.isArray(data?.[list])) throw new TypeError('The reply has no list.');
        return data;
    };
export const NEW_MEMBER_GROUPS_KEY = ['new-member-groups'];
const NEW_MEMBER_GROUPS = 'iarf/v1/admin/new-member-groups';
export const readNewMemberGroups = (signal?: AbortSignal) =>
    client
        .get<NewMemberGroupsState>(NEW_MEMBER_GROUPS, { signal, ...silentRequestConfig() })
        .then(withList('chosen'));
export const saveNewMemberGroups = (groupIds: number[]) =>
    client
        .put<NewMemberGroupsState>(
            NEW_MEMBER_GROUPS,
            { group_ids: groupIds },
            silentRequestConfig(),
        )
        .then(withList('chosen'));

export interface SignUpReviewer {
    id: number;
    name: string;
    avatar: string;
}
interface SignUpReviewersState {
    reviewers: SignUpReviewer[];
}
export const SIGN_UP_REVIEWERS_KEY = ['sign-up-reviewers'];
const SIGN_UP_REVIEWERS = 'iarf/v1/admin/sign-up-reviewers';
export const readSignUpReviewers = (signal?: AbortSignal) =>
    client
        .get<SignUpReviewersState>(SIGN_UP_REVIEWERS, { signal, ...silentRequestConfig() })
        .then(withList('reviewers'));
export const saveSignUpReviewers = (userIds: number[]) =>
    client
        .put<SignUpReviewersState>(SIGN_UP_REVIEWERS, { user_ids: userIds }, silentRequestConfig())
        .then(withList('reviewers'));
