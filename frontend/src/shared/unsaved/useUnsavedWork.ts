import { useEffect, useRef } from 'react';
import { holdUnsavedWork, type UnsavedWork } from './unsavedWork';

/** Holds this editor's work as unsaved while `unsaved` is true. */
export function useUnsavedWork(unsaved: boolean, work: UnsavedWork = {}): void {
    const latestRef = useRef(work);
    useEffect(() => {
        latestRef.current = work;
    });
    const asksItself = Boolean(work.confirmLeave);
    const addressMoves = Boolean(work.addressMoves);
    useEffect(() => {
        if (!unsaved) return undefined;
        return holdUnsavedWork({
            ...(asksItself
                ? { confirmLeave: async () => (await latestRef.current.confirmLeave?.()) ?? true }
                : {}),
            ...(addressMoves ? { addressMoves } : {}),
            onLeave: () => latestRef.current.onLeave?.(),
        });
    }, [addressMoves, asksItself, unsaved]);
}
