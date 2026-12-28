import client, { silentRequestConfig } from './client';
import type { ConfigurationTokens } from './profileManagement';
import type {
    DirectoryAdminState,
    DirectoryAnswers,
    DirectoryComposition,
    DirectoryPage,
    DirectoryPreview,
    DirectorySchema,
    DirectorySort,
} from '@/shared/members/directoryModels';

export const getDirectorySchema = (signal?: AbortSignal): Promise<DirectorySchema> =>
    client
        .get<DirectorySchema>('iarf/v1/directory/schema', { signal, ...silentRequestConfig() })
        .then((response) => response.data);

export const getDirectoryMembers = (
    params: {
        page: number;
        per_page: number;
        sort?: DirectorySort;
        search?: string;
        member_type?: string;
        filters: DirectoryAnswers;
        include?: 'schema';
    },
    signal?: AbortSignal,
): Promise<DirectoryPage> =>
    client
        .get<DirectoryPage>('iarf/v1/directory/members', {
            params,
            signal,
            ...silentRequestConfig(),
        })
        .then((response) => response.data);

export const getDirectorySettings = (signal?: AbortSignal): Promise<DirectoryAdminState> =>
    client
        .get<DirectoryAdminState>('iarf/v1/admin/directory', { signal, ...silentRequestConfig() })
        .then((response) => response.data);

export const previewDirectorySettings = (
    composition: DirectoryComposition,
    tokens: ConfigurationTokens,
    signal?: AbortSignal,
): Promise<DirectoryPreview> =>
    client
        .post<DirectoryPreview>(
            'iarf/v1/admin/directory/preview',
            { composition, ...tokens },
            { signal, ...silentRequestConfig() },
        )
        .then((response) => response.data);

export const saveDirectorySettings = (
    composition: DirectoryComposition,
    tokens: ConfigurationTokens,
    impactToken: string,
    key: string,
): Promise<DirectoryAdminState & { success: true }> =>
    client
        .put<DirectoryAdminState & { success: true }>(
            'iarf/v1/admin/directory',
            { composition, ...tokens, impact_token: impactToken },
            { ...silentRequestConfig(), headers: { 'Idempotency-Key': key } },
        )
        .then((response) => response.data);
