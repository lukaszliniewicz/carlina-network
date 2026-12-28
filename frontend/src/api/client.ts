import type { LocaleContext } from '../shared/appearance/boundary';
import type { NetworkIdentity } from '../shared/utils/networkIdentity.ts';
import axios, { AxiosError, type AxiosInstance, type InternalAxiosRequestConfig } from 'axios';
import { isRestApiRequest, withRestLocale } from './restLocale.ts';
import {
    currentSessionKey,
    isExpiredKeyAnswer,
    rememberSessionKey,
    renewSessionKey,
    type RenewalOutcome,
} from './sessionKey.ts';

declare global {
    interface Window {
        IARF_Settings?: {
            root?: string;
            nonce?: string;
            /** Where WordPress gives a signed-in member a new REST nonce. */
            nonce_url?: string;
            app_root?: string;
            /** The largest file one upload accepts, in bytes. */
            upload_max_bytes?: number;
            identity?: NetworkIdentity;
            base_path?: string;
            user_id?: number;
            user_avatar?: string;
            user_name?: string;
            user_slug?: string;
            login_url?: string;
            home_url?: string;
            register_url?: string;
            /** False while no published form and no WordPress sign-up take visitors, so no sign-up link is shown. */
            sign_up_offered?: boolean;
            guide_url?: string;
            logout_url?: string;
            current_page_edit_link?: string;
            /** The calendar's category screen, where this user may add categories. Empty otherwise. */
            calendar_categories_url?: string;
            library_page_url?: string;
            /** The public events page the site sets. Empty when it has none. */
            events_page_url?: string;
            /** The address visitors give to, which the course catalogue links to. Empty when the site takes no donations. */
            donation_url?: string;
            approval_status?: string;
            /** A member in their first month, with first steps still to offer. */
            first_steps?: boolean | '1' | '';
            address_confirmation?: {
                state: 'unconfirmed';
                result: '' | 'sent' | 'limited' | 'failed';
                resend: { url: string; action: string; nonce: string };
            } | null;
            profile_completion_required?: boolean;
            google_identity?: { enabled: boolean; start_url: string; logo_url: string };
            support_contact?: { email: string; label: string } | null;
            is_site_admin?: boolean;
            is_lms_instructor?: boolean;
            has_community_tours?: boolean;
            has_free_library?: boolean;
            has_pandatask?: boolean;
            socket_url?: string;
            search_fallback_url?: string;
            free_library_activity_css_url?: string;
            activity_upload_accept?: string;
            activity_upload_max_mb?: number | string;
            feed_image_style?: string;
            vapid_public_key?: string;
            initial_groups?: Array<{
                id: number | string;
                name: string;
                link: string;
                avatar?: string;
            }>;
            initial_bookmarks?: Array<{
                id: number;
                url: string;
                title: string;
                created: number;
            }>;
            locale?: string;
            localeContext?: LocaleContext;
            site_locale?: string;
            interface_language?: string;
            content_language?: string | null;
            prefixed_catalogue?: boolean;
            content_language_control?: string;
            functional_storage_consent?: { name: string; version: string; key: string } | [] | null;
            public_content_languages?: string[];
            interface_languages?: Array<{ value: string; label: string }>;
            source_language?: string;
            activity_translation_enabled?: boolean | '1' | '';
            event_languages?: {
                default: string;
                languages: Array<{ code: string; name: string }>;
            } | null;
            translations?: {
                workbench_url: string;
                /** Whether this person may review translations here (the provider's own rule). */
                reviewer?: boolean;
            };
            text_direction?: 'ltr' | 'rtl';
            timezone?: string;
            device_timezone?: string;
            capabilities?: {
                account_state?: string;
                policy_version?: string;
                actions?: Record<
                    string,
                    {
                        allowed: boolean;
                        reason: string;
                        policy_version: string;
                    }
                >;
            };
        };
    }
}

const settings = window.IARF_Settings || { root: 'http://localhost/wp-json/', nonce: '' };
const DEFAULT_API_TIMEOUT_MS = 20 * 1000;

/**
 * Background polling (e.g. publication status) surfaces its state inline, so a
 * global toast per failed poll would be noise. Requests marked silent skip the
 * `iarf-api-failure` broadcast while still rejecting for inline handling.
 */
export const IARF_SILENT_REQUEST_HEADER = 'X-IARF-Silent';

export type IarfSilentRequestConfig = {
    iarfSilent?: boolean;
    timeout?: number;
};

