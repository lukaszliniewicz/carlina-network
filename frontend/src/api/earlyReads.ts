import { withRestLocale } from './restLocale.ts';

/**
 * Reads started before the app's own code has arrived.
 *
 * A course page used to ask for its course only once every script was in: seven seconds into the
 * page on a slow phone. `early.ts` starts the same reads as soon as the page is parsed, and the
 * app takes the answers here. Both sides build the address with the same code, so a read is never
 * made twice; one that failed, or that nothing took in time, is simply made again by the app.
 */
const LIFETIME_MS = 30_000;
const TIMEOUT_MS = 20_000;

export type ReadParams = Record<string, string | number | boolean | undefined>;

const reads = new Map<string, { startedAt: number; answer: Promise<unknown> }>();

const addressOf = (path: string, params: ReadParams = {}): string => {
    const root = new URL(window.IARF_Settings?.root || '/wp-json/', window.location.href);
    const address = new URL(path, root);
    const query = Object.entries(withRestLocale(params)).filter(([, value]) => value !== undefined);
    for (const [name, value] of query.sort(([a], [b]) => a.localeCompare(b)))
        address.searchParams.set(name, String(value));
    return address.href;
};

/** Ask now, as the signed-in member or as a visitor, exactly as the app would. */
export function startEarlyRead<T>(path: string, params?: ReadParams): Promise<T> {
    const address = addressOf(path, params);
    const nonce = window.IARF_Settings?.nonce;
    const answer = fetch(address, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(nonce ? { 'X-WP-Nonce': nonce } : {}) },
        signal: AbortSignal.timeout(TIMEOUT_MS),
    }).then((response) => {
        if (!response.ok) throw new Error(`Early read: ${response.status}`);
        return response.json() as Promise<T>;
    });
    // The app asks again itself, and reports what it finds.
    answer.catch(() => undefined);
    reads.set(address, { startedAt: Date.now(), answer });
    return answer;
}

/** The answer to a read already under way, once; otherwise `ask`. */
export function readEarly<T>(
    path: string,
    params: ReadParams | undefined,
    ask: () => Promise<T>,
): Promise<T> {
    if (reads.size === 0) return ask();
    const address = addressOf(path, params);
    const early = reads.get(address);
    reads.delete(address);
    if (!early || Date.now() - early.startedAt > LIFETIME_MS) return ask();
    return (early.answer as Promise<T>).catch(ask);
}
