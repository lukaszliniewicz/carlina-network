import type { AudienceEvent } from '@/api/lms/audience';

/** The same thing opened again within this time is the same visit. */
const SAME_VISIT_MS = 30 * 60 * 1000;
/** What the server takes in one request. */
const MAX_EVENTS = 20;

interface AudienceQueueOptions {
    send: (courseId: number, events: AudienceEvent[]) => Promise<unknown>;
    sendOnLeave: (courseId: number, events: AudienceEvent[]) => void;
    /** Calls back once, soon, so that events close together travel in one request. */
    schedule: (flush: () => void) => void;
    now?: () => number;
}

/**
 * Counts each thing once a visit and sends the counts together. A count that could not be sent
 * is let go: trying again later would only put it on the wrong day.
 */
export function createAudienceQueue({
    send,
    sendOnLeave,
    schedule,
    now = Date.now,
}: AudienceQueueOptions) {
    const countedAt = new Map<string, number>();
    const waiting = new Map<number, AudienceEvent[]>();
    let scheduled = false;

    const drain = (deliver: (courseId: number, events: AudienceEvent[]) => void) => {
        scheduled = false;
        const batches = [...waiting];
        waiting.clear();
        for (const [courseId, events] of batches)
            for (let at = 0; at < events.length; at += MAX_EVENTS)
                deliver(courseId, events.slice(at, at + MAX_EVENTS));
    };

    return {
        count(courseId: number, event: AudienceEvent) {
            if (!(courseId > 0) || !(event.id > 0)) return;
            const key = `${courseId}:${event.object}:${event.id}:${event.metric}`;
            const last = countedAt.get(key);
            if (last !== undefined && now() - last < SAME_VISIT_MS) return;
            countedAt.set(key, now());
            const events = waiting.get(courseId);
            if (events) events.push(event);
            else waiting.set(courseId, [event]);
            if (scheduled) return;
            scheduled = true;
            schedule(() => drain((id, batch) => void send(id, batch).catch(() => {})));
        },
        /** The page is going away: send what waits by the one way that still arrives. */
        leave() {
            if (waiting.size > 0) drain(sendOnLeave);
        },
    };
}
