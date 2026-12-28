'use strict';

const crypto = require('crypto');
const jwt = require('jsonwebtoken');

const SIGNATURE_VERSION = 'IARF-HMAC-V1';
const SOCKET_ISSUER = 'iarf-network';
const SOCKET_AUDIENCE = 'iarf-socket';
const SOCKET_EVENT_SCHEMA = 'iarf.socket.event';
const SOCKET_EVENT_ENVELOPE_SCHEMA = 'iarf.socket.envelope';
const SOCKET_EVENT_MAX_BYTES = 262144;
const SOCKET_EVENT_CLOCK_SKEW_SECONDS = 300;

function positiveInteger(value) {
    const parsed = Number.parseInt(String(value), 10);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

function requireSecret(environment, name) {
    const value = environment[name];
    if (typeof value !== 'string' || Buffer.byteLength(value, 'utf8') < 32) {
        throw new Error(`${name} must be configured with at least 32 bytes`);
    }
    return value;
}

function requireDistinctSecrets(first, second, firstName, secondName) {
    const firstBuffer = Buffer.from(String(first), 'utf8');
    const secondBuffer = Buffer.from(String(second), 'utf8');
    if (
        firstBuffer.length === secondBuffer.length
        && crypto.timingSafeEqual(firstBuffer, secondBuffer)
    ) {
        throw new Error(`${firstName} and ${secondName} must be distinct`);
    }
}

function validateRedisKey(value, fallback) {
    const candidate = typeof value === 'string' && value !== '' ? value : fallback;
    if (!/^[A-Za-z0-9:_-]{1,128}$/.test(candidate)) {
        throw new Error('Redis channel and hash names may contain only letters, digits, colon, underscore, and hyphen');
    }
    return candidate;
}

function corsOriginList(value) {
    const origins = String(value || '').split(',').map((origin) => origin.trim()).filter(Boolean);
    if (origins.length === 0) {
        throw new Error('CORS_ORIGIN must name at least one origin');
    }
    return origins;
}

function loopbackBindHost(value) {
    const candidate = typeof value === 'string' && value !== '' ? value : '127.0.0.1';
    if (!['127.0.0.1', '::1'].includes(candidate)) {
        throw new Error('HOST must be a loopback address');
    }
    return candidate;
}

function verifySocketToken(token, secret, options = {}) {
    if (typeof token !== 'string' || token.length < 32 || token.length > 8192) {
        throw new Error('Invalid socket token');
    }

    const payload = jwt.verify(token, secret, {
        algorithms: ['HS256'],
        issuer: SOCKET_ISSUER,
        audience: SOCKET_AUDIENCE,
        clockTolerance: 30,
        ...(options.clockTimestamp === undefined ? {} : { clockTimestamp: options.clockTimestamp }),
    });
    const userId = positiveInteger(payload?.id);
    const subjectId = positiveInteger(payload?.sub);

    if (
        !userId
        || subjectId !== userId
        || typeof payload.jti !== 'string'
        || payload.jti.length < 16
        || !Number.isSafeInteger(payload.ver)
        || payload.ver < 0
        || !Number.isSafeInteger(payload.exp)
    ) {
        throw new Error('Invalid socket token claims');
    }

    return { payload, userId };
}

function serviceSignaturePayload({ scope, method, path, timestamp, nonce, body }) {
    return [
        SIGNATURE_VERSION,
        String(scope).toLowerCase().replace(/[^a-z0-9_-]/g, ''),
        String(method).toUpperCase(),
        String(path),
        String(Number.parseInt(String(timestamp), 10)),
        String(nonce),
        crypto.createHash('sha256').update(String(body), 'utf8').digest('hex'),
    ].join('\n');
}

function createServiceSignature(secret, fields) {
    return `v1=${crypto
        .createHmac('sha256', secret)
        .update(serviceSignaturePayload(fields), 'utf8')
        .digest('hex')}`;
}

function serviceRequestHeaders(secret, fields) {
    const keyId = String(fields.keyId || '');
    if (!/^[A-Za-z0-9_.:-]{1,128}$/.test(keyId)) {
        throw new Error('Invalid service key identifier');
    }
    return {
        'content-type': 'application/json',
        'x-iarf-timestamp': String(fields.timestamp),
        'x-iarf-nonce': String(fields.nonce),
        'x-iarf-key-id': keyId,
        'x-iarf-signature': createServiceSignature(secret, fields),
    };
}

async function readBoundedResponse(response, maximumBytes = 8192) {
    const maximum = Number.parseInt(String(maximumBytes), 10);
    if (
        !Number.isSafeInteger(maximum)
        || maximum < 1
        || maximum > 1048576
        || !response?.body
        || typeof response.body.getReader !== 'function'
    ) {
        throw new Error('Invalid bounded response');
    }

    const reader = response.body.getReader();
    const chunks = [];
    let total = 0;
    try {
        const contentLength = response.headers?.get?.('content-length');
        if (contentLength !== null && contentLength !== undefined) {
            if (!/^\d+$/.test(contentLength) || Number(contentLength) > maximum) {
                await reader.cancel().catch(() => {});
                throw new Error('Authorization response is too large');
            }
        }

        while (true) {
            const { done, value } = await reader.read();
            if (done) break;
            if (!(value instanceof Uint8Array)) {
                await reader.cancel().catch(() => {});
                throw new Error('Invalid authorization response body');
            }
            total += value.byteLength;
            if (total > maximum) {
                await reader.cancel().catch(() => {});
                throw new Error('Authorization response is too large');
            }
            chunks.push(Buffer.from(value));
        }
    } finally {
        reader.releaseLock();
    }

    return new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks, total));
}

