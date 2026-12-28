import client, { silentRequestConfig } from './client';

/** A member's own sign-in address; a new address stays pending until it is confirmed by email. */
export interface AccountState {
    email: string;
    pending_email: string | null;
    pending_expires_at: string | null;
}
export interface AccountChange {
    email: string;
    password?: string;
    current_password?: string;
    cancel_pending_email?: boolean;
}
export interface AccountChangeResult {
    success: true;
    email: string;
    pending_email: string | null;
    password_changed: boolean;
}

const route = (memberId: number) => `iarf/v1/members/${memberId}/account`;

export const getAccount = (memberId: number, signal?: AbortSignal) =>
    client
        .get<AccountState>(route(memberId), { signal, ...silentRequestConfig() })
        .then((r) => r.data);

export const changeAccount = (memberId: number, body: AccountChange) =>
    client
        .post<AccountChangeResult>(route(memberId), body, silentRequestConfig())
        .then((r) => r.data);

/** The token from the link sent to the new address; only the signed-in member can confirm it. */
export const confirmAccountEmail = (memberId: number, token: string) =>
    client
        .post<AccountChangeResult>(
            route(memberId),
            { confirm_email_token: token },
            silentRequestConfig(),
        )
        .then((r) => r.data);