/** Multipart/resumable uploads report progress and reconcile server-side, so the default API timeout must not abort them. */
export const UPLOAD_REQUEST_TIMEOUT_MS = 0;

/** Provider verification and private archival can take several HTTP round trips. */
export const PROVIDER_MEDIA_TIMEOUT_MS = 120 * 1000;

/** Publication polls run every few seconds; bound each attempt well below the default timeout to avoid overlapping piles. */
export const PUBLICATION_POLL_TIMEOUT_MS = 15 * 1000;

export const silentRequestConfig = (
    timeout?: number,
): IarfSilentRequestConfig & { headers: Record<string, string> } => ({
    iarfSilent: true,
    ...(timeout !== undefined ? { timeout } : {}),
    headers: { [IARF_SILENT_REQUEST_HEADER]: '1' },
});

const isSilentRequest = (config: unknown): boolean => {
    if (!config || typeof config !== 'object') return false;
    const candidate = config as {
        iarfSilent?: boolean;
        headers?: { get?: (name: string) => unknown } & Record<string, unknown>;
    };
    if (candidate.iarfSilent === true) return true;
    try {
        const headers = candidate.headers;
        if (typeof headers?.get === 'function')
            return String(headers.get(IARF_SILENT_REQUEST_HEADER) || '') === '1';
        return (
            String(
                (headers as Record<string, unknown> | undefined)?.[IARF_SILENT_REQUEST_HEADER] ||
                    '',
            ) === '1'
        );
    } catch {
        return false;
    }
};

const NONCE_HEADER = 'X-WP-Nonce';

const client: AxiosInstance = axios.create({ baseURL: settings.root });
// Axios would otherwise fill in its own default (no timeout) before the interceptor runs, and the interceptor
// could not tell that from a timeout a caller asked for.
client.defaults.timeout = undefined;

const mutationMethods = new Set(['post', 'put', 'patch', 'delete']);

const isFormBody = (data: unknown): boolean =>
    typeof FormData !== 'undefined' && data instanceof FormData;