function exactKeys(value, allowed, required = allowed) {
    if (!value || typeof value !== 'object' || Array.isArray(value)) return false;
    const keys = Object.keys(value);
    return keys.every((key) => allowed.includes(key))
        && required.every((key) => Object.prototype.hasOwnProperty.call(value, key));
}

function boundedString(value, maximum, allowEmpty = false) {
    return typeof value === 'string'
        && Buffer.byteLength(value, 'utf8') <= maximum
        && (allowEmpty || value.length > 0);
}

function validatedRecipients(value) {
    if (!Array.isArray(value) || value.length === 0 || value.length > 1000) return null;
    const recipients = value.map(positiveInteger);
    if (recipients.some((value) => value === null)) return null;
    const unique = [...new Set(recipients)];
    return unique.length === recipients.length ? unique : null;
}

function validateSocketEvent(event, options = {}) {
    const now = Number.isSafeInteger(options.clockTimestamp)
        ? options.clockTimestamp
        : Math.floor(Date.now() / 1000);
    const common = ['schema', 'version', 'event_id', 'emitted_at', 'type'];
    if (
        !event
        || typeof event !== 'object'
        || Array.isArray(event)
        || event.schema !== SOCKET_EVENT_SCHEMA
        || event.version !== 1
        || !/^[a-f0-9]{32}$/.test(String(event.event_id || ''))
        || !Number.isSafeInteger(event.emitted_at)
        || Math.abs(now - event.emitted_at) > SOCKET_EVENT_CLOCK_SKEW_SECONDS
        || !boundedString(event.type, 64)
    ) {
        throw new Error('Invalid socket event');
    }

    const schemas = {
        new_message: [...common, 'thread_id', 'sender_id', 'sender_name', 'preview', 'message', 'recipients'],
        message_read: [...common, 'thread_id', 'user_id', 'time', 'recipients'],
        message_deleted: [...common, 'thread_id', 'message_id', 'recipients'],
        message_updated: [...common, 'thread_id', 'message_id', 'recipients'],
        thread_access_revoked: [...common, 'thread_id', 'user_id'],
        user_access_revoked: [...common, 'user_id', 'token_version'],
        notification_changed: [...common, 'user_id', 'notification_id', 'change'],
        presence_visibility_changed: [...common, 'user_id', 'shows_online', 'sends_receipts'],
        task_board_activity_changed: [...common, 'activity_id', 'group_id', 'change', 'promoted', 'recipients'],
        policy_reset: [...common, 'reason'],
    };
    const allowed = schemas[event.type];
    if (!allowed || !exactKeys(event, allowed, common)) throw new Error('Invalid socket event schema');

    if (event.type === 'policy_reset') {
        if (!boundedString(event.reason, 64)) throw new Error('Invalid socket event schema');
        return event;
    }
    if (event.type === 'user_access_revoked') {
        if (!positiveInteger(event.user_id) || !Number.isSafeInteger(event.token_version) || event.token_version < 0) {
            throw new Error('Invalid socket event schema');
        }
        return event;
    }
    if (event.type === 'presence_visibility_changed') {
        if (
            !positiveInteger(event.user_id)
            || typeof event.shows_online !== 'boolean'
            || typeof event.sends_receipts !== 'boolean'
        ) {
            throw new Error('Invalid socket event schema');
        }
        return event;
    }
    if (event.type === 'notification_changed') {
        if (
            !positiveInteger(event.user_id)
            || !Number.isSafeInteger(event.notification_id)
            || event.notification_id < 0
            || !['created', 'updated', 'deleted'].includes(event.change)
        ) {
            throw new Error('Invalid socket event schema');
        }
        return event;
    }
    if (event.type === 'task_board_activity_changed') {
        if (
            !positiveInteger(event.activity_id)
            || !positiveInteger(event.group_id)
            || !['task_created', 'task_updated', 'task_completed', 'task_reopened', 'task_started', 'task_moved_in', 'task_moved_out', 'task_deleted', 'migrated', 'settings_updated'].includes(event.change)
            || typeof event.promoted !== 'boolean'
            || !validatedRecipients(event.recipients)
        ) {
            throw new Error('Invalid socket event schema');
        }
        return event;
    }
    if (!positiveInteger(event.thread_id)) throw new Error('Invalid socket event schema');
    if (event.type === 'thread_access_revoked') {
        if (!positiveInteger(event.user_id)) throw new Error('Invalid socket event schema');
        return event;
    }

    const recipients = validatedRecipients(event.recipients);
    if (!recipients) throw new Error('Invalid socket event recipients');
    if (event.type === 'message_deleted' || event.type === 'message_updated') {
        if (!positiveInteger(event.message_id)) throw new Error('Invalid socket event schema');
        return event;
    }
    if (event.type === 'message_read') {
        if (
            !positiveInteger(event.user_id)
            || !recipients.includes(positiveInteger(event.user_id))
            || !boundedString(event.time, 64)
        ) {
            throw new Error('Invalid socket event schema');
        }
        return event;
    }

    const message = event.message;
    const messageAllowed = ['id', 'thread_id', 'sender_id', 'user_id', 'message', 'date', 'type', 'iarf_likes', 'has_attachment'];
    if (
        !positiveInteger(event.sender_id)
        || !recipients.includes(positiveInteger(event.sender_id))
        || !boundedString(event.sender_name, 240, true)
        || !boundedString(event.preview, 2000, true)
        || !exactKeys(message, messageAllowed, ['id', 'message', 'date', 'iarf_likes'])
        || !positiveInteger(message.id)
        || (message.thread_id !== undefined && positiveInteger(message.thread_id) !== event.thread_id)
        || (message.sender_id !== undefined && positiveInteger(message.sender_id) !== event.sender_id)
        || (message.user_id !== undefined && positiveInteger(message.user_id) !== event.sender_id)
        || !exactKeys(message.message, ['rendered'], ['rendered'])
        || !boundedString(message.message.rendered, 131072, true)
        || !boundedString(message.date, 64)
        || (message.type !== undefined && !boundedString(message.type, 32))
        || (message.has_attachment !== undefined && typeof message.has_attachment !== 'boolean')
        || !Array.isArray(message.iarf_likes)
        || message.iarf_likes.length > 1000
    ) {
        throw new Error('Invalid socket event schema');
    }
    return event;
}

