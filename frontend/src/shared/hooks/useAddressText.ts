import { useEffect, useEffectEvent, useState } from 'react';

/**
 * The text of a search box that is kept in the page's address. The box holds what is typed at once; the address
 * follows when the typing pauses. A box that shows the address itself mixes up fast typing, because the router
 * updates the address a moment later than the letters come. When the address changes by other means (Back, a
 * cleared search), the box follows it.
 */
export function useAddressText(inAddress: string, keep: (text: string) => void, delayMs = 300) {
    const [text, setText] = useState(inAddress);
    const [kept, setKept] = useState(inAddress);
    const [seen, setSeen] = useState(inAddress);
    if (seen !== inAddress) {
        setSeen(inAddress);
        if (inAddress !== kept) {
            setKept(inAddress);
            setText(inAddress);
        }
    }

    const settle = useEffectEvent(() => {
        setKept(text);
        keep(text);
    });
    useEffect(() => {
        if (text === kept) return;
        const timer = window.setTimeout(settle, delayMs);
        return () => window.clearTimeout(timer);
    }, [text, kept, delayMs]);

    return [text, setText] as const;
}
