import { useCallback, useEffect, useMemo, useState, useRef, type ReactNode } from 'react';
import { io, type Socket } from 'socket.io-client';
import { toast } from '@/shared/feedback';
import api, { getApiFailure } from '@/api/client';
import { SocketContext, type SocketContextValue } from './socketContextState';
import { __ } from '@/shared/i18n/wordpress';

const CONNECT_RETRY_FIRST_MS = 2000;
const CONNECT_RETRY_CAP_MS = 120000;

/**
 * The pause before the next try after the relay refused a connection. It grows from about two
 * seconds to two minutes; the random half keeps tabs that failed together from retrying together.
 */
const connectRetryPause = (attempt: number): number => {
    const ceiling = Math.min(CONNECT_RETRY_CAP_MS, CONNECT_RETRY_FIRST_MS * 2 ** attempt);
    return Math.round(ceiling * (0.5 + Math.random() / 2));
};

type SocketSession = {
    socket: Socket;
    schedulePolicyReload: () => void;
    isPolicyReloadScheduled: () => boolean;
    cancelPolicyReload: () => void;
};

const createSocketSession = (socketUrl: string): SocketSession => {
    let policyReloadScheduled = false;
    let policyReloadTimer: number | null = null;
    const schedulePolicyReload = () => {
        if (policyReloadScheduled) return;
        policyReloadScheduled = true;
        policyReloadTimer = window.setTimeout(() => {
            window.location.reload();
        }, 750);
    };
    const socket = io(socketUrl, {
        auth: (callback) => {
            api.post('iarf/v1/socket/token', {}, { timeout: 5000 })
                .then(({ data }) => callback({ token: String(data?.token || '') }))
                .catch((error) => {
                    const { kind, status } = getApiFailure(error);
                    if (kind === 'session') {
                        // The notice offers to sign in again. Coming back to this tab connects anew
                        // (handleVisibility below); until then there is nobody to connect.
                        socket.disconnect();
                        return;
                    }
                    // Suspended, pending again, or asked to complete the profile.
                    if (status === 403 && ['approval', 'forbidden'].includes(kind))
                        schedulePolicyReload();
                    callback({ token: '' });
                });
        },
        transports: ['websocket'],
        reconnection: true,
        reconnectionAttempts: Infinity,
        autoConnect: false,
    });

    return {
        socket,
        schedulePolicyReload,
        isPolicyReloadScheduled: () => policyReloadScheduled,
        cancelPolicyReload: () => {
            if (policyReloadTimer) window.clearTimeout(policyReloadTimer);
        },
    };
};

interface SocketProviderProps {
    children: ReactNode;
}

