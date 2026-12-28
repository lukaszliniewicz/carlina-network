import client, { silentRequestConfig } from './client';
import type { CompiledRegistrationSchema, FieldValue } from '@/features/directory/fields/schema';
import { __ } from '@/shared/i18n/wordpress';

export interface CompletionContext {
    schema: CompiledRegistrationSchema | null;
    answers: Record<string, FieldValue>;
    context_revision: string;
    catalogue_revision: string;
    native_signature: string;
}
export interface IdentitySession extends Omit<CompletionContext, 'context_revision'> {
    phase:
        | 'authorization'
        | 'exchanging'
        | 'enrollment'
        | 'submitting'
        | 'completion'
        | 'completing'
        | 'email_challenge'
        | 'finished'
        | 'failed';
    context_revision: string | null;
    connected: boolean;
    /** The email challenge proves an existing account's address before Google is connected to it. */
    existing_account: boolean;
    csrf_nonce: string;
    identity: { email: string; display_name: string } | null;
    approval_mode: 'manual' | 'automatic' | null;
}
export interface IdentitySubmission {
    answers: Record<string, FieldValue>;
    context_revision: string;
}
type Outcome = { success?: boolean; outcome?: string; redirect_url?: string };
const route = 'iarf/v1/identity/google';
export const getIdentitySession = (signal?: AbortSignal) =>
    client
        .get<IdentitySession>(`${route}/session`, { signal, ...silentRequestConfig() })
        .then((r) => r.data);
export const getLocalCompletion = (signal?: AbortSignal) =>
    client
        .get<CompletionContext>('iarf/v1/profile-completion', { signal, ...silentRequestConfig() })
        .then((r) => r.data);
export const submitIdentityProfile = (
    operation: 'enroll' | 'complete' | 'local',
    body: IdentitySubmission,
    nonce: string,
) =>
    client
        .post<Outcome>(
            operation === 'local' ? 'iarf/v1/profile-completion' : `${route}/${operation}`,
            body,
            { ...silentRequestConfig(), headers: { 'X-Network-Identity-Nonce': nonce } },
        )
        .then((r) => r.data);
export const sendIdentityEmail = (nonce: string) =>
    client
        .post<{ success: true }>(
            `${route}/send-email`,
            {},
            { ...silentRequestConfig(), headers: { 'X-Network-Identity-Nonce': nonce } },
        )
        .then((r) => r.data);
export const changeIdentityConnection = (
    operation: 'link' | 'unlink',
    password: string,
    nonce: string,
) =>
    client
        .post<Outcome>(
            `${route}/${operation}`,
            { password },
            { ...silentRequestConfig(), headers: { 'X-Network-Identity-Nonce': nonce } },
        )
        .then((r) => r.data);

/**
 * The start link, naming the page's language so the form after Google reads in it. Only a
 * language-prefixed page names one; the server keeps it when it is launched.
 */
export function googleStartUrl(startUrl: string, language: string): string {
    if (!language) return startUrl;
    try {
        const url = new URL(startUrl, window.location.origin);
        url.searchParams.set('lang', language);
        return url.toString();
    } catch {
        return startUrl;
    }
}

/** Only fixed server destinations or Google's authorization endpoint may navigate. */
export function navigateIdentity(url: string | undefined, provider = false) {
    if (!url) throw new Error(__('The sign-in destination is unavailable.', 'iarf-network'));
    const target = new URL(url, location.origin);
    const local = target.origin === location.origin && !target.username && !target.password;
    const google =
        provider &&
        target.protocol === 'https:' &&
        target.hostname === 'accounts.google.com' &&
        !target.username &&
        !target.password &&
        target.pathname === '/o/oauth2/v2/auth';
    if (!local && !google)
        throw new Error(__('The sign-in destination is unavailable.', 'iarf-network'));
    window.location.assign(target.href);
}
