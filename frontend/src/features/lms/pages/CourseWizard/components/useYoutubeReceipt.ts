import { useCallback, useMemo, useSyncExternalStore } from 'react';
import {
    parseYoutubeReceipt,
    YOUTUBE_RECEIPT_EVENT,
    type PendingYoutubeUpload,
} from './youtubeUploadReceipt';

const storedText = (key: string): string | null => {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
};

/** The receipt under this key, followed as it changes here or in another tab. */
export function useYoutubeReceipt(key: string): PendingYoutubeUpload | null {
    const subscribe = useCallback((notify: () => void) => {
        window.addEventListener(YOUTUBE_RECEIPT_EVENT, notify);
        window.addEventListener('storage', notify);
        return () => {
            window.removeEventListener(YOUTUBE_RECEIPT_EVENT, notify);
            window.removeEventListener('storage', notify);
        };
    }, []);
    const raw = useSyncExternalStore(
        subscribe,
        () => storedText(key),
        () => null,
    );
    return useMemo(() => parseYoutubeReceipt(raw), [raw]);
}
