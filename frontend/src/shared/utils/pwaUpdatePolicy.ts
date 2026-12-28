// Shared rules for the PWA update toast. The React hook and the plain
// fallback client in service-worker-client.js must agree on the
// dismissed-build storage key and the build-id request protocol, or the two
// toasts can disagree about whether a build was already dismissed. The
// contract test pins the literal key and message types in both files.

export const PWA_UPDATE_DISMISSED_BUILD_KEY = 'iarf-pwa-update-dismissed-build-v1';
export const PWA_BUILD_ID_REQUEST_TYPE = 'IARF_GET_BUILD_ID';
export const PWA_BUILD_ID_RESPONSE_TYPE = 'IARF_BUILD_ID';

export interface PWABuildIdWorker {
    scriptURL: string;
    postMessage(message: unknown, transfer?: Transferable[]): void;
}

type StorageLike = Pick<Storage, 'getItem' | 'setItem'>;

function defaultStorage(): StorageLike | null {
    try {
        return typeof window === 'undefined' ? null : window.localStorage;
    } catch {
        return null;
    }
}

export function readDismissedPWABuildId(
    storage: StorageLike | null = defaultStorage(),
): string | null {
    if (!storage) return null;
    try {
        return storage.getItem(PWA_UPDATE_DISMISSED_BUILD_KEY);
    } catch {
        return null;
    }
}

export function isPWABuildDismissed(
    buildId: string,
    storage: StorageLike | null = defaultStorage(),
): boolean {
    return Boolean(buildId) && readDismissedPWABuildId(storage) === buildId;
}

export function rememberDismissedPWABuild(
    buildId: string,
    storage: StorageLike | null = defaultStorage(),
): void {
    if (!storage || !buildId) return;
    try {
        storage.setItem(PWA_UPDATE_DISMISSED_BUILD_KEY, buildId);
    } catch {
        // Storage can be unavailable (private mode, quota); the prompt then
        // simply behaves as if nothing was dismissed yet.
    }
}

let buildIdRequestSequence = 0;

/**
 * Ask a waiting or active worker for its build identity. Workers built
 * before this protocol never answer, so the script URL is the fallback
 * identity: it is stable per worker file and still separates the legacy
 * versioned registrations from the plain one.
 */
export function requestPWABuildId(worker: PWABuildIdWorker, timeoutMs = 1500): Promise<string> {
    const fallback = worker.scriptURL || 'unknown-worker';

    if (typeof MessageChannel === 'undefined') {
        return Promise.resolve(fallback);
    }

    return new Promise<string>((resolve) => {
        let settled = false;
        let channel: MessageChannel;

        const finish = (buildId: string) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            try {
                channel.port1.close();
            } catch {
                // The port may already be closed after a transfer.
            }
            resolve(buildId || fallback);
        };

        const timer = setTimeout(() => finish(''), timeoutMs);

        try {
            channel = new MessageChannel();
        } catch {
            clearTimeout(timer);
            resolve(fallback);
            return;
        }

        buildIdRequestSequence += 1;
        const requestId = `iarf-pwa-build-${Date.now()}-${buildIdRequestSequence}`;
        channel.port1.onmessage = (event) => {
            const data = event.data as {
                type?: unknown;
                requestId?: unknown;
                buildId?: unknown;
            } | null;
            if (
                data?.type === PWA_BUILD_ID_RESPONSE_TYPE &&
                (data.requestId === requestId || data.requestId == null) &&
                typeof data.buildId === 'string' &&
                data.buildId
            ) {
                finish(data.buildId);
            }
        };

        try {
            worker.postMessage({ type: PWA_BUILD_ID_REQUEST_TYPE, requestId }, [channel.port2]);
        } catch {
            finish('');
        }
    });
}
