import { useEffect, useState } from 'react';

/**
 * The current time for meeting labels ("Live now", "in 25 minutes", Join from thirty minutes
 * before): refreshed every half minute and whenever the page becomes visible again, so a tab
 * left open overnight is right the moment it is looked at.
 */
export function useNow(intervalMs = 30_000): number {
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        const tick = () => setNow(Date.now());
        const timer = window.setInterval(tick, intervalMs);
        const onVisible = () => {
            if (document.visibilityState === 'visible') tick();
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [intervalMs]);
    return now;
}
