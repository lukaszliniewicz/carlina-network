'use strict';

const dotenv = require('dotenv');
dotenv.config({
    path: process.env.SOCKET_ENV_FILE || '.env',
    quiet: true,
});

const crypto = require('crypto');
const http = require('http');
const Redis = require('ioredis');
const { Server } = require('socket.io');
const {
    corsOriginList,
    SocketAuthorizationCache,
    SocketEventReplayCache,
    SocketRevocationCache,
    SocketTokenVersionFloor,
    authorizationLeaseValid,
    loopbackBindHost,
    positiveInteger,
    readBoundedResponse,
    requireDistinctSecrets,
    requireSecret,
    serviceRequestHeaders,
    validateRedisKey,
    verifySocketEventEnvelope,
    verifySocketToken,
} = require('./security');
const { announceConnection, guardListener, registerThreadListeners } = require('./listeners');
const { deliverThreadEvent } = require('./thread-events');
const { Presence, askListing } = require('./presence');

const PRESENCE_TTL_SECONDS = 90;
const PRESENCE_RENEW_MS = 30000;
const DISCONNECT_GRACE_MS = 5000;
const AUTHORIZATION_TIMEOUT_MS = 5000;
const AUTHORIZATION_LEASE_SECONDS = 30;
const AUTHORIZATION_SWEEP_MS = 5000;
const MAX_AUTHORIZATIONS_PER_MINUTE = 120;
const SOCKET_AUTH_ROUTE = '/iarf/v1/socket/authorize-thread';
const PROCESS_STARTED_AT = Date.now();
const releaseId = /^[A-Za-z0-9_.:-]{1,128}$/.test(String(process.env.IARF_RELEASE_ID || ''))
    ? String(process.env.IARF_RELEASE_ID)
    : 'unversioned';
const runtimeMetrics = {
    authenticationRejectionsTotal: 0,
    authorizationDenialsTotal: 0,
    authorizationFailuresTotal: 0,
    connectionsTotal: 0,
    redisEventsRejectedTotal: 0,
};

const socketJwtSecret = requireSecret(process.env, 'SOCKET_JWT_SECRET');
const socketServiceSecret = requireSecret(process.env, 'SOCKET_SERVICE_SECRET');
const socketEventSecret = requireSecret(process.env, 'SOCKET_EVENT_SECRET');
requireDistinctSecrets(
    socketJwtSecret,
    socketServiceSecret,
    'SOCKET_JWT_SECRET',
    'SOCKET_SERVICE_SECRET',
);
requireDistinctSecrets(
    socketJwtSecret,
    socketEventSecret,
    'SOCKET_JWT_SECRET',
    'SOCKET_EVENT_SECRET',
);
requireDistinctSecrets(
    socketServiceSecret,
    socketEventSecret,
    'SOCKET_SERVICE_SECRET',
    'SOCKET_EVENT_SECRET',
);
const socketServiceKeyId = configuredKeyId(
    process.env.SOCKET_SERVICE_KEY_ID,
    'SOCKET_SERVICE_KEY_ID',
);
const socketEventKeyId = configuredKeyId(process.env.SOCKET_EVENT_KEY_ID, 'SOCKET_EVENT_KEY_ID');
const socketEventSecrets = new Map([[socketEventKeyId, socketEventSecret]]);
if (process.env.SOCKET_EVENT_NEXT_SECRET || process.env.SOCKET_EVENT_NEXT_KEY_ID) {
    const nextSecret = requireSecret(process.env, 'SOCKET_EVENT_NEXT_SECRET');
    const nextKeyId = configuredKeyId(process.env.SOCKET_EVENT_NEXT_KEY_ID, 'SOCKET_EVENT_NEXT_KEY_ID');
    if (nextKeyId === socketEventKeyId) throw new Error('Socket event key IDs must be distinct');
    requireDistinctSecrets(socketEventSecret, nextSecret, 'SOCKET_EVENT_SECRET', 'SOCKET_EVENT_NEXT_SECRET');
    requireDistinctSecrets(socketJwtSecret, nextSecret, 'SOCKET_JWT_SECRET', 'SOCKET_EVENT_NEXT_SECRET');
    requireDistinctSecrets(socketServiceSecret, nextSecret, 'SOCKET_SERVICE_SECRET', 'SOCKET_EVENT_NEXT_SECRET');
    socketEventSecrets.set(nextKeyId, nextSecret);
}
const statusHashKey = validateRedisKey(process.env.STATUS_HASH_KEY, 'iarf:user_statuses');
const redisChannel = validateRedisKey(process.env.REDIS_CHANNEL, 'iarf_php_events');
const redisUrl = configuredRedisUrl(process.env.REDIS_URL);
const wordpressAuthUrl = configuredAuthorizationUrl(process.env.WORDPRESS_AUTH_URL);
const port = configuredPort(process.env.PORT || '3000');
const host = loopbackBindHost(process.env.HOST);
const corsOrigins = corsOriginList(process.env.CORS_ORIGIN).map(configuredCorsOrigin);

