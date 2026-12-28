import { useEffect, RefObject } from 'react';
import api from '@/api';
import { silentRequestConfig } from '@/api/client';

const queue = new Set<string | number>();
let flushTimeout: ReturnType<typeof window.setTimeout> | null = null;

const flushQueue = () => {
    if (queue.size === 0) return;
    const ids = Array.from(queue);
    queue.clear();

    // The server takes 50 at a time.
    for (let at = 0; at < ids.length; at += 50)
        api.post(
            'iarf/v1/analytics/impressions',
            { ids: ids.slice(at, at + 50) },
            silentRequestConfig(),
        ).catch(() => {});
};

const scheduleFlush = () => {
    if (flushTimeout !== null) return;

    flushTimeout = window.setTimeout(() => {
        flushTimeout = null;
        flushQueue();
    }, 5000);
};

export default function useImpressions(
    ref: RefObject<HTMLElement | null>,
    id: string | number | undefined,
): void {
    useEffect(() => {
        if (!id || !ref.current) return;

        const observer = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    queue.add(id);
                    scheduleFlush();

                    observer.disconnect();
                }
            },
            { threshold: 0.5 },
        );

        observer.observe(ref.current);

        return () => observer.disconnect();
    }, [ref, id]);
}
