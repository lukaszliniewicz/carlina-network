import type { SchedulerPoll } from '@/api';

export type PollState = 'waiting' | 'open' | 'decided' | 'closed';

export function pollState(poll: SchedulerPoll): PollState {
    if (poll.status === 'called') return 'decided';
    if (poll.status === 'closed') return 'closed';
    return poll.has_answered === false ? 'waiting' : 'open';
}

const order: Record<PollState, number> = { waiting: 0, open: 1, decided: 2, closed: 2 };

/** Polls that wait for the reader first, then other open ones; the rest keep their order. */
export const pollsByState = (polls: SchedulerPoll[]) =>
    [...polls].sort((a, b) => order[pollState(a)] - order[pollState(b)]);