function configuredKeyId(value, name) {
    const keyId = String(value || '');
    if (!/^[A-Za-z0-9_.:-]{1,128}$/.test(keyId)) {
        throw new Error(`${name} must be a non-secret key identifier`);
    }
    return keyId;
}

function configuredRedisUrl(value) {
    let url;
    try {
        url = new URL(String(value || ''));
    } catch {
        throw new Error('REDIS_URL must be an absolute Redis URL');
    }
    const local = ['127.0.0.1', 'localhost', '::1'].includes(url.hostname);
    if (
        !['redis:', 'rediss:'].includes(url.protocol)
        || (!local && url.protocol !== 'rediss:')
        || !url.username
        || !url.password
        || url.search
        || url.hash
    ) {
        throw new Error('REDIS_URL must use dedicated Redis credentials and TLS when non-local');
    }
    return url.toString();
}

function configuredCorsOrigin(value) {
    let url;
    try {
        url = new URL(String(value || ''));
    } catch {
        throw new Error('CORS_ORIGIN entries must be absolute origins');
    }
    const localHttp = url.protocol === 'http:' && ['127.0.0.1', 'localhost', '::1'].includes(url.hostname);
    if (
        (url.protocol !== 'https:' && !localHttp)
        || url.username
        || url.password
        || url.pathname !== '/'
        || url.search
        || url.hash
    ) {
        throw new Error('CORS_ORIGIN entries must be HTTPS origins');
    }
    return url.origin;
}

function configuredAuthorizationUrl(value) {
    let url;
    try {
        url = new URL(String(value || ''));
    } catch {
        throw new Error('WORDPRESS_AUTH_URL must be an absolute URL');
    }

    const localHttp = url.protocol === 'http:' && ['127.0.0.1', 'localhost', '::1'].includes(url.hostname);
    if (
        (url.protocol !== 'https:' && !localHttp)
        || url.username
        || url.password
        || url.search
        || url.hash
        || !url.pathname.endsWith('/wp-json/iarf/v1/socket/authorize-thread')
    ) {
        throw new Error('WORDPRESS_AUTH_URL must target the HTTPS thread authorization endpoint');
    }
    return url.toString();
}

function configuredPort(value) {
    const parsed = Number.parseInt(String(value), 10);
    if (!Number.isSafeInteger(parsed) || parsed < 1 || parsed > 65535) {
        throw new Error('PORT must be between 1 and 65535');
    }
    return parsed;
}

function redisClient() {
    return new Redis(redisUrl, {
        enableAutoPipelining: true,
        maxRetriesPerRequest: 2,
        protocol: 2,
        replyMapping: 'legacy',
    });
}

const redisSub = redisClient();
const redisCache = redisClient();
const presence = new Presence({ redis: redisCache, key: statusHashKey, ttlSeconds: PRESENCE_TTL_SECONDS });
const SOCKET_PRESENCE_ROUTE = '/iarf/v1/socket/presence';
const wordpressPresenceUrl = new URL('presence', wordpressAuthUrl).toString();
const disconnectTimers = new Map();
const authorizationCache = new SocketAuthorizationCache(5000);
const pendingAuthorizationCache = new Map();
const eventReplays = new SocketEventReplayCache(10000, 600);
const revocationCache = new SocketRevocationCache(10000, 600);
const tokenVersionFloor = new SocketTokenVersionFloor();
let redisSubscriptionReady = false;

