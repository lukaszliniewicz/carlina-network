import { useEffect, useRef } from 'react';

/**
 * Scrolls to the post a link names and rings it for a moment. It runs once for each highlighted post:
 * a refetch of the list, after a like or a reply, must not move the reader back to it. `ready` says
 * when the post can be on the page; the scroll waits for that.
 */
export default function useHighlightScroll(highlightId: number | undefined, ready: boolean): void {
    const scrolledRef = useRef<number | undefined>(undefined);

    useEffect(() => {
        if (!highlightId || !ready || scrolledRef.current === highlightId) return undefined;

        let removeHighlightTimer: number | null = null;
        const scrollTimer = window.setTimeout(() => {
            const el = document.getElementById(`activity-${highlightId}`);
            if (!el) return;
            scrolledRef.current = highlightId;
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            el.classList.add('ring-2', 'ring-primary');
            removeHighlightTimer = window.setTimeout(
                () => el.classList.remove('ring-2', 'ring-primary'),
                2000,
            );
        }, 500);

        return () => {
            window.clearTimeout(scrollTimer);
            if (removeHighlightTimer !== null) window.clearTimeout(removeHighlightTimer);
        };
    }, [highlightId, ready]);
}
