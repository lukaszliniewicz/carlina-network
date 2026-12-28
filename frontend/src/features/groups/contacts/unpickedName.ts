import { useState } from 'react';

/**
 * A name typed into a picker and not yet picked. The picker reports what is typed, and a save is
 * refused while something is: the typed name would otherwise be dropped without a word.
 */
export function useUnpickedName(message: string) {
    const [typed, setTyped] = useState('');
    const [error, setError] = useState('');
    return {
        /** Props for the picker: what is typed, and the sentence once a save has been refused. */
        pickerProps: {
            onTypedChange: (value: string) => {
                setTyped(value);
                setError('');
            },
            error: error || undefined,
        },
        /** Refuses the save while a name is typed and not picked. Returns false when it refuses. */
        allows(): boolean {
            if (!typed.trim()) return true;
            setError(message);
            return false;
        },
    };
}
