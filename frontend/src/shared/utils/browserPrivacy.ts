import { dropAllDrafts, tidyDrafts } from '@/shared/drafts/draftStore';
import { COURSE_DEVICE_DRAFT_PREFIX, LEARNER_PLACE_PREFIX } from './courseDeviceKeys.ts';

const USER_BOUNDARY_KEY = 'iarf-network-browser-user-v1';
/** The last person signed in here. The boundary above reads 0 while nobody is signed in, so this key keeps who it was. */
const LAST_SIGNED_IN_KEY = 'iarf-network-last-signed-in-v1';
const PRIVATE_SESSION_KEYS = ['iarf-network-shell-notifications-preview-v1'];

export { COURSE_DEVICE_DRAFT_PREFIX, LEARNER_PLACE_PREFIX } from './courseDeviceKeys.ts';
const COURSE_DEVICE_PREFIXES = [COURSE_DEVICE_DRAFT_PREFIX, LEARNER_PLACE_PREFIX];

// The Library keeps the books a member opens in Cache Storage, one cache per
// person, indexed in localStorage. These prefixes are pinned on both sides
// (free_library_typescript `readerBookCacheScope.ts`); change them together.
export const LIBRARY_BOOK_CACHE_PREFIX = 'free-library-books-';
export const LIBRARY_BOOK_INDEX_PREFIX = 'freeLibraryBookCache:';

/**
 * Remove every person's Library book copies. The index keys go first and
 * synchronously: without its index the Library never reads a cache, even if a
 * navigation interrupts the asynchronous cache deletion that follows.
 */
async function clearLibraryBookCaches(): Promise<void> {
    try {
        const indexKeys: string[] = [];
        for (let index = 0; index < window.localStorage.length; index++) {
            const key = window.localStorage.key(index);
            if (key?.startsWith(LIBRARY_BOOK_INDEX_PREFIX)) indexKeys.push(key);
        }
        indexKeys.forEach((key) => window.localStorage.removeItem(key));
    } catch {
        // Storage can be unavailable in hardened or private browsing contexts.
    }

    try {
        if (typeof caches === 'undefined') return;
        const names = await caches.keys();
        await Promise.all(
            names
                .filter((name) => name.startsWith(LIBRARY_BOOK_CACHE_PREFIX))
                .map((name) => caches.delete(name)),
        );
    } catch {
        // Without the Cache API nothing was stored.
    }
}

/** Remove the keys of local or session storage that start with one of the prefixes. */
function removeKeysWithPrefixes(
    name: 'localStorage' | 'sessionStorage',
    prefixes: readonly string[],
): void {
    try {
        const storage = window[name];
        const keys: string[] = [];
        for (let index = 0; index < storage.length; index++) {
            const key = storage.key(index);
            if (key !== null && prefixes.some((prefix) => key.startsWith(prefix))) keys.push(key);
        }
        keys.forEach((key) => storage.removeItem(key));
    } catch {
        // Storage can be unavailable in hardened or private browsing contexts.
    }
}

/** Whether a Library book index belongs to anyone but `user` (`0` is nobody, the Library's `public`). */
function holdsAnotherPersonsBooks(user: string): boolean {
    const own = user === '0' ? 'public' : user;
    for (let index = 0; index < window.localStorage.length; index++) {
        const key = window.localStorage.key(index);
        if (key?.startsWith(LIBRARY_BOOK_INDEX_PREFIX) && !key.endsWith(`:${own}`)) return true;
    }
    return false;
}

/** Remove the unsaved course texts and learner places kept on this device. */
export function clearCourseDeviceState(): void {
    removeKeysWithPrefixes('localStorage', COURSE_DEVICE_PREFIXES);
    removeKeysWithPrefixes('sessionStorage', COURSE_DEVICE_PREFIXES);
}

/** On signing out: also what the member was still writing, and the course texts and places. */
export async function clearOnSignOut(): Promise<void> {
    dropAllDrafts();
    clearCourseDeviceState();
    await clearPrivateBrowserState();
}

export async function clearPrivateBrowserState(): Promise<void> {
    for (const key of PRIVATE_SESSION_KEYS) {
        try {
            window.sessionStorage.removeItem(key);
        } catch {
            // Storage can be unavailable in hardened or private browsing contexts.
        }
    }

    const libraryBooks = clearLibraryBookCaches();

    // `ready` never settles where no worker is registered, so the worker is told
    // whenever it is ready and this function settles with the Library cleanup.
    void (async () => {
        try {
            const registration = await navigator.serviceWorker?.ready;
            registration?.active?.postMessage({ type: 'IARF_CLEAR_PRIVATE_CACHES' });
        } catch {
            // Cache cleanup is best effort; the worker also purges legacy caches on activation.
        }
    })();

    await libraryBooks;
}

/** The last person signed in here, or null when none is known or storage refuses. */
function lastSignedInUser(): string | null {
    try {
        return window.localStorage.getItem(LAST_SIGNED_IN_KEY);
    } catch {
        return null;
    }
}

function rememberSignedInUser(user: string): void {
    try {
        window.localStorage.setItem(LAST_SIGNED_IN_KEY, user);
    } catch {
        // Without the record the course texts stay, which is the safe side.
    }
}

export function syncBrowserUserBoundary(userId: number | string | null | undefined): void {
    const nextUser = String(Number(userId || 0));
    tidyDrafts(Number(nextUser));

    try {
        const previousUser = window.localStorage.getItem(USER_BOUNDARY_KEY);
        if (previousUser !== null && previousUser !== nextUser) {
            void clearPrivateBrowserState();
        } else if (previousUser === null && holdsAnotherPersonsBooks(nextUser)) {
            // Nobody was recorded here yet, but the Library kept books for someone else.
            void clearLibraryBookCaches();
        }
        window.localStorage.setItem(USER_BOUNDARY_KEY, nextUser);
    } catch {
        // The service-worker activation cleanup still protects legacy caches.
    }
    // The course texts and places go only when a different person signs in. A page for
    // nobody, a session that ran out, or a first load with nobody known keeps them.
    if (nextUser === '0') return;
    const lastSignedIn = lastSignedInUser();
    if (lastSignedIn !== null && lastSignedIn !== nextUser) clearCourseDeviceState();
    rememberSignedInUser(nextUser);
}