export function SocketProvider({ children }: SocketProviderProps) {
    const settings = window.IARF_Settings || {};
    const approvalStatus = settings.approval_status;
    const socketUrl = settings.socket_url;
    const userId = settings.user_id;
    const realtimeConfigured = approvalStatus === 'approved' && Boolean(userId && socketUrl);
    const [socketSession] = useState<SocketSession | null>(() => {
        if (!realtimeConfigured || !socketUrl) return null;
        return createSocketSession(socketUrl);
    });
    const socket = socketSession?.socket || null;
    const [onlineUsers, setOnlineUsers] = useState<Map<number, string>>(() => new Map());
    const [realtimeStatus, setRealtimeStatus] = useState<SocketContextValue['realtimeStatus']>(
        realtimeConfigured ? 'connecting' : 'disabled',
    );
    const idleTimerRef = useRef<number | null>(null);
    const isIdleRef = useRef(false);

    const resetIdleTimer = useCallback(() => {
        if (idleTimerRef.current) clearTimeout(idleTimerRef.current);

        if (isIdleRef.current && socket && socket.connected) {
            socket.emit('client_active');
            isIdleRef.current = false;
        }

        idleTimerRef.current = setTimeout(() => {
            if (socket && socket.connected) {
                console.log('IARF Socket: User is idle');
                socket.emit('client_idle');
                isIdleRef.current = true;
            }
        }, 120000);
    }, [socket]);

    useEffect(() => {
        const events = ['mousedown', 'keydown', 'touchstart', 'scroll'];
        const listenerOptions: AddEventListenerOptions = { passive: true };
        let idleUpdateTimer: number | null = null;
        const handler = () => {
            if (idleUpdateTimer) return;
            idleUpdateTimer = window.setTimeout(() => {
                idleUpdateTimer = null;
                resetIdleTimer();
            }, 1000);
        };

        events.forEach((evt) => window.addEventListener(evt, handler, listenerOptions));
        resetIdleTimer();

        return () => {
            events.forEach((evt) => window.removeEventListener(evt, handler, listenerOptions));
            if (idleUpdateTimer) clearTimeout(idleUpdateTimer);
            if (idleTimerRef.current) clearTimeout(idleTimerRef.current);
        };
    }, [resetIdleTimer]);

    useEffect(() => {
        const handleVisibility = () => {
            if (document.visibilityState === 'visible') {
                resetIdleTimer();
                if (socket) {
                    if (!socket.connected) socket.connect();
                    else socket.emit('client_active');
                }
            }
        };
        document.addEventListener('visibilitychange', handleVisibility);
        window.addEventListener('focus', handleVisibility);
        return () => {
            document.removeEventListener('visibilitychange', handleVisibility);
            window.removeEventListener('focus', handleVisibility);
        };
    }, [resetIdleTimer, socket]);

    useEffect(() => {
        if (!socket || !socketSession) return;

        const newSocket = socket;
        let reconnectTimer: number | null = null;
        let reconnectAttempt = 0;
        const cancelReconnect = () => {
            if (reconnectTimer !== null) window.clearTimeout(reconnectTimer);
            reconnectTimer = null;
            reconnectAttempt = 0;
        };
        const scheduleReconnect = () => {
            if (reconnectTimer !== null || socketSession.isPolicyReloadScheduled()) return;
            const pause = connectRetryPause(reconnectAttempt);
            reconnectAttempt += 1;
            reconnectTimer = window.setTimeout(() => {
                reconnectTimer = null;
                if (!socketSession.isPolicyReloadScheduled()) newSocket.connect();
            }, pause);
        };

        newSocket.on('connect', () => {
            cancelReconnect();
            setRealtimeStatus('connected');
            newSocket.emit('client_active');
        });

        newSocket.on('connect_error', () => {
            setOnlineUsers(new Map());
            setRealtimeStatus('reconnecting');
            // Socket.IO keeps retrying only when the relay did not refuse the connection; a
            // refused token (for example after a failed token call) is retried here.
            if (!newSocket.active) scheduleReconnect();
        });

        newSocket.on('disconnect', (reason) => {
            setOnlineUsers(new Map());
            setRealtimeStatus(reason === 'io client disconnect' ? 'disabled' : 'reconnecting');
            // Socket.IO intentionally does not reconnect after a server-side
            // namespace disconnect. Token expiry uses that path so the next
            // connection attempt can obtain a fresh short-lived token.
            if (reason === 'io server disconnect' && !socketSession.isPolicyReloadScheduled()) {
                newSocket.connect();
            }
        });

        newSocket.on('online_users_list', (statusObj: Record<string, string>) => {
            const map = new Map<number, string>();
            if (statusObj) {
                Object.entries(statusObj).forEach(([uid, status]) => {
                    map.set(parseInt(uid, 10), status);
                });
            }
            setOnlineUsers(map);
        });

        newSocket.on('user_status', ({ userId, status }: { userId: string; status: string }) => {
            const uid = parseInt(userId, 10);
            setOnlineUsers((prev) => {
                const next = new Map(prev);
                if (status === 'offline') {
                    next.delete(uid);
                } else {
                    next.set(uid, status);
                }
                return next;
            });
        });

        newSocket.io.on('reconnect_attempt', (attempt) => {
            setRealtimeStatus(attempt >= 3 ? 'degraded' : 'reconnecting');
        });
        newSocket.io.on('reconnect', () => {
            setRealtimeStatus('connected');
        });
        newSocket.io.on('reconnect_failed', () => {
            setRealtimeStatus('degraded');
        });

        newSocket.on('thread_authorization_error', ({ threadId, reason } = {}) => {
            window.dispatchEvent(
                new CustomEvent('iarf-thread-authorization-error', {
                    detail: {
                        threadId: Number(threadId || 0),
                        reason: String(reason || 'authorization_denied'),
                    },
                }),
            );
            window.dispatchEvent(new Event('refresh-messages'));
        });

        newSocket.on('realtime_policy_reset', () => {
            setOnlineUsers(new Map());
            window.dispatchEvent(new Event('refresh-messages'));
            window.dispatchEvent(new Event('refresh-notifications'));
            toast.message(__('Realtime permissions changed. Reconnecting…', 'iarf-network'), {
                id: 'realtime-policy-reset',
            });
        });

        newSocket.on('realtime_access_revoked', () => {
            setOnlineUsers(new Map());
            window.dispatchEvent(new Event('refresh-messages'));
            window.dispatchEvent(new Event('refresh-notifications'));
            window.dispatchEvent(new Event('iarf-session-policy-changed'));
            toast.error(__('Your access changed. Refreshing your session…', 'iarf-network'), {
                id: 'realtime-access-revoked',
            });
            socketSession.schedulePolicyReload();
        });

        newSocket.connect();
        return () => {
            cancelReconnect();
            socketSession.cancelPolicyReload();
            newSocket.close();
        };
    }, [socket, socketSession]);

    const contextValue = useMemo(
        () => ({ socket, onlineUsers, realtimeStatus }),
        [onlineUsers, realtimeStatus, socket],
    );

    return <SocketContext value={contextValue}>{children}</SocketContext>;
}