function socketEventSignature(secret, payload) {
    return `v1=${crypto
        .createHmac('sha256', String(secret))
        .update(String(payload), 'utf8')
        .digest('hex')}`;
}

function createSocketEventEnvelope(secret, keyId, event) {
    if (Buffer.byteLength(String(secret), 'utf8') < 32 || !/^[A-Za-z0-9_.:-]{1,128}$/.test(String(keyId))) {
        throw new Error('Invalid socket event key');
    }
    validateSocketEvent(event, { clockTimestamp: event.emitted_at });
    const payload = JSON.stringify(event);
    return JSON.stringify({
        schema: SOCKET_EVENT_ENVELOPE_SCHEMA,
        version: 1,
        key_id: String(keyId),
        payload,
        signature: socketEventSignature(secret, payload),
    });
}

function verifySocketEventEnvelope(serialized, secrets, options = {}) {
    if (
        typeof serialized !== 'string'
        || Buffer.byteLength(serialized, 'utf8') === 0
        || Buffer.byteLength(serialized, 'utf8') > SOCKET_EVENT_MAX_BYTES
        || !(secrets instanceof Map)
    ) {
        throw new Error('Invalid socket event envelope');
    }
    let envelope;
    try {
        envelope = JSON.parse(serialized);
    } catch {
        throw new Error('Invalid socket event envelope');
    }
    if (
        !exactKeys(
            envelope,
            ['schema', 'version', 'key_id', 'payload', 'signature'],
            ['schema', 'version', 'key_id', 'payload', 'signature'],
        )
        || envelope.schema !== SOCKET_EVENT_ENVELOPE_SCHEMA
        || envelope.version !== 1
        || !/^[A-Za-z0-9_.:-]{1,128}$/.test(String(envelope.key_id || ''))
        || !boundedString(envelope.payload, SOCKET_EVENT_MAX_BYTES)
        || !/^v1=[a-f0-9]{64}$/.test(String(envelope.signature || ''))
    ) {
        throw new Error('Invalid socket event envelope');
    }
    const secret = secrets.get(envelope.key_id);
    if (typeof secret !== 'string' || Buffer.byteLength(secret, 'utf8') < 32) {
        throw new Error('Unknown socket event key');
    }
    const expected = socketEventSignature(secret, envelope.payload);
    const expectedBuffer = Buffer.from(expected, 'ascii');
    const suppliedBuffer = Buffer.from(envelope.signature, 'ascii');
    if (
        expectedBuffer.length !== suppliedBuffer.length
        || !crypto.timingSafeEqual(expectedBuffer, suppliedBuffer)
    ) {
        throw new Error('Invalid socket event signature');
    }
    let event;
    try {
        event = JSON.parse(envelope.payload);
    } catch {
        throw new Error('Invalid socket event payload');
    }
    return validateSocketEvent(event, options);
}

