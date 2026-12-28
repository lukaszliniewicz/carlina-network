import { useCallback, useEffect, useRef } from 'react';
import { dropDraft, keepDraft } from './draftStore';

const WRITE_AFTER_MS = 400;

/**
 * Keeps `value` on this device while it is being written: shortly after a change, and at once
 * when the page is hidden or the editor closes. `null` means there is nothing to keep and
 * removes the draft.
 *
 * `forget` is for the moment after sending or discarding: it removes the draft and keeps the
 * closing editor from writing the old text again. `flush` writes what is pending at once, for an
 * editor that closes while it stays mounted and may reopen before the delayed write.
 */
export function useDraftKeeper(
    kind: string,
    place: string,
    value: unknown,
): { forget: () => void; flush: () => void } {
    const text = value === null || value === undefined ? null : JSON.stringify(value);
    const latestRef = useRef({ kind, place, text });
    /** What the store holds; the text an editor opens with is not written back unchanged. */
    const writtenRef = useRef(text);

    const write = useCallback(() => {
        const now = latestRef.current;
        if (now.text === writtenRef.current) return;
        if (now.text === null) dropDraft(now.kind, now.place);
        else keepDraft(now.kind, now.place, JSON.parse(now.text));
        writtenRef.current = now.text;
    }, []);

    useEffect(() => {
        const moved = latestRef.current.kind !== kind || latestRef.current.place !== place;
        if (moved) {
            write();
            writtenRef.current = text;
        }
        latestRef.current = { kind, place, text };
        const timer = window.setTimeout(write, WRITE_AFTER_MS);
        return () => window.clearTimeout(timer);
    }, [kind, place, text, write]);

    useEffect(() => {
        const onHide = () => {
            if (document.visibilityState === 'hidden') write();
        };
        // A phone may end a hidden page without another event.
        document.addEventListener('visibilitychange', onHide);
        window.addEventListener('pagehide', write);
        return () => {
            document.removeEventListener('visibilitychange', onHide);
            window.removeEventListener('pagehide', write);
            write();
        };
    }, [write]);

    const forget = useCallback(() => {
        dropDraft(latestRef.current.kind, latestRef.current.place);
        writtenRef.current = latestRef.current.text;
    }, []);
    return { forget, flush: write };
}
