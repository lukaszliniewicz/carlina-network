import { useSyncExternalStore } from 'react';

const snapshot = () => new Date().toDateString();
const subscribe = (notify: () => void) => {
    let timer: ReturnType<typeof setTimeout>;
    const refresh = () => {
        clearTimeout(timer);
        notify();
        const now = new Date();
        const midnight = new Date(now);
        midnight.setHours(24, 0, 0, 0);
        timer = setTimeout(refresh, midnight.getTime() - now.getTime() + 1);
    };
    refresh();
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    return () => {
        clearTimeout(timer);
        window.removeEventListener('focus', refresh);
        document.removeEventListener('visibilitychange', refresh);
    };
};

/** The local calendar is an external clock, rather than an impure render input. */
export function useChatCalendarDay() {
    return useSyncExternalStore(subscribe, snapshot);
}