function authorizationLeaseValid(lease, now = Math.floor(Date.now() / 1000)) {
    return Boolean(
        lease
        && Number.isSafeInteger(lease.expiresAt)
        && lease.expiresAt > now,
    );
}

class SocketEventReplayCache {
    constructor(maximumEntries = 10000, ttlSeconds = 600) {
        this.maximumEntries = Math.max(2, Math.min(100000, Number.parseInt(String(maximumEntries), 10) || 10000));
        this.ttlSeconds = Math.max(60, Math.min(3600, Number.parseInt(String(ttlSeconds), 10) || 600));
        this.events = new Map();
    }

    claim(eventId, now = Math.floor(Date.now() / 1000)) {
        if (!/^[a-f0-9]{32}$/.test(String(eventId))) return false;
        for (const [id, expiresAt] of this.events) {
            if (expiresAt <= now) this.events.delete(id);
        }
        if (this.events.has(eventId)) return false;
        while (this.events.size >= this.maximumEntries) {
            this.events.delete(this.events.keys().next().value);
        }
        this.events.set(eventId, now + this.ttlSeconds);
        return true;
    }

    size() {
        return this.events.size;
    }
}

class SocketAuthorizationCache {
    constructor(maximumEntries = 5000) {
        this.maximumEntries = Math.max(2, Math.min(100000, Number.parseInt(String(maximumEntries), 10) || 5000));
        this.entries = new Map();
    }

    key(userId, threadId, tokenVersion) {
        const user = positiveInteger(userId);
        const thread = positiveInteger(threadId);
        const version = Number.parseInt(String(tokenVersion), 10);
        return user && thread && Number.isSafeInteger(version) && version >= 0
            ? `${user}:${thread}:${version}`
            : '';
    }

    set(userId, threadId, tokenVersion, lease) {
        const key = this.key(userId, threadId, tokenVersion);
        if (!key || !authorizationLeaseValid(lease, 0)) return false;
        this.entries.delete(key);
        while (this.entries.size >= this.maximumEntries) {
            this.entries.delete(this.entries.keys().next().value);
        }
        this.entries.set(key, { ...lease });
        return true;
    }

    get(userId, threadId, tokenVersion, now = Math.floor(Date.now() / 1000)) {
        const key = this.key(userId, threadId, tokenVersion);
        if (!key) return null;
        const lease = this.entries.get(key);
        if (!authorizationLeaseValid(lease, now)) {
            this.entries.delete(key);
            return null;
        }
        return { ...lease };
    }