const httpServer = http.createServer(async (request, response) => {
    if (request.method !== 'GET' || request.url !== '/healthz') {
        response.writeHead(404, { 'content-type': 'application/json' });
        response.end('{"status":"not_found"}');
        return;
    }

    try {
        if (
            !redisSubscriptionReady
            || redisSub.status !== 'ready'
            || redisCache.status !== 'ready'
        ) {
            throw new Error('Redis is not ready');
        }
        await Promise.race([
            redisCache.ping(),
            new Promise((_, reject) => setTimeout(() => reject(new Error('Redis timeout')), 1000)),
        ]);
        response.writeHead(200, {
            'cache-control': 'no-store',
            'content-type': 'application/json',
        });
        response.end(JSON.stringify({
            status: 'ok',
            release: releaseId,
            uptime_seconds: Math.floor((Date.now() - PROCESS_STARTED_AT) / 1000),
            connections: {
                active: io.engine.clientsCount,
                total: runtimeMetrics.connectionsTotal,
            },
            authorization: {
                authentication_rejections_total: runtimeMetrics.authenticationRejectionsTotal,
                denials_total: runtimeMetrics.authorizationDenialsTotal,
                failures_total: runtimeMetrics.authorizationFailuresTotal,
            },
            redis: {
                rejected_events_total: runtimeMetrics.redisEventsRejectedTotal,
                subscription_ready: redisSubscriptionReady,
            },
        }));
    } catch {
        response.writeHead(503, {
            'cache-control': 'no-store',
            'content-type': 'application/json',
        });
        response.end('{"status":"unavailable"}');
    }
});

const io = new Server(httpServer, {
    cors: {
        origin: corsOrigins,
        methods: ['GET', 'POST'],
    },
    pingTimeout: 60000,
    pingInterval: 25000,
    maxHttpBufferSize: 65536,
    perMessageDeflate: false,
    serveClient: false,
    allowEIO3: false,
});

redisSub.on('error', (error) => console.error('Redis subscriber error:', error.message));
redisCache.on('error', (error) => console.error('Redis cache error:', error.message));

function recipientIds(event) {
    if (!Array.isArray(event.recipients)) return [];
    return [...new Set(event.recipients.map(positiveInteger).filter(Boolean))];
}

