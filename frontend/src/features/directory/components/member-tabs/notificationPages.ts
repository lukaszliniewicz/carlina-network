/** Read and unread notifications are listed together, newest first, each notification once. */

export type NotificationFilter = 'all' | 'unread';

export const NOTIFICATION_PAGE_SIZE = 20;

type DatedNotification = {
    id: number | string;
    date_notified?: string;
    date?: string;
    date_gmt?: string;
};

/** When a notification was made, or 0 when it has no usable date. */
export function notificationTime(note: DatedNotification): number {
    const raw = note.date_notified || note.date || note.date_gmt || '';
    const time = raw ? new Date(raw).getTime() : Number.NaN;
    return Number.isNaN(time) ? 0 : time;
}

/** Newest first; notifications made at the same time keep the later id first. */
export function compareNewestFirst(a: DatedNotification, b: DatedNotification): number {
    const timeDiff = notificationTime(b) - notificationTime(a);
    if (timeDiff !== 0) return timeDiff;
    return Number(b.id || 0) - Number(a.id || 0);
}

export function mergeNotificationPages<T extends DatedNotification>(pages: T[][]): T[] {
    const byId = new Map<string, T>();
    for (const page of pages) {
        for (const note of page) {
            const key = String(note.id);
            if (!byId.has(key)) byId.set(key, note);
        }
    }
    return [...byId.values()].sort(compareNewestFirst);
}
