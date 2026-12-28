import { useLayoutEffect } from 'react';

type LockedStyle = 'overflow' | 'overscrollBehavior';

type DocumentScrollSnapshot = {
    html: Record<LockedStyle, string>;
    body: Record<LockedStyle, string>;
};

let activeLocks = 0;
let snapshot: DocumentScrollSnapshot | null = null;

const readStyles = (element: HTMLElement): Record<LockedStyle, string> => ({
    overflow: element.style.overflow,
    overscrollBehavior: element.style.overscrollBehavior,
});

const restoreStyles = (element: HTMLElement, styles: Record<LockedStyle, string>) => {
    element.style.overflow = styles.overflow;
    element.style.overscrollBehavior = styles.overscrollBehavior;
};

const acquireDocumentScrollLock = () => {
    const html = document.documentElement;
    const body = document.body;

    if (activeLocks === 0) {
        snapshot = {
            html: readStyles(html),
            body: readStyles(body),
        };
        html.style.overflow = 'hidden';
        html.style.overscrollBehavior = 'none';
        body.style.overflow = 'hidden';
        body.style.overscrollBehavior = 'none';
    }
    activeLocks += 1;

    let released = false;
    return () => {
        if (released) return;
        released = true;
        activeLocks = Math.max(0, activeLocks - 1);
        if (activeLocks !== 0 || !snapshot) return;

        restoreStyles(html, snapshot.html);
        restoreStyles(body, snapshot.body);
        snapshot = null;
    };
};

/**
 * Locks the document viewport while a full-screen application surface owns
 * scrolling. Chromium scrolls the root element on these WordPress pages, so a
 * body-only lock leaves a redundant browser scrollbar visible.
 */
export default function useDocumentScrollLock(enabled = true) {
    useLayoutEffect(() => {
        if (!enabled || typeof document === 'undefined' || !document.body) return undefined;
        return acquireDocumentScrollLock();
    }, [enabled]);
}
