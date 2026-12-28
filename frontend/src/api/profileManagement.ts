import client, { silentRequestConfig } from './client';
import type {
    CreateFieldInput,
    FieldCommandResult,
    FieldPreview,
    ManagedFieldState,
    ProfileManagementState,
    UpdateFieldInput,
} from '@/features/directory/fields/catalogue';
import type {
    CompilationResult,
    FormComposition,
    RegistrationAdminState,
    CompiledRegistrationSchema,
} from '@/features/directory/fields/schema';

export type ConfigurationTokens = Pick<
    RegistrationAdminState,
    'configuration_revision' | 'native_signature'
>;
type FormCommandResult = { success: true; state: RegistrationAdminState };
const route = 'iarf/v1/admin/registration-form';
const fieldRoute = 'iarf/v1/admin/profile-fields';

/**
 * The public registration form. A language-prefixed page names its language, because REST carries
 * no prefix and a guest would otherwise read the site's English; the server serves only a launched
 * language and keeps ids, values and the revision as published.
 */
export const getRegistrationSchema = (
    signal?: AbortSignal,
    language = '',
): Promise<CompiledRegistrationSchema> =>
    client
        .get<CompiledRegistrationSchema>('iarf/v1/registration-schema', {
            signal,
            ...(language ? { params: { lang: language } } : {}),
            ...silentRequestConfig(),
        })
        .then((response) => response.data);

export const submitRegistration = (
    body: {
        schema_revision: string;
        answers: Record<string, import('@/features/directory/fields/schema').FieldValue>;
        iarf_registration_guard: string;
        challenge?: Record<string, string>;
        language?: string;
    },
    key: string,
): Promise<{
    success: boolean;
    message: string;
    approval_mode?: 'manual' | 'automatic';
    email_sent?: boolean;
    address_confirmation?: boolean;
}> =>
    client
        .post<{
            success: boolean;
            message: string;
            approval_mode?: 'manual' | 'automatic';
            email_sent?: boolean;
            address_confirmation?: boolean;
        }>('iarf/v1/register', body, {
            ...silentRequestConfig(),
            headers: { 'Idempotency-Key': key },
        })
        .then((response) => response.data);

export const getManagedField = (key: string, signal?: AbortSignal): Promise<ManagedFieldState> =>
    client
        .get<ManagedFieldState>(`${fieldRoute}/${encodeURIComponent(key)}`, {
            signal,
            ...silentRequestConfig(),
        })
        .then((response) => response.data);

export const previewProfileField = (
    key: string,
    patch: UpdateFieldInput,
    tokens: ConfigurationTokens,
    signal?: AbortSignal,
): Promise<FieldPreview> =>
    client
        .post<FieldPreview>(
            `${fieldRoute}/${encodeURIComponent(key)}/preview`,
            { ...patch, ...tokens },
            { signal, ...silentRequestConfig() },
        )
        .then((response) => response.data);

export const createProfileField = (
    input: CreateFieldInput,
    tokens: ConfigurationTokens,
    key: string,
): Promise<FieldCommandResult> =>
    client
        .post<FieldCommandResult>(
            fieldRoute,
            { ...input, ...tokens },
            { ...silentRequestConfig(), headers: { 'Idempotency-Key': key } },
        )
        .then((response) => response.data);

export const updateProfileField = (
    fieldKey: string,
    patch: UpdateFieldInput,
    tokens: ConfigurationTokens,
    impactToken: string,
    key: string,
): Promise<FieldCommandResult> =>
    client
        .put<FieldCommandResult>(
            `${fieldRoute}/${encodeURIComponent(fieldKey)}`,
            { ...patch, ...tokens, impact_token: impactToken },
            { ...silentRequestConfig(), headers: { 'Idempotency-Key': key } },
        )
        .then((response) => response.data);

export const getProfileManagement = (signal?: AbortSignal): Promise<ProfileManagementState> =>
    client
        .get<ProfileManagementState>('iarf/v1/admin/profile-fields', {
            signal,
            ...silentRequestConfig(),
        })
        .then((response) => response.data);

export const getRegistrationAdminState = (signal?: AbortSignal): Promise<RegistrationAdminState> =>
    client
        .get<RegistrationAdminState>(route, { signal, ...silentRequestConfig() })
        .then((response) => response.data);

export const previewRegistrationForm = (
    composition: FormComposition,
    tokens: ConfigurationTokens,
    signal?: AbortSignal,
): Promise<CompilationResult> =>
    client
        .post<CompilationResult>(
            `${route}/preview`,
            { composition, ...tokens },
            { signal, ...silentRequestConfig() },
        )
        .then((response) => response.data);

export const saveRegistrationDraft = (
    composition: FormComposition,
    tokens: ConfigurationTokens,
): Promise<FormCommandResult> =>
    client
        .put<FormCommandResult>(`${route}/draft`, { composition, ...tokens }, silentRequestConfig())
        .then((response) => response.data);

export const publishRegistrationForm = (tokens: ConfigurationTokens): Promise<FormCommandResult> =>
    client
        .post<FormCommandResult>(`${route}/publish`, tokens, silentRequestConfig())
        .then((response) => response.data);

export const restoreRegistrationForm = (
    revision: string,
    tokens: ConfigurationTokens,
): Promise<FormCommandResult> =>
    client
        .post<FormCommandResult>(`${route}/restore`, { revision, ...tokens }, silentRequestConfig())
        .then((response) => response.data);

export const setRegistrationEnabled = (
    enabled: boolean,
    tokens: ConfigurationTokens,
): Promise<FormCommandResult> =>
    client
        .post<FormCommandResult>(`${route}/enabled`, { enabled, ...tokens }, silentRequestConfig())
        .then((response) => response.data);
