import { useSocket } from '@/shared/context/socketContextState';

/** How often lists and counts are asked for while the realtime socket is connected: it pushes the changes. */
export const CONNECTED_POLL_MS = 5 * 60 * 1000;

/** The refetch interval of a list or count: five minutes while the socket is connected, else the usual one. */
export function pollingInterval(connected: boolean, fallbackMs: number): number {
    return connected ? CONNECTED_POLL_MS : fallbackMs;
}

/** Whether the realtime socket is connected right now. */
export function useSocketConnected(): boolean {
    return useSocket().realtimeStatus === 'connected';
}
