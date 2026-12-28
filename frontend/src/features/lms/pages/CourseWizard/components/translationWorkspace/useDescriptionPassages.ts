import { useState } from 'react';
import { passagesOf, withPassage } from './translationPassages';

/**
 * The editors' passages of one description (`owner` names course, item and language), split
 * when it is opened or when it changes from outside, and joined again on each edit.
 */
export function useDescriptionPassages(
    owner: string,
    description: string,
    onChange: (description: string) => void,
) {
    const [state, setState] = useState(() => passagesOf(owner, description));
    let passages = state;
    if (state.owner !== owner || state.value !== description) {
        passages = passagesOf(owner, description, state);
        setState(passages);
    }
    const update = (index: number, html: string) => {
        const next = withPassage(passages, index, html);
        setState(next);
        onChange(next.value);
    };
    return [passages, update] as const;
}