function plainText(value) {
    return String(value || '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&quot;/gi, '"')
        .replace(/&#039;/gi, "'")
        .replace(/\s+/g, ' ')
        .trim();
}

async function authorizeThread(threadId, token, tokenVersion) {
    const body = JSON.stringify({ thread_id: threadId, token });
    const timestamp = Math.floor(Date.now() / 1000);
    const nonce = crypto.randomBytes(24).toString('base64url');
    const fields = {
        scope: 'socket_authorize',
        method: 'POST',
        path: SOCKET_AUTH_ROUTE,
        timestamp,
        nonce,
        body,
        keyId: socketServiceKeyId,
    };
    let response;
    try {
        response = await fetch(wordpressAuthUrl, {
            method: 'POST',
            headers: serviceRequestHeaders(socketServiceSecret, fields),
            body,
            redirect: 'error',
            signal: AbortSignal.timeout(AUTHORIZATION_TIMEOUT_MS),
        });
    } catch (error) {
        runtimeMetrics.authorizationFailuresTotal += 1;
        throw error;
    }
    const responseBody = await readBoundedResponse(response, 8192);

    if (!response.ok) {
        if ([401, 403, 404].includes(response.status)) {
            runtimeMetrics.authorizationDenialsTotal += 1;
        } else {
            runtimeMetrics.authorizationFailuresTotal += 1;
        }
        return null;
    }
    try {
        const result = JSON.parse(responseBody);
        const expiresIn = Number.parseInt(String(result?.expires_in), 10);
        if (result?.allowed !== true) {
            runtimeMetrics.authorizationDenialsTotal += 1;
            return null;
        }
        if (
            !Number.isSafeInteger(expiresIn)
            || expiresIn < 5
            || expiresIn > AUTHORIZATION_LEASE_SECONDS
            || !Number.isSafeInteger(result?.token_version)
            || result.token_version !== tokenVersion
            || !/^[A-Za-z0-9_.:-]{1,64}$/.test(String(result?.policy_version || ''))
        ) {
            runtimeMetrics.authorizationFailuresTotal += 1;
            return null;
        }
        return {
            expiresAt: Math.floor(Date.now() / 1000) + expiresIn,
            policyVersion: result.policy_version,
        };
    } catch {
        runtimeMetrics.authorizationFailuresTotal += 1;
        return null;
    }
}

function authorizationCacheKey(userId, threadId, tokenVersion) {
    return `${userId}:${threadId}:${tokenVersion}`;
}

async function authorizeThreadForSocket(socket, threadId, force = false) {
    const now = Math.floor(Date.now() / 1000);
    const existing = socket.data.authorizedThreads.get(threadId);
    if (!force && authorizationLeaseValid(existing, now)) return existing;

    const cached = !force
        ? authorizationCache.get(
            socket.data.userId,
            threadId,
            socket.data.tokenVersion,
            now,
        )
        : null;
    if (cached) {
        socket.data.authorizedThreads.set(threadId, cached);
        return cached;
    }

    const cacheKey = authorizationCacheKey(
        socket.data.userId,
        threadId,
        socket.data.tokenVersion,
    );
    let pending = pendingAuthorizationCache.get(cacheKey);
    if (!pending) {
        if (!consumeAuthorizationAttempt(socket)) return null;
        pending = authorizeThread(
            threadId,
            socket.data.authToken,
            socket.data.tokenVersion,
        );
        pendingAuthorizationCache.set(cacheKey, pending);
    }
    try {
        const lease = await pending;
        if (!lease) return null;
        authorizationCache.set(
            socket.data.userId,
            threadId,
            socket.data.tokenVersion,
            lease,
        );
        revocationCache.authorize(socket.data.userId, threadId);
        socket.data.authorizedThreads.set(threadId, lease);
        return lease;
    } finally {
        if (pendingAuthorizationCache.get(cacheKey) === pending) {
            pendingAuthorizationCache.delete(cacheKey);
        }
    }
}

async function revokeThreadAccess(socket, threadId, reason = 'authorization_expired') {
    socket.data.authorizedThreads.delete(threadId);
    authorizationCache.invalidateThreadUser(socket.data.userId, threadId);
    await socket.leave(`thread_${threadId}`);
    socket.emit('thread_authorization_error', { threadId, reason });
}

async function emitMessageToJoinedRecipientSockets(recipients, threadId, message) {
    const threadRoom = `thread_${threadId}`;
    await Promise.all(recipients.map(async (recipientId) => {
        const sockets = await io.in(`user_${recipientId}`).fetchSockets();
        sockets
            .filter((socket) => (
                socket.rooms.has(threadRoom)
                && !revocationCache.has(recipientId, threadId)
                && authorizationLeaseValid(socket.data.authorizedThreads?.get(threadId))
            ))
            .forEach((socket) => io.to(socket.id).emit('new_message', message));
    }));
}

/** Asks WordPress for a member's listing and read receipts. Null when the answer could not be had. */
function fetchListing(userId) {
    return askListing(userId, {
        url: wordpressPresenceUrl,
        route: SOCKET_PRESENCE_ROUTE,
        secret: socketServiceSecret,
        keyId: socketServiceKeyId,
        timeoutMs: AUTHORIZATION_TIMEOUT_MS,
    });
}

/** A member's listing or read receipts changed on WordPress. Only a member connected to this relay is updated; the next connection asks anyway. */
async function applyListing(userId, listing) {
    if (presence.status(userId) === undefined) return;
    const wasListed = presence.isListed(userId);
    presence.setListing(userId, listing);
    if (wasListed === presence.isListed(userId)) return;
    io.emit(
        'user_status',
        presence.isListed(userId) ? { userId, status: presence.status(userId) } : { userId, status: 'offline' },
    );
}

/** A read reaches another member only when the reader and that member both send read receipts. */
function canShareReadReceipt(readerId, memberId) {
    return presence.sendsReceipts(readerId) && presence.sendsReceipts(memberId);
}

async function setUserStatus(userId, status) {
    const timer = disconnectTimers.get(userId);
    if (timer) {
        clearTimeout(timer);
        disconnectTimers.delete(userId);
    }

    if (!(await presence.setStatus(userId, status))) return;
    if (presence.isListed(userId)) io.emit('user_status', { userId, status });
    console.log(`User ${userId} is now ${status}`);
}

async function updateAggregateStatus(userId) {
    const sockets = await io.in(`user_${userId}`).fetchSockets();
    if (sockets.length === 0) return false;
    const status = sockets.some((candidate) => candidate.data.activityStatus === 'online')
        ? 'online'
        : 'away';
    await setUserStatus(userId, status);
    return true;
}

function consumeAuthorizationAttempt(socket) {
    const cutoff = Date.now() - 60000;
    const attempts = (socket.data.authorizationAttempts || []).filter((time) => time >= cutoff);
    if (attempts.length >= MAX_AUTHORIZATIONS_PER_MINUTE) {
        socket.data.authorizationAttempts = attempts;
        runtimeMetrics.authorizationDenialsTotal += 1;
        return false;
    }
    attempts.push(Date.now());
    socket.data.authorizationAttempts = attempts;
    return true;
}

io.use((socket, next) => {
    try {
        const token = socket.handshake.auth?.token;
        const verified = verifySocketToken(token, socketJwtSecret);
        if (tokenVersionFloor.refuses(verified.userId, verified.payload.ver)) throw new Error('Socket token was revoked');
        socket.data.userId = verified.userId;
        socket.data.authToken = token;
        socket.data.tokenExpiresAt = verified.payload.exp;
        socket.data.tokenVersion = verified.payload.ver;
        socket.data.authorizedThreads = new Map();
        next();
    } catch {
        runtimeMetrics.authenticationRejectionsTotal += 1;
        next(new Error('Authentication error'));
    }
});

io.on('connection', guardListener('connection', async (socket) => {
    const userId = socket.data.userId;
    runtimeMetrics.connectionsTotal += 1;
    socket.data.activityStatus = 'online';
    socket.join(`user_${userId}`);

    const remainingTokenMs = Math.max(0, (socket.data.tokenExpiresAt * 1000) - Date.now());
    const expiryTimer = setTimeout(() => socket.disconnect(true), remainingTokenMs);
    let authorizationSweepRunning = false;
    const authorizationSweep = setInterval(guardListener('authorization_sweep', async () => {
        if (authorizationSweepRunning || !socket.connected) return;
        authorizationSweepRunning = true;
        try {
            const now = Math.floor(Date.now() / 1000);
            for (const [threadId, lease] of socket.data.authorizedThreads) {
                if (authorizationLeaseValid(lease, now)) continue;
                try {
                    const renewed = await authorizeThreadForSocket(socket, threadId, true);
                    if (!renewed) await revokeThreadAccess(socket, threadId);
                } catch {
                    await revokeThreadAccess(socket, threadId);
                }
            }
        } finally {
            authorizationSweepRunning = false;
        }
    }), AUTHORIZATION_SWEEP_MS);
    authorizationSweep.unref();

    socket.on('client_active', guardListener('client_active', async () => {
        socket.data.activityStatus = 'online';
        try {
            await updateAggregateStatus(userId);
        } catch (error) {
            console.error(`Unable to mark user ${userId} active:`, error.message);
        }
    }));

    socket.on('client_idle', guardListener('client_idle', async () => {
        socket.data.activityStatus = 'away';
        try {
            await updateAggregateStatus(userId);
        } catch (error) {
            console.error(`Unable to mark user ${userId} idle:`, error.message);
        }
    }));

    registerThreadListeners(socket, { authorizeThreadForSocket, revokeThreadAccess, canShareReadReceipt });

    socket.on('disconnect', guardListener('disconnect', async () => {
        clearTimeout(expiryTimer);
        clearInterval(authorizationSweep);
        socket.data.authorizedThreads.clear();

        try {
            if (await updateAggregateStatus(userId)) return;
        } catch (error) {
            console.error(`Unable to inspect remaining sockets for user ${userId}:`, error.message);
        }

        const existingTimer = disconnectTimers.get(userId);
        if (existingTimer) clearTimeout(existingTimer);

        disconnectTimers.set(userId, setTimeout(async () => {
            try {
                if (await updateAggregateStatus(userId)) return;
                const listed = presence.isListed(userId);
                await presence.remove(userId);
                if (listed) io.emit('user_status', { userId, status: 'offline' });
                console.log(`User ${userId} went offline.`);
            } catch (error) {
                console.error(`Unable to mark user ${userId} offline:`, error.message);
            } finally {
                disconnectTimers.delete(userId);
            }
        }, DISCONNECT_GRACE_MS));
    }));

    // Last, because it waits for WordPress: the browser joins a conversation as soon as it connects, and an event
    // that arrives before its listener is lost.
    try {
        await announceConnection(socket, { presence, fetchListing, applyListing, updateStatus: updateAggregateStatus });
    } catch (error) {
        console.error(`Unable to initialize user ${userId}:`, error.message);
    }
}));

redisSub.on('close', () => {
    redisSubscriptionReady = false;
});
redisSub.on('reconnecting', () => {
    redisSubscriptionReady = false;
});
redisSub.on('end', () => {
    redisSubscriptionReady = false;
});
redisSub.subscribe(redisChannel, (error) => {
    redisSubscriptionReady = !error;
    if (error) console.error('Redis subscription error:', error.message);
});

redisSub.on('message', guardListener('redis_message', async (channel, message) => {
    if (channel !== redisChannel) return;

    try {
        const event = verifySocketEventEnvelope(message, socketEventSecrets);
        if (!eventReplays.claim(event.event_id)) return;
        if (event.type === 'policy_reset') {
            authorizationCache.clear();
            revocationCache.clear();
            io.emit('realtime_policy_reset', { reconnectRequired: true });
            io.disconnectSockets(true);
            return;
        }
        if (event.type === 'user_access_revoked') {
            authorizationCache.invalidateUser(event.user_id);
            tokenVersionFloor.remember(event.user_id, event.token_version);
            const sockets = await io.in(`user_${event.user_id}`).fetchSockets();
            sockets.forEach((socket) => {
                socket.emit('realtime_access_revoked', { reconnectRequired: true });
                socket.disconnect(true);
            });
            return;
        }
        if (event.type === 'presence_visibility_changed') {
            await applyListing(event.user_id, { listed: event.shows_online, receipts: event.sends_receipts });
            return;
        }
        if (event.type === 'notification_changed') {
            io.to(`user_${event.user_id}`).emit('notification_changed', {
                user_id: event.user_id,
                notification_id: event.notification_id,
                change: event.change,
            });
            return;
        }
        if (event.type === 'task_board_activity_changed') {
            const payload = {
                activity_id: positiveInteger(event.activity_id),
                group_id: positiveInteger(event.group_id),
                change: plainText(event.change),
                promoted: event.promoted === true,
            };
            recipientIds(event).forEach((recipientId) => {
                io.to(`user_${recipientId}`).emit('task_board_activity_changed', payload);
            });
            return;
        }
        if (event.type === 'thread_access_revoked') {
            authorizationCache.invalidateThreadUser(event.user_id, event.thread_id);
            revocationCache.revoke(event.user_id, event.thread_id);
            const sockets = await io.in(`user_${event.user_id}`).fetchSockets();
            await Promise.all(sockets.map((socket) => revokeThreadAccess(
                socket,
                event.thread_id,
                'membership_changed',
            )));
            return;
        }

        const threadId = positiveInteger(event.thread_id);
        if (!threadId) return;

        await deliverThreadEvent(event, threadId, recipientIds(event), {
            io,
            revocationCache,
            emitMessageToJoinedRecipientSockets,
        });
    } catch (error) {
        runtimeMetrics.redisEventsRejectedTotal += 1;
        console.error('Rejected socket event:', error.message);
    }
}));

presence.clearOnStart().catch((error) => console.error('Unable to clear presence at start:', error.message));
setInterval(() => {
    presence.renew().catch((error) => console.error('Unable to renew presence:', error.message));
}, PRESENCE_RENEW_MS).unref();

httpServer.listen(port, host, () => {
    console.log(`Socket Server running on ${host}:${port}`);
});
