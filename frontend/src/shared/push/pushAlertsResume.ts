/**
 * Alerts that come back when a member signs in again. When this browser had alerts
 * on for a member who signs out, only that member's user id is kept here. The next
 * time the member is signed in on this browser, and the browser still allows
 * notifications, alerts are registered again without a prompt or a notice.
 */

/** Holds the user id only. Clearing private browser state does not remove it. */
export const PUSH_RESUME_KEY = 'iarf-network-push-resume-user';

type MarkStorage = Pick<Storage, 'getItem' | 'removeItem' | 'setItem'>;

/** What a resume attempt did with the mark. */
export type PushResumeOutcome =
    | 'none' // No mark: alerts were not on for a member who signed out here.
    | 'waiting' // Nobody, or a member whose account cannot use alerts, is signed in. The mark stays.
    | 'dropped' // Another member signed in, or notifications are no longer granted. The mark goes.
    | 'repeat' // Already tried during this page load.
    | 'registered' // Registered again. The mark goes.
    | 'refused' // The server refused the registration. The mark goes.
    | 'unfinished'; // No answer, or the browser could not finish. The mark stays for a later load.

export interface PushResumeInput {
    /** The member signed in now, or 0 when nobody is. */
    userId: number;
    /** Whether that member's account may use alerts. */
    eligible: boolean;
    /** The browser's notification permission; undefined where notifications are unsupported. */
    permission: string | undefined;
}

export type PushResume = (
    input: PushResumeInput,
    storage?: MarkStorage,
) => Promise<PushResumeOutcome>;

/** The browser's storage when none is given. Reading it can throw in hardened browsers. */
function browserStorage(given?: MarkStorage): MarkStorage | undefined {
    if (given) return given;
    try {
        return window.localStorage;
    } catch {
        return undefined;
    }
}

export function rememberBrowserAlerts(userId: number, storage?: MarkStorage): void {
    const target = browserStorage(storage);
    if (!target || !(userId > 0)) return;
    try {
        target.setItem(PUSH_RESUME_KEY, String(userId));
    } catch {
        // Where storage is unavailable, nothing is remembered.
    }
}

export function forgetBrowserAlerts(storage?: MarkStorage): void {
    try {
        browserStorage(storage)?.removeItem(PUSH_RESUME_KEY);
    } catch {
        // Nothing to forget where storage is unavailable.
    }
}

function readMark(storage: MarkStorage): number | null {
    try {
        const userId = Number(storage.getItem(PUSH_RESUME_KEY));
        return userId > 0 ? userId : null;
    } catch {
        return null;
    }
}

/**
 * Whether a failed registration was answered by the server, as opposed to lost on
 * the way or failed in the browser. A server answer ends the attempt for good.
 */
export function isServerRefusal(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) return false;
    if ('refused' in error && error.refused === true) return true;
    return 'response' in error && Boolean(error.response);
}

/**
 * The resume step for one page load. `register` registers this browser quietly and
 * rejects when the server refuses or cannot be reached. The step tries at most once
 * per instance, so a page that starts twice does not register twice.
 */
export function createPushResume(register: () => Promise<unknown>): PushResume {
    let attempted = false;
    return async (input, storage) => {
        const target = browserStorage(storage);
        const mark = target ? readMark(target) : null;
        if (!target || mark === null) return 'none';
        if (input.userId <= 0) return 'waiting';
        if (mark !== input.userId) {
            forgetBrowserAlerts(target);
            return 'dropped';
        }
        if (attempted) return 'repeat';
        if (!input.eligible) return 'waiting';
        if (input.permission !== 'granted') {
            forgetBrowserAlerts(target);
            return 'dropped';
        }
        attempted = true;
        try {
            if (!(await register())) return 'unfinished';
        } catch (error) {
            if (!isServerRefusal(error)) return 'unfinished';
            forgetBrowserAlerts(target);
            return 'refused';
        }
        forgetBrowserAlerts(target);
        return 'registered';
    };
}
