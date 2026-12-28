/** How much time an attempt has left, in the bands the learner is told about. */
export type TimeBand = 'open' | 'five' | 'one' | 'ended';

const ONE_MINUTE_MS = 60_000;

/** Open until five minutes remain, then "five", then "one" in the last minute, and "ended" at zero. */
export function timeBand(remainingMs: number): TimeBand {
    if (remainingMs <= 0) return 'ended';
    if (remainingMs <= ONE_MINUTE_MS) return 'one';
    if (remainingMs <= 5 * ONE_MINUTE_MS) return 'five';
    return 'open';
}

/**
 * The server's clock minus this device's clock, from the time in a reply and the moment the reply
 * was read. Zero when the reply has no usable time, so this device's own clock is used.
 */
export function serverClockOffset(serverNow: string | null | undefined, readAt: number): number {
    const parsed = Date.parse(serverNow ?? '');
    return Number.isNaN(parsed) ? 0 : parsed - readAt;
}

/** How a time limit ended for one attempt: 'sending' while the answers are sent, 'failed' when they could not be, 'closed' once the server holds the attempt. */
export type TimeEnd = { key: string; phase: 'sending' | 'failed' | 'closed'; lostWords: boolean };

/** One countdown per attempt and deadline, so a new attempt or a later deadline is a new countdown. */
export const countdownKey = (attemptId: number, deadline: string | null) =>
    `${attemptId}@${deadline ?? ''}`;
