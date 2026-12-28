import { useState, type SetStateAction } from 'react';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';

type Fields = Record<string, unknown>;
function same<T extends Fields>(a: T, b: T) {
    const keys = Object.keys(a);
    return (
        keys.length === Object.keys(b).length &&
        keys.every(
            (key) =>
                Object.is(a[key], b[key]) ||
                (typeof a[key] === 'object' &&
                    typeof b[key] === 'object' &&
                    JSON.stringify(a[key]) === JSON.stringify(b[key])),
        )
    );
}
/** Keep the observed source with the draft; incoming metadata may refresh clean values only. */
export function useMeetingEditorDraft<T extends Fields>(incoming: T) {
    const [state, setState] = useState({ source: incoming, draft: incoming });
    const dirty = !same(state.draft, state.source);
    if (!same(incoming, state.source) && (!dirty || same(incoming, state.draft)))
        setState({ source: incoming, draft: incoming });
    const conflict = dirty && !same(incoming, state.source) && !same(incoming, state.draft);
    // Edits that are not saved yet hold the page: a link, Back or a reload asks first.
    useUnsavedWork(dirty);
    return {
        draft: state.draft,
        setDraft: (draft: SetStateAction<T>) =>
            setState((current) => ({
                ...current,
                draft: typeof draft === 'function' ? draft(current.draft) : draft,
            })),
        conflict,
        reload: () => setState({ source: incoming, draft: incoming }),
    };
}