function createIdempotencyKey(): string {
    if (typeof globalThis.crypto?.randomUUID === 'function') {
        return globalThis.crypto.randomUUID();
    }
    if (typeof globalThis.crypto?.getRandomValues !== 'function') {
        throw new Error('Secure idempotency-key generation is unavailable.');
    }
    const bytes = new Uint8Array(24);
    globalThis.crypto.getRandomValues(bytes);
    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

client.interceptors.request.use((config) => {
    if (isRestApiRequest(config.url, config.baseURL)) {
        config.params = withRestLocale(config.params);
        const key = currentSessionKey();
        if (key) config.headers.set(NONCE_HEADER, key);
        else config.headers.delete(NONCE_HEADER);
    }
    // An upload lasts as long as its transfer and the server's own copy to Drive, so only a timeout the caller set limits it.
    if (config.timeout === undefined) {
        config.timeout = isFormBody(config.data)
            ? UPLOAD_REQUEST_TIMEOUT_MS
            : DEFAULT_API_TIMEOUT_MS;
    }
    const method = String(config.method || 'get').toLowerCase();
    if (!mutationMethods.has(method)) return config;
    const existing = config.headers.get('Idempotency-Key');
    if (!existing) {
        config.headers.set('Idempotency-Key', createIdempotencyKey());
    }
    return config;
});

export type IarfApiFailureKind =
    'offline' | 'timeout' | 'cancelled' | 'session' | 'approval' | 'forbidden' | 'http' | 'unknown';

export type IarfApiFailure = {
    kind: IarfApiFailureKind;
    status: number;
    requestId: string;
    retryable: boolean;
    operation?: 'message_count' | 'learning_events';
    /** Another account is signed in on this browser now, so the page's member has changed. */
    memberChanged?: true;
};

type IarfAxiosError = AxiosError & {
    iarf?: IarfApiFailure;
};

/** A request that has already been sent again with a renewed key is not sent a third time. */
type RenewableRequest = InternalAxiosRequestConfig & { iarfKeyRenewed?: boolean };

/**
 * Whether a refusal reports an account state other than the one the page was
 * loaded with. A pending account refused as pending has not changed, so its
 * expected refusals stay with the calling view; a suspension, or an approved
 * account that is pending again, asks for a reload.
 */
function approvalStateChanged(error: IarfAxiosError): boolean {
    const code = String((error.response?.data as { code?: unknown } | undefined)?.code || '');
    const loadedState = String(settings.approval_status || 'approved');
    if (code === 'pending_approval') return loadedState !== 'pending';
    if (code === 'account_suspended') return ['approved', 'pending'].includes(loadedState);
    return false;
}

function classifyApiFailure(error: IarfAxiosError, renewal?: RenewalOutcome): IarfApiFailure {
    const status = Number(error.response?.status || 0);
    const code = String(error.code || '').toUpperCase();
    // Classify known background operations without exposing URLs or query tokens.
    const path = String(error.config?.url || '').split(/[?#]/, 1)[0];
    const operation = path.endsWith('iarf/v1/messages/unread-count')
        ? 'message_count'
        : /iarf-lms\/v1\/courses\/\d+\/learning-events\/batch$/.test(path)
          ? 'learning_events'
          : undefined;
    const requestId = String(
        error.response?.headers?.['x-request-id'] ||
            error.response?.headers?.['x-correlation-id'] ||
            '',
    );

    let kind: IarfApiFailureKind = 'unknown';
    if (
        (typeof navigator !== 'undefined' && navigator.onLine === false) ||
        code === 'ERR_NETWORK'
    ) {
        kind = 'offline';
    } else if (code === 'ECONNABORTED' || code === 'ETIMEDOUT') {
        kind = 'timeout';
    } else if (axios.isCancel(error) || code === 'ERR_CANCELED') {
        kind = 'cancelled';
    } else if (
        Number(settings.user_id) > 0 &&
        (status === 401 || renewal === 'signed_out' || renewal === 'other_member')
    ) {
        kind = 'session';
    } else if (renewal === 'unavailable') {
        // Neither a refusal nor the end of the session: the server could not be asked.
        kind = 'http';
    } else if (status === 403 && approvalStateChanged(error)) {
        kind = 'approval';
    } else if (status === 403) {
        kind = 'forbidden';
    } else if (status >= 400) {
        kind = 'http';
    }

    return {
        kind,
        status,
        requestId,
        retryable:
            kind === 'offline' || kind === 'timeout' || status >= 500 || renewal === 'unavailable',
        ...(operation ? { operation } : {}),
        ...(renewal === 'other_member' ? { memberChanged: true as const } : {}),
    };
}

/**
 * Bookkeeping the page does not need. Ad blockers commonly cancel "analytics" URLs, which
 * looks like a network error; such a failure must never tell the member they are offline.
 */
const BOOKKEEPING_PATHS = [/iarf\/v1\/analytics\//, /iarf\/v1\/members\/me\/device-timezone$/];
const isBookkeepingRequest = (config: unknown): boolean => {
    const url = String((config as { url?: unknown } | undefined)?.url || '').split(/[?#]/, 1)[0];
    return BOOKKEEPING_PATHS.some((pattern) => pattern.test(url));
};

client.interceptors.response.use(
    (response) => {
        if (isRestApiRequest(response.config.url, response.config.baseURL))
            rememberSessionKey(response.headers?.['x-wp-nonce']);
        return response;
    },
    async (error: IarfAxiosError) => {
        const request = error.config as RenewableRequest | undefined;
        let renewal: RenewalOutcome | undefined;
        if (
            request &&
            !request.iarfKeyRenewed &&
            isExpiredKeyAnswer(Number(error.response?.status || 0), error.response?.data)
        ) {
            renewal = await renewSessionKey(String(request.headers.get(NONCE_HEADER) || ''));
            // WordPress refused the request before anything ran, so it is safe to send again.
            if (renewal === 'renewed') {
                request.iarfKeyRenewed = true;
                return client.request(request);
            }
        }
        const failure = classifyApiFailure(error, renewal);
        error.iarf = failure;
        const background = isSilentRequest(error.config) || isBookkeepingRequest(error.config);

        if (
            typeof window !== 'undefined' &&
            ['offline', 'timeout', 'session', 'approval'].includes(failure.kind) &&
            !(background && ['offline', 'timeout'].includes(failure.kind))
        ) {
            window.dispatchEvent(new CustomEvent('iarf-api-failure', { detail: failure }));
        }

        return Promise.reject(error);
    },
);

export function getApiFailure(error: unknown): IarfApiFailure {
    if (error && typeof error === 'object' && 'iarf' in error) {
        return (error as IarfAxiosError).iarf || classifyApiFailure(error as IarfAxiosError);
    }
    return {
        kind: 'unknown',
        status: 0,
        requestId: '',
        retryable: false,
    };
}

export default client;
