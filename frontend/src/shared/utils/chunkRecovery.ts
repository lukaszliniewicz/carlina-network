const CHUNK_RELOAD_KEY = 'iarf:chunk-recovery-at';
const CHUNK_RELOAD_GUARD_MS = 60_000;
const CHUNK_HEALTHY_AFTER_MS = 15_000;
const CHUNK_RECOVERY_QUERY = '_iarf_chunk_recovery';
const STATIC_ASSET_CACHE = 'iarf-static-assets';

type LazyModule<T> = { default: T };
type VitePreloadErrorEvent = Event & { payload?: unknown };

let installed = false;
let speculativeLoads = 0;
let recoveryPromise: Promise<never> | null = null;
let userInitiatedRecoveryPromise: Promise<void> | null = null;

function toError(value: unknown): Error {
    if (value instanceof Error) return value;
    if (typeof value === 'string' && value.trim()) return new Error(value);
    return new Error('The application module could not be loaded.');
}

function errorText(value: unknown, componentStack = ''): string {
    const error = toError(value);
    return `${error.name}\n${error.message}\n${error.stack || ''}\n${componentStack}`;
}

export function isChunkLoadError(value: unknown, componentStack = ''): boolean {
    const text = errorText(value, componentStack);
    return [
        /ChunkLoadError/i,
        /Loading (?:CSS )?chunk [^\s]+ failed/i,
        /Failed to fetch dynamically imported module/i,
        /Importing a module script failed/i,
        /error loading dynamically imported module/i,
        /Failed to load module script/i,
        /Unable to preload CSS/i,
        /application module resolved without a default export/i,
        /Cannot read propert(?:y|ies) of undefined \(reading ['"]default['"]\)[\s\S]*\bLazy\b/i,
    ].some((pattern) => pattern.test(text));
}

function readReloadTime(): number {
    try {
        return Number(window.sessionStorage.getItem(CHUNK_RELOAD_KEY) || 0);
    } catch {
        return 0;
    }
}

function writeReloadTime(value: number): void {
    try {
        window.sessionStorage.setItem(CHUNK_RELOAD_KEY, String(value));
    } catch {
        // Storage can be disabled; the in-memory recovery promise still prevents a loop.
    }
}

function clearReloadTime(value: number): void {
    try {
        if (Number(window.sessionStorage.getItem(CHUNK_RELOAD_KEY) || 0) === value) {
            window.sessionStorage.removeItem(CHUNK_RELOAD_KEY);
        }
    } catch {
        // No action is needed when session storage is unavailable.
    }

    try {
        const url = new URL(window.location.href);
        if (url.searchParams.get(CHUNK_RECOVERY_QUERY) === String(value)) {
            url.searchParams.delete(CHUNK_RECOVERY_QUERY);
            window.history.replaceState(window.history.state, '', url);
        }
    } catch {
        // The recovery query is harmless if the History API is unavailable.
    }
}

function recoveryIsGuarded(now = Date.now()): boolean {
    const previousReload = readReloadTime();
    return previousReload > 0 && now - previousReload < CHUNK_RELOAD_GUARD_MS;
}

async function refreshApplicationCaches(): Promise<void> {
    const jobs: Promise<unknown>[] = [];

    if ('caches' in window) {
        jobs.push(window.caches.delete(STATIC_ASSET_CACHE));
    }

    if ('serviceWorker' in navigator) {
        jobs.push(
            navigator.serviceWorker.getRegistration('/').then(async (registration) => {
                registration?.waiting?.postMessage({ type: 'SKIP_WAITING' });
                await registration?.update();
            }),
        );
    }

    await Promise.allSettled(jobs);
}

function navigateToFreshApplication(recoveryAt: number): void {
    try {
        const url = new URL(window.location.href);
        url.searchParams.set(CHUNK_RECOVERY_QUERY, String(recoveryAt));
        window.location.replace(url.href);
    } catch {
        window.location.reload();
    }
}

function beginChunkRecovery(now = Date.now()): boolean {
    if (recoveryPromise) return true;
    if (recoveryIsGuarded(now)) return false;

    writeReloadTime(now);
    recoveryPromise = new Promise<never>(() => undefined);

    let navigationStarted = false;
    const navigate = () => {
        if (navigationStarted) return;
        navigationStarted = true;
        navigateToFreshApplication(now);
    };

    window.setTimeout(navigate, 2_000);
    void refreshApplicationCaches().finally(navigate);
    return true;
}

/**
 * A guarded automatic recovery deliberately stops short of another reload loop.
 * This explicit path is only invoked by a user's later retry action, so it may
 * clear the cached application shell and navigate once more with that consent.
 */
export function requestUserInitiatedChunkRecovery(now = Date.now()): boolean {
    if (typeof window === 'undefined' || userInitiatedRecoveryPromise) return false;

    writeReloadTime(now);
    let navigationStarted = false;
    const navigate = () => {
        if (navigationStarted) return;
        navigationStarted = true;
        navigateToFreshApplication(now);
    };
    window.setTimeout(navigate, 2_000);
    userInitiatedRecoveryPromise = refreshApplicationCaches().finally(navigate);
    return true;
}

/**
 * Keeps React suspended while one fresh application load is prepared. If that
 * fresh load also fails immediately, reject normally so the error boundary can
 * show a stable recovery action instead of entering a reload loop.
 */
export function recoverFromChunkError(value: unknown): Promise<never> {
    if (beginChunkRecovery()) return recoveryPromise as Promise<never>;
    return Promise.reject(toError(value));
}

export function loadChunkWithRecovery<T>(
    loader: () => Promise<LazyModule<T>>,
): Promise<LazyModule<T>> {
    return loader().then(
        (module) => {
            if (!module || module.default == null) {
                const error = new Error(
                    'The application module resolved without a default export.',
                );
                error.name = 'ChunkLoadError';
                return recoverFromChunkError(error);
            }
            return module;
        },
        (error: unknown) => {
            if (isChunkLoadError(error)) return recoverFromChunkError(error);
            throw error;
        },
    );
}

/**
 * Loads a module ahead of time. A failure stays without consequence: nobody has asked for the
 * page yet, so it must not reload the one being used. The real navigation loads it again, with
 * recovery.
 */
export async function loadChunkSpeculatively<T>(
    loader: () => Promise<LazyModule<T>>,
): Promise<LazyModule<T> | null> {
    speculativeLoads += 1;
    try {
        const module = await loader();
        return module?.default == null ? null : module;
    } catch {
        return null;
    } finally {
        speculativeLoads -= 1;
    }
}

export function installChunkRecovery(): void {
    if (installed || typeof window === 'undefined') return;
    installed = true;

    const existingReload = readReloadTime();
    if (existingReload > 0) {
        window.setTimeout(() => clearReloadTime(existingReload), CHUNK_HEALTHY_AFTER_MS);
    }

    window.addEventListener('vite:preloadError', (rawEvent) => {
        const event = rawEvent as VitePreloadErrorEvent;
        // The event does not say which import failed. Left alone, the error reaches its own
        // loader: a speculative one drops it, loadChunkWithRecovery recovers.
        if (speculativeLoads > 0 || !beginChunkRecovery()) return;

        // Vite resolves a failed preload as undefined when this event is cancelled.
        // loadChunkWithRecovery validates that result and keeps React suspended until
        // the clean navigation starts.
        event.preventDefault();
    });

    window.addEventListener('unhandledrejection', (event) => {
        if (!isChunkLoadError(event.reason) || !beginChunkRecovery()) return;
        event.preventDefault();
    });

    window.addEventListener('error', (event) => {
        if (isChunkLoadError(event.error, event.message)) beginChunkRecovery();
    });
}
