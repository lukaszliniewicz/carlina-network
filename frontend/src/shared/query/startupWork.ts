export const STARTUP_QUIET_MS = 250;
export const STARTUP_MAX_WAIT_MS = 8000;

/**
 * Wait through lazy-route and query loading, including a short quiet interval.
 * The deadline also admits auxiliary work on routes that never settle.
 */
export function scheduleStartupWork(
    isBusy: () => boolean,
    callback: () => void,
    { quietMs = STARTUP_QUIET_MS, maxWaitMs = STARTUP_MAX_WAIT_MS } = {},
) {
    const started = Date.now();
    let quietSince: number | null = null;
    let timer: ReturnType<typeof setTimeout>;
    let cancelled = false;
    const check = () => {
        if (cancelled) return;
        const now = Date.now();
        if (isBusy()) quietSince = null;
        else quietSince ??= now;
        if (now - started >= maxWaitMs || (quietSince !== null && now - quietSince >= quietMs)) {
            callback();
            return;
        }
        timer = setTimeout(check, Math.min(100, maxWaitMs - (now - started)));
    };
    timer = setTimeout(check, 0);
    return () => {
        cancelled = true;
        clearTimeout(timer);
    };
}
