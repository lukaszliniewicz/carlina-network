import {
    useCallback,
    useEffect,
    useRef,
    useState,
    type MouseEvent,
    type PointerEvent,
} from 'react';

const STORAGE_KEY = 'iarf.sidebar.navigation.v1';
type Point = { x: number; y: number };

function readPending(): { settling: boolean; pointer: Point | null } {
    try {
        const stored = window.sessionStorage.getItem(STORAGE_KEY);
        if (!stored) return { settling: false, pointer: null };
        const point = JSON.parse(stored) as Partial<Point> | null;
        return {
            settling: true,
            pointer:
                Number.isFinite(point?.x) && Number.isFinite(point?.y) ? (point as Point) : null,
        };
    } catch {
        return { settling: false, pointer: null };
    }
}

/**
 * Keeps the rail narrow after a link in it was followed, on this page or the next one, until the
 * pointer really moves: a page change alone can look like leaving and entering the rail.
 */
export function useHoverSettling(routeKey: string) {
    const [pending] = useState(readPending);
    const pointerRef = useRef(pending.pointer);
    const [settling, setSettling] = useState(pending.settling);

    useEffect(() => {
        try {
            window.sessionStorage.removeItem(STORAGE_KEY);
        } catch {
            // Navigation still works when browser storage is blocked.
        }
    }, [routeKey]);

    useEffect(() => {
        if (!settling) return undefined;
        const resume = (event: globalThis.PointerEvent) => {
            const from = pointerRef.current;
            if (from && Math.hypot(event.clientX - from.x, event.clientY - from.y) < 4) return;
            setSettling(false);
        };
        document.addEventListener('pointermove', resume);
        return () => document.removeEventListener('pointermove', resume);
    }, [settling]);

    const settle = useCallback(() => {
        setSettling(true);
        try {
            window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(pointerRef.current));
        } catch {
            // This page can still narrow the rail.
        }
    }, []);

    const track = useCallback((event: PointerEvent | MouseEvent) => {
        pointerRef.current = { x: event.clientX, y: event.clientY };
    }, []);

    return { settling, settle, track };
}
