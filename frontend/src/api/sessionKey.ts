/**
 * The key WordPress wants with every signed-in request (its REST nonce). It lasts between
 * twelve and twenty-four hours, so a page left open has to renew it: from the fresh key that
 * comes with each answer, or by asking for one when the old one is refused.
 */

/** `other_member`: another account is signed in on this browser, so the page's own session has ended. */
export type RenewalOutcome = 'renewed' | 'signed_out' | 'other_member' | 'unavailable';

const HEADER = 'X-WP-Nonce';
const EXPIRED = 'rest_cookie_invalid_nonce';
const ASK_TIMEOUT_MS = 10_000;

type KeySettings = {
    root?: string;
    nonce?: string;
    nonce_url?: string;
    user_id?: number | string;
};
// The search dialog also works on pages of the site that do not carry the app's settings.
const settings = (): KeySettings =>
    window.IARF_Settings ||
    (window as Window & { IARF_Search_Settings?: KeySettings }).IARF_Search_Settings ||
    {};
const isKey = (value: unknown): value is string =>
    typeof value === 'string' && /^[a-z0-9]{10}$/i.test(value);

export const currentSessionKey = (): string => String(settings().nonce || '');

/** Keeps the key an answer brought along. */
export function rememberSessionKey(value: unknown): void {
    if (isKey(value)) settings().nonce = value;
}

export const isExpiredKeyAnswer = (status: number, body: unknown): boolean =>
    status === 403 && (body as { code?: unknown } | null | undefined)?.code === EXPIRED;

async function askForKey(): Promise<RenewalOutcome> {
    const member = Number(settings().user_id || 0);
    if (member <= 0) {
        // A visitor needs no key; an old one from a stored page is worse than none.
        settings().nonce = '';
        return 'renewed';
    }
    try {
        const answer = await fetch(
            settings().nonce_url || '/wp-admin/admin-ajax.php?action=rest-nonce',
            {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: AbortSignal.timeout(ASK_TIMEOUT_MS),
            },
        );
        const key = (await answer.text()).trim();
        // WordPress answers 400 to somebody who is not signed in.
        if (answer.status === 400 || (answer.ok && !isKey(key))) return 'signed_out';
        if (!answer.ok) return 'unavailable';

        // Another account may have signed in here since. What this page holds is not theirs to send.
        const who = await fetch(
            new URL('iarf/v1/me', new URL(settings().root || '/wp-json/', window.location.href)),
            {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json', [HEADER]: key },
                signal: AbortSignal.timeout(ASK_TIMEOUT_MS),
            },
        );
        if (who.status === 401 || who.status === 403) return 'signed_out';
        if (!who.ok) return 'unavailable';
        const actor = (await who.json()) as { id?: unknown } | null;
        if (Number(actor?.id || 0) !== member) return 'other_member';

        rememberSessionKey(key);
        return 'renewed';
    } catch {
        return 'unavailable';
    }
}

let asking: Promise<RenewalOutcome> | null = null;

/** Asks for a new key, once for all the requests that were refused together. */
export function renewSessionKey(refused: string): Promise<RenewalOutcome> {
    // Another request brought a newer key while this one was on its way.
    if (refused && currentSessionKey() !== refused) return Promise.resolve('renewed');
    asking ??= askForKey().finally(() => {
        asking = null;
    });
    return asking;
}

/** `fetch` for the parts of a page that work without the app's own client. */
export async function fetchWithSessionKey(
    input: string | URL,
    init: RequestInit = {},
): Promise<Response> {
    const send = () => {
        const headers = new Headers(init.headers);
        const key = currentSessionKey();
        if (key) headers.set(HEADER, key);
        return fetch(input, { credentials: 'same-origin', ...init, headers });
    };
    const sentWith = currentSessionKey();
    const answer = await send();
    if (answer.ok) rememberSessionKey(answer.headers.get(HEADER));
    if (answer.status !== 403) return answer;
    const body: unknown = await answer
        .clone()
        .json()
        .catch(() => null);
    if (!isExpiredKeyAnswer(answer.status, body)) return answer;
    return (await renewSessionKey(sentWith)) === 'renewed' ? send() : answer;
}