    invalidateThreadUser(userId, threadId) {
        const prefix = `${positiveInteger(userId) || 0}:${positiveInteger(threadId) || 0}:`;
        for (const key of this.entries.keys()) if (key.startsWith(prefix)) this.entries.delete(key);
    }

    invalidateUser(userId) {
        const prefix = `${positiveInteger(userId) || 0}:`;
        for (const key of this.entries.keys()) if (key.startsWith(prefix)) this.entries.delete(key);
    }

    clear() {
        this.entries.clear();
    }
}

/**
 * A bounded deny fence for events that were signed before a membership
 * revocation but arrive afterwards from another Redis publisher connection.
 */
class SocketRevocationCache {
    constructor(maximumEntries = 10000, ttlSeconds = 600) {
        this.maximumEntries = Math.max(2, Math.min(100000, Number.parseInt(String(maximumEntries), 10) || 10000));
        this.ttlSeconds = Math.max(60, Math.min(3600, Number.parseInt(String(ttlSeconds), 10) || 600));
        this.entries = new Map();
    }

    key(userId, threadId) {
        const user = positiveInteger(userId);
        const thread = positiveInteger(threadId);
        return user && thread ? `${user}:${thread}` : '';
    }

    purge(now) {
        for (const [key, expiresAt] of this.entries) {
            if (expiresAt <= now) this.entries.delete(key);
        }
    }

    revoke(userId, threadId, now = Math.floor(Date.now() / 1000)) {
        const key = this.key(userId, threadId);
        if (!key || !Number.isSafeInteger(now)) return false;
        this.purge(now);
        this.entries.delete(key);
        while (this.entries.size >= this.maximumEntries) {
            this.entries.delete(this.entries.keys().next().value);
        }
        this.entries.set(key, now + this.ttlSeconds);
        return true;
    }

    has(userId, threadId, now = Math.floor(Date.now() / 1000)) {
        const key = this.key(userId, threadId);
        if (!key || !Number.isSafeInteger(now)) return true;
        this.purge(now);
        return this.entries.has(key);
    }

    authorize(userId, threadId) {
        const key = this.key(userId, threadId);
        return key ? this.entries.delete(key) : false;
    }

    clear() {
        this.entries.clear();
    }
}

/**
 * A socket token lives for fifteen minutes, so a version revoked now can only be presented until then. The memory
 * is kept a little longer, so every token issued before the revocation has expired when it goes.
 */
const REVOKED_TOKEN_MEMORY_MS = 20 * 60 * 1000;

class SocketTokenVersionFloor {
    constructor({ now = () => Date.now(), ttlMs = REVOKED_TOKEN_MEMORY_MS } = {}) {
        this.now = now;
        this.ttlMs = ttlMs;
        this.entries = new Map();
    }

    /** Refuses tokens of this user below `version`. A later, lower revocation never lowers the floor. */
    remember(userId, version) {
        const user = positiveInteger(userId);
        if (!user || !Number.isSafeInteger(version) || version < 0) return false;
        const now = this.now();
        for (const [key, entry] of this.entries) {
            if (entry.expiresAt <= now) this.entries.delete(key);
        }
        const floor = Math.max(version, this.floor(user) ?? 0);
        this.entries.set(user, { version: floor, expiresAt: now + this.ttlMs });
        return true;
    }

    floor(userId) {
        const user = positiveInteger(userId);
        const entry = user ? this.entries.get(user) : undefined;
        if (!entry) return undefined;
        if (entry.expiresAt <= this.now()) {
            this.entries.delete(user);
            return undefined;
        }
        return entry.version;
    }

    refuses(userId, version) {
        const floor = this.floor(userId);
        return floor !== undefined && version < floor;
    }
}

module.exports = {
    SOCKET_AUDIENCE,
    SOCKET_EVENT_SCHEMA,
    SOCKET_ISSUER,
    SocketAuthorizationCache,
    SocketEventReplayCache,
    SocketRevocationCache,
    SocketTokenVersionFloor,
    authorizationLeaseValid,
    corsOriginList,
    createSocketEventEnvelope,
    createServiceSignature,
    loopbackBindHost,
    positiveInteger,
    readBoundedResponse,
    requireDistinctSecrets,
    requireSecret,
    serviceRequestHeaders,
    serviceSignaturePayload,
    validateRedisKey,
    validateSocketEvent,
    verifySocketEventEnvelope,
    verifySocketToken,
};
