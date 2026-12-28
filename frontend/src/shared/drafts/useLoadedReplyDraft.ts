import { useEffect, useEffectEvent, useState } from 'react';
import { readDraft } from './draftStore';
import { readReplyDraft, type ReplyDraft } from './replyDraft';

/**
 * Brings the kept reply into a view once the view is on screen. The reply form and the Focus
 * view take turns: the one that closes writes its text as it unmounts, so the one that opens
 * must read after that write, which a read while rendering would miss.
 */
export function useLoadedReplyDraft(
    place: string,
    apply: (draft: ReplyDraft) => void,
): readonly [number | null, (keptAt: number | null) => void] {
    const [keptAt, setKeptAt] = useState<number | null>(null);
    const applyDraft = useEffectEvent(apply);
    useEffect(() => {
        const kept = readDraft('reply', place, readReplyDraft);
        if (!kept) return;
        applyDraft(kept.value);
        // The kept draft is read from this device, which is outside React's state.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setKeptAt(kept.keptAt);
    }, [place]);
    return [keptAt, setKeptAt] as const;
}
