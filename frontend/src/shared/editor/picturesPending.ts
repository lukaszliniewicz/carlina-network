import { useSyncExternalStore } from 'react';

// Kept apart from the uploads themselves: the forms that ask load their editor later, and only when it is needed.
let running = 0;
const listeners = new Set<() => void>();
export const countPictures = (change: 1 | -1) => {
    running += change;
    listeners.forEach((listener) => listener());
};
const subscribe = (listener: () => void) => {
    listeners.add(listener);
    return () => listeners.delete(listener);
};

/** Whether a picture for a text is still on its way. Whoever saves such a text waits for it. */
export const usePicturesPending = (): boolean => useSyncExternalStore(subscribe, () => running > 0);
