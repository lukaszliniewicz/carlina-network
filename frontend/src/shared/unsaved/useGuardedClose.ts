import { confirmLeaving } from './unsavedWork';
import { useUnsavedWork } from './useUnsavedWork';

/** For a dialog: holds its unsaved work, and returns a close that asks first while there is any. */
export function useGuardedClose(unsaved: boolean, onClose: () => void): () => Promise<void> {
    useUnsavedWork(unsaved);
    return async () => {
        if (!unsaved || (await confirmLeaving())) onClose();
    };
}
