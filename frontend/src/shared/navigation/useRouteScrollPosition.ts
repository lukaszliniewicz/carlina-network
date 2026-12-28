import { useEffect, useLayoutEffect, useRef } from 'react';
import { useLocation } from 'react-router';
import { courseScrollScope } from './courseScrollScope';

// The reader's place on each history entry, kept for this page view only. A step back returns
// to it once the page is tall enough again; a new page or a step forward starts at the top.
const positions = new Map<string, number>();
const MAX_POSITIONS = 200;
const RESTORE_WAIT_MS = 3000;
const STOP_RESTORE_ON = ['wheel', 'touchstart', 'keydown', 'pointerdown'] as const;

interface PendingRestore {
    active: boolean;
    stop: () => void;
}

function remember(key: string, y: number): void {
    positions.delete(key);
    positions.set(key, y);
    if (positions.size > MAX_POSITIONS) {
        const oldest = positions.keys().next().value;
        if (oldest !== undefined) positions.delete(oldest);
    }
}

function historyIndex(): number | null {
    const index = (window.history.state as { idx?: unknown } | null)?.idx;
    return typeof index === 'number' ? index : null;
}

function dialogIsOpen(): boolean {
    return Array.from(document.querySelectorAll('[aria-modal="true"]')).some(
        (node) => node.getClientRects().length > 0,
    );
}

/** Scrolls to `target` once the page is tall enough to reach it, then stops for good. */
function restoreWhenReady(target: number, onEnd: () => void): () => void {
    let open = true;
    const stop = () => {
        if (!open) return;
        open = false;
        observer.disconnect();
        window.clearTimeout(timer);
        for (const type of STOP_RESTORE_ON) window.removeEventListener(type, stop, true);
        onEnd();
    };
    const attempt = () => {
        if (!open) return;
        if (dialogIsOpen()) {
            stop();
            return;
        }
        if (document.documentElement.scrollHeight - window.innerHeight < target) return;
        window.scrollTo(0, target);
        stop();
    };
    const observer = new ResizeObserver(attempt);
    observer.observe(document.documentElement);
    for (const type of STOP_RESTORE_ON)
        window.addEventListener(type, stop, { capture: true, passive: true });
    const timer = window.setTimeout(stop, RESTORE_WAIT_MS);
    attempt();
    return stop;
}

/**
 * Keeps the scroll position per history entry. Pages scroll to the top when they change, as they
 * always have, except that a step back to a remembered entry restores its place instead.
 */
export function useRouteScrollPosition(appRoot: string, isAppPage: boolean): void {
    const location = useLocation();
    const keyRef = useRef(location.key);
    const stepBackRef = useRef(false);
    const indexRef = useRef<number | null>(historyIndex());
    const settlingRef = useRef(false);
    const restoreRef = useRef<PendingRestore | null>(null);
    const previousPathRef = useRef(location.pathname);

    // Runs before the page's effects: which entry is shown now, and whether the reader stepped back to it.
    useLayoutEffect(() => {
        const index = historyIndex();
        stepBackRef.current =
            index !== null && indexRef.current !== null && index < indexRef.current;
        indexRef.current = index;
        keyRef.current = location.key;
        // The previous page leaves the document in this commit, which can clamp the scroll position
        // and fire a scroll event before the next frame. That event does not describe this entry.
        settlingRef.current = true;
        const frame = window.requestAnimationFrame(() => {
            settlingRef.current = false;
        });
        return () => window.cancelAnimationFrame(frame);
    }, [location.key]);

    useEffect(() => {
        const onScroll = () => {
            if (!settlingRef.current && restoreRef.current === null)
                remember(keyRef.current, window.scrollY);
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, []);

    useEffect(() => {
        const previous = courseScrollScope(previousPathRef.current, appRoot);
        const current = courseScrollScope(location.pathname, appRoot);
        previousPathRef.current = location.pathname;

        restoreRef.current?.stop();
        restoreRef.current = null;
        if (!isAppPage || (current && current === previous)) return;

        const target =
            stepBackRef.current && !window.location.hash
                ? positions.get(keyRef.current)
                : undefined;
        if (target === undefined || dialogIsOpen()) {
            window.scrollTo(0, 0);
            return;
        }

        const pending: PendingRestore = { active: true, stop: () => undefined };
        pending.stop = restoreWhenReady(target, () => {
            pending.active = false;
            if (restoreRef.current === pending) restoreRef.current = null;
        });
        if (pending.active) restoreRef.current = pending;
    }, [appRoot, isAppPage, location.pathname]);
}
