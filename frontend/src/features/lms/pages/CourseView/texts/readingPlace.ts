import { useEffect, type RefObject } from 'react';
import { useLocation, useNavigationType } from 'react-router';

/**
 * Where a reader was in a text when a recording time took them elsewhere: the index of that
 * recording time among the text's links, kept for the tab's session and used once, when they
 * come back to the same address with the browser's Back (or "Back to where I was"). The address
 * includes its query, so a place kept while reading in one language is not used in another.
 */
const storageKey = (address: string) => `iarf-reading-place:${address}`;

/** The address a place is kept under: path and query, as the reader sees them. */
export const readingAddress = (location: { pathname: string; search: string }) =>
    `${location.pathname}${location.search}`;

export const rememberReadingPlace = (address: string, index: number) => {
    try {
        window.sessionStorage.setItem(storageKey(address), String(index));
    } catch {
        // Without storage the reader comes back to the top, as before.
    }
};

const readReadingPlace = (address: string): number | null => {
    try {
        const value = window.sessionStorage.getItem(storageKey(address));
        return value !== null && /^\d{1,5}$/.test(value) ? Number(value) : null;
    } catch {
        return null;
    }
};

const forgetReadingPlace = (address: string) => {
    try {
        window.sessionStorage.removeItem(storageKey(address));
    } catch {
        // Nothing to forget.
    }
};

/** Recording times that lead somewhere, in document order. */
export const seekLinks = (body: HTMLElement | null): HTMLAnchorElement[] =>
    body ? Array.from(body.querySelectorAll<HTMLAnchorElement>('a[data-iarf-seek-plan]')) : [];

/**
 * On coming back, bring the recording time that was followed into view and focus it. Arriving any
 * other way (a link, not Back) forgets the place, so a later reload does not jump to it.
 */
export function useRestoreReadingPlace(body: RefObject<HTMLElement | null>, ready: boolean) {
    const address = readingAddress(useLocation());
    const navigationType = useNavigationType();
    useEffect(() => {
        if (navigationType !== 'POP') {
            forgetReadingPlace(address);
            return;
        }
        if (!ready) return;
        const index = readReadingPlace(address);
        if (index === null) return;
        // A frame later than the layout's scroll to the top on arriving from another view.
        const frame = window.requestAnimationFrame(() => {
            forgetReadingPlace(address);
            const link = seekLinks(body.current)[index];
            if (!link) return;
            link.scrollIntoView({ block: 'center' });
            link.focus({ preventScroll: true });
        });
        return () => window.cancelAnimationFrame(frame);
    }, [address, body, navigationType, ready]);
}
