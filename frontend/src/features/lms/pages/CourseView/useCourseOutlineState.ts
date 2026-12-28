import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { useLocation } from 'react-router';
import { showUnitStart } from './unitPageModel';
import { seekStartFromSearch } from './texts/textIndex';

// From 1024 px the outline sits beside the page; below it opens from "Contents" (6.2).
const WIDE_OUTLINE = '(min-width: 1024px)';
const subscribeWideOutline = (onChange: () => void) => {
    const query = window.matchMedia(WIDE_OUTLINE);
    query.addEventListener('change', onChange);
    return () => query.removeEventListener('change', onChange);
};
const wideOutlineNow = () => window.matchMedia(WIDE_OUTLINE).matches;

/**
 * How the content tab's outline stands. The page keeps it, so that another tab and back, or
 * another language loading, finds the outline as it was left.
 */
export function useCourseOutlineState(openedUnit: string | null) {
    const location = useLocation();
    const [expandedParents, setExpandedParents] = useState<Record<string, boolean>>({});
    // The outline's sheet below 1024 px (lessons plan 6.2), open on the page it was opened on.
    const [contentsOpenOn, setContentsOpenOn] = useState<string | null>(null);
    const contentsOpen = contentsOpenOn === location.pathname;
    // With a unit open the outline lists its sections (P11); "All sessions" shows the whole list
    // for that visit only (the location's key): any move, even back to the same unit by a link,
    // shows the contents again, while Back to that visit finds the list as it was left.
    const [outlineListOn, setOutlineListOn] = useState<string | null>(null);
    const wideOutline = useSyncExternalStore(subscribeWideOutline, wideOutlineNow, () => true);

    // A move to another unit shows it from its start, below the banner the reader has already
    // seen. The page moves only when that start has been scrolled past: with the banner or the
    // tabs in view it stays where it is. A recording time (?t=) or an anchor places the page
    // itself, and so does the first unit.
    const openedUnitRef = useRef<string | null>(null);
    useEffect(() => {
        const previous = openedUnitRef.current;
        openedUnitRef.current = openedUnit;
        if (previous === null || openedUnit === null || previous === openedUnit) return;
        if (seekStartFromSearch(location.search) !== null || location.hash) return;
        showUnitStart();
    }, [openedUnit, location.search, location.hash]);
    // From 1024 px the outline scrolls in its own box: bring the open unit into view there when
    // one opens, as the phone's sheet does, so a long course's later sessions are within reach.
    // Only the box moves, never the page.
    const outlineRef = useRef<HTMLElement>(null);
    useEffect(() => {
        const box = outlineRef.current;
        if (!wideOutline || !box || openedUnit === null) return;
        const row = box.querySelector<HTMLElement>('[aria-current="page"]');
        if (!row) return;
        const outer = box.getBoundingClientRect();
        const inner = row.getBoundingClientRect();
        if (inner.top >= outer.top && inner.bottom <= outer.bottom) return;
        box.scrollTop += inner.top - outer.top - (outer.height - inner.height) / 3;
    }, [openedUnit, wideOutline, outlineListOn]);

    return {
        expandedParents,
        setExpandedParents,
        contentsOpen,
        setContentsOpenOn,
        outlineListOn,
        setOutlineListOn,
        wideOutline,
        outlineRef,
    };
}

export type CourseOutlineState = ReturnType<typeof useCourseOutlineState>;
