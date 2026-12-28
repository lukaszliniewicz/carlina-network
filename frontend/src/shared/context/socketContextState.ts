import { createContext, use } from 'react';
import type { Socket } from 'socket.io-client';

export interface SocketContextValue {
    socket: Socket | null;
    onlineUsers: Map<number, string>;
    realtimeStatus: 'disabled' | 'connecting' | 'connected' | 'reconnecting' | 'degraded';
}

export const SocketContext = createContext<SocketContextValue>({
    socket: null,
    onlineUsers: new Map(),
    realtimeStatus: 'disabled',
});

export const useSocket = () => use(SocketContext);
