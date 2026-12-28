import { useEffect, useState } from 'react';

/** Keep keystrokes immediate while bounding requests from search fields. */
export function useDebouncedValue<T>(value: T, delayMs = 300): T {
    const [settledValue, setSettledValue] = useState(value);
    useEffect(() => {
        const timer = window.setTimeout(() => setSettledValue(value), delayMs);
        return () => window.clearTimeout(timer);
    }, [value, delayMs]);
    return settledValue;
}
