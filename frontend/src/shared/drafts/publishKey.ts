/**
 * The Idempotency-Key of one unsent post or reply. It belongs to the draft: the same text sent
 * again (after a timeout, a reload or a closed window) carries the same key, so the server answers
 * a request that already went through with its first response instead of publishing again.
 * A changed request gets a new key; the server refuses a reused key with different input.
 */

export interface PublishKey {
    /** The request body the key was made for, as it is sent. */
    signature: string;
    key: string;
}

export interface RandomSource {
    randomUUID?: () => string;
    getRandomValues?: (bytes: Uint8Array) => Uint8Array;
}

const KEY_PATTERN = /^[A-Za-z0-9_.:-]{16,128}$/;

const fallbackKey = (): string => {
    const entropy = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
    return `publish-${entropy}`
        .replace(/[^A-Za-z0-9_.:-]/g, '')
        .slice(0, 128)
        .padEnd(16, '0');
};

/** A key the server accepts: a UUID where the browser makes one, random bytes otherwise. Never throws. */
export function createPublishKey(source: RandomSource | undefined = globalThis.crypto): string {
    try {
        const uuid = source?.randomUUID?.();
        if (uuid && KEY_PATTERN.test(uuid)) return uuid;
    } catch {
        // Fall through to the next source of randomness.
    }
    try {
        const bytes = source?.getRandomValues?.(new Uint8Array(24));
        const key = bytes
            ? Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
            : '';
        if (KEY_PATTERN.test(key)) return key;
    } catch {
        // Fall through to the compatibility fallback.
    }
    return fallbackKey();
}

/** The retained key while the request is the same; otherwise a new key for the request. */
export function publishKeyFor(
    signature: string,
    retained: PublishKey | null,
    create: () => string = () => createPublishKey(),
): PublishKey {
    if (retained?.signature === signature) return retained;
    return { signature, key: create() };
}
