// A thread that was answered this recently still reads as active. An older reply does not:
// the card keeps its original date and says nothing about the last reply.
export const RECENTLY_ACTIVE_WINDOW_MS = 3 * 24 * 60 * 60 * 1000;

// A gap under a minute is the same moment, not a reply.
const SAME_MOMENT_MS = 60_000;

export const isRecentlyBumped = (createdAt: number, bumpedAt: number, now: number): boolean =>
    Number.isFinite(createdAt) &&
    Number.isFinite(bumpedAt) &&
    Math.abs(bumpedAt - createdAt) > SAME_MOMENT_MS &&
    now - bumpedAt <= RECENTLY_ACTIVE_WINDOW_MS;
