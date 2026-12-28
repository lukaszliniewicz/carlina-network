import { useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import type { Socket } from 'socket.io-client';

/**
 * Asks once for the counts and lists when the socket connects again, since it may have missed
 * changes while it was down, and when a hidden window becomes visible. While the socket is
 * connected the counts are asked for every five minutes (see socketPolling); this is what
 * brings them up to date in between.
 */
export function useRealtimeCatchUp(socket: Socket | null) {
    const queryClient = useQueryClient();
    useEffect(() => {
        const ask = () => {
            void queryClient.invalidateQueries({ queryKey: ['inbox-info'] });
            void queryClient.invalidateQueries({ queryKey: ['notifications-count'] });
            void queryClient.invalidateQueries({ queryKey: ['threads'] });
        };
        const onVisibility = () => {
            if (document.visibilityState === 'visible') ask();
        };
        // The first connection is what the queries already start with; only a later one is a reconnect.
        let connectedBefore = Boolean(socket?.connected);
        const onConnect = () => {
            if (connectedBefore) ask();
            connectedBefore = true;
        };
        document.addEventListener('visibilitychange', onVisibility);
        socket?.on('connect', onConnect);
        return () => {
            document.removeEventListener('visibilitychange', onVisibility);
            socket?.off('connect', onConnect);
        };
    }, [queryClient, socket]);
}
