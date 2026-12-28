/**
 * What a member has written and not yet sent, kept on this device.
 *
 * One entry per member, kind and place (`message`, `thread:12`), so that a closed window, a
 * crashed phone or an expired session does not cost the text. An entry goes when the text is
 * sent or discarded, when the member signs out, when somebody else signs in here, and after
 * two weeks. Nothing here throws: a browser that keeps nothing simply yields nothing.
 */

const PREFIX = 'iarf-draft:1:';
const KEEP_MS = 14 * 24 * 60 * 60 * 1000;

export type KeptDraft<T> = { value: T; keptAt: number };

const member = (): number => Number(window.IARF_Settings?.user_id || 0);
const keyOf = (kind: string, place: string) => `${PREFIX}${member()}:${kind}:${place}`;

function storedKeys(): string[] {
    const keys: string[] = [];
    for (let index = 0; index < window.localStorage.length; index += 1) {
        const key = window.localStorage.key(index);
        if (key?.startsWith(PREFIX)) keys.push(key);
    }
    return keys;
}

function keptAt(key: string): number {
    try {
        const entry = JSON.parse(window.localStorage.getItem(key) || '') as { keptAt?: unknown };
        return Number(entry.keptAt) || 0;
    } catch {
        return 0;
    }
}

/** The draft as `read` accepts it, or null. `read` gets whatever was stored, perhaps by an older release. */
export function readDraft<T>(
    kind: string,
    place: string,
    read: (stored: unknown) => T | null,
): KeptDraft<T> | null {
    if (member() <= 0) return null;
    try {
        const raw = window.localStorage.getItem(keyOf(kind, place));
        if (!raw) return null;
        const entry = JSON.parse(raw) as { keptAt?: unknown; value?: unknown };
        const at = Number(entry.keptAt) || 0;
        const value = Date.now() - at < KEEP_MS ? read(entry.value) : null;
        if (value !== null) return { value, keptAt: at };
        window.localStorage.removeItem(keyOf(kind, place));
    } catch {
        // Unreadable or not available: there is no draft.
    }
    return null;
}

/** Whether the draft is really kept. */
export function keepDraft(kind: string, place: string, value: unknown): boolean {
    if (member() <= 0) return false;
    const entry = JSON.stringify({ keptAt: Date.now(), value });
    try {
        window.localStorage.setItem(keyOf(kind, place), entry);
        return true;
    } catch {
        // Full: the oldest draft gives way to the text being written now.
    }
    try {
        const own = keyOf(kind, place);
        const [oldest] = storedKeys()
            .filter((key) => key !== own)
            .sort((a, b) => keptAt(a) - keptAt(b));
        if (!oldest) return false;
        window.localStorage.removeItem(oldest);
        window.localStorage.setItem(own, entry);
        return true;
    } catch {
        return false;
    }
}

export function dropDraft(kind: string, place: string): void {
    try {
        window.localStorage.removeItem(keyOf(kind, place));
    } catch {
        // Nothing was kept.
    }
}

/** Removes the drafts for which `goes` is true. */
function removeDrafts(goes: (key: string) => boolean): void {
    try {
        storedKeys()
            .filter(goes)
            .forEach((key) => window.localStorage.removeItem(key));
    } catch {
        // Nothing was kept.
    }
}

/** On signing out. */
export const dropAllDrafts = (): void => removeDrafts(() => true);

/**
 * When a page opens: what is too old, and what belongs to somebody else. A page without a
 * member removes nobody's text, because an expired session looks the same until its member is back.
 */
export function tidyDrafts(currentMember: number): void {
    removeDrafts((key) => {
        const owner = Number(key.slice(PREFIX.length).split(':', 1)[0]);
        if (currentMember > 0 && owner !== currentMember) return true;
        return Date.now() - keptAt(key) >= KEEP_MS;
    });
}
