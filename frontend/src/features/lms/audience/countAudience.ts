import {
    postAudienceEvents,
    postAudienceEventsOnLeave,
    type AudienceEvent,
} from '@/api/lms/audience';
import { createAudienceQueue } from './audienceQueue';

const queue = createAudienceQueue({
    send: postAudienceEvents,
    sendOnLeave: postAudienceEventsOnLeave,
    schedule: (flush) => {
        window.setTimeout(flush, 1000);
    },
});

let listening = false;

/** Counts an opened page, a file or a step of a recording. See docs/AUDIENCE_STATISTICS.md. */
export const countAudience = (courseId: number, event: AudienceEvent): void => {
    if (!listening) {
        listening = true;
        window.addEventListener('pagehide', () => queue.leave());
    }
    queue.count(courseId, event);
};

/** Calls back once the page has been in view for a moment. Returns how to call it off. */
export const whenSeen = (onSeen: () => void, dwellMs = 1500): (() => void) => {
    let timer = 0;
    const watch = () => {
        window.clearTimeout(timer);
        if (document.visibilityState !== 'visible') return;
        timer = window.setTimeout(() => {
            document.removeEventListener('visibilitychange', watch);
            onSeen();
        }, dwellMs);
    };
    document.addEventListener('visibilitychange', watch);
    watch();
    return () => {
        window.clearTimeout(timer);
        document.removeEventListener('visibilitychange', watch);
    };
};
