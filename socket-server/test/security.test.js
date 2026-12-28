'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const crypto = require('crypto');
const jwt = require('jsonwebtoken');
const {
    corsOriginList,
    SocketAuthorizationCache,
    SocketEventReplayCache,
    SocketRevocationCache,
    SocketTokenVersionFloor,
    authorizationLeaseValid,
    createSocketEventEnvelope,
    createServiceSignature,
    loopbackBindHost,
    readBoundedResponse,
    requireDistinctSecrets,
    requireSecret,
    serviceRequestHeaders,
    validateRedisKey,
    validateSocketEvent,
    verifySocketEventEnvelope,
    verifySocketToken,
} = require('../security');

const now = 1760000000;
const secret = '0123456789abcdef0123456789abcdef';
const validClaims = {
    id: 42,
    sub: '42',
    iss: 'iarf-network',
    aud: 'iarf-socket',
    iat: now - 5,
    nbf: now - 5,
    exp: now + 900,
    jti: '0123456789abcdef0123456789abcdef',
    ver: 3,
};

test('accepts a pinned HS256 socket token with complete claims', () => {
    const token = jwt.sign(validClaims, secret, { algorithm: 'HS256', noTimestamp: true });
    const verified = verifySocketToken(token, secret, { clockTimestamp: now });
    assert.equal(verified.userId, 42);
    assert.equal(verified.payload.ver, 3);
});

test('rejects the wrong algorithm, audience, subject, and expiration', () => {
    const cases = [
        jwt.sign(validClaims, secret, { algorithm: 'HS384', noTimestamp: true }),
        jwt.sign({ ...validClaims, aud: 'another-service' }, secret, { algorithm: 'HS256', noTimestamp: true }),
        jwt.sign({ ...validClaims, sub: '7' }, secret, { algorithm: 'HS256', noTimestamp: true }),
        jwt.sign({ ...validClaims, exp: now - 60 }, secret, { algorithm: 'HS256', noTimestamp: true }),
    ];

    for (const token of cases) {
        assert.throws(() => verifySocketToken(token, secret, { clockTimestamp: now }));
    }
});

test('builds the service HMAC over the exact body and REST route', () => {
    const fields = {
        scope: 'socket_authorize',
        method: 'POST',
        path: '/iarf/v1/socket/authorize-thread',
        timestamp: now,
        nonce: 'abcdefghijklmnopqrstuvwx',
        body: '{"thread_id":17,"token":"test-token"}',
        keyId: 'socket-authorize-current',
    };
    const canonical = [
        'IARF-HMAC-V1',
        fields.scope,
        fields.method,
        fields.path,
        String(fields.timestamp),
        fields.nonce,
        crypto.createHash('sha256').update(fields.body).digest('hex'),
    ].join('\n');
    const independent = `v1=${crypto.createHmac('sha256', secret).update(canonical).digest('hex')}`;

    assert.equal(createServiceSignature(secret, fields), independent);
    assert.deepEqual(serviceRequestHeaders(secret, fields), {
        'content-type': 'application/json',
        'x-iarf-timestamp': String(now),
        'x-iarf-nonce': fields.nonce,
        'x-iarf-key-id': fields.keyId,
        'x-iarf-signature': independent,
    });
    assert.notEqual(
        createServiceSignature(secret, { ...fields, body: `${fields.body} ` }),
        independent,
    );
    assert.throws(() => serviceRequestHeaders(secret, { ...fields, keyId: 'socket/current' }));
});

test('bounds the WordPress authorization response while streaming', async () => {
    assert.equal(
        await readBoundedResponse(new Response('{"allowed":true}'), 64),
        '{"allowed":true}',
    );
    await assert.rejects(
        readBoundedResponse(new Response('x'.repeat(65)), 64),
        /too large/i,
    );
});

test('fails closed for weak secrets and unsafe Redis identifiers', () => {
    assert.equal(requireSecret({ TEST_SECRET: secret }, 'TEST_SECRET'), secret);
    assert.throws(() => requireSecret({ TEST_SECRET: 'short' }, 'TEST_SECRET'));
    assert.doesNotThrow(() => requireDistinctSecrets(secret, `${secret}x`, 'FIRST', 'SECOND'));
    assert.throws(() => requireDistinctSecrets(secret, secret, 'FIRST', 'SECOND'));
    assert.equal(validateRedisKey('iarf:dev:statuses', 'fallback'), 'iarf:dev:statuses');
    assert.throws(() => validateRedisKey('unsafe key', 'fallback'));
    assert.equal(loopbackBindHost(undefined), '127.0.0.1');
    assert.equal(loopbackBindHost('::1'), '::1');
    assert.throws(() => loopbackBindHost('0.0.0.0'));
});

test('authenticates and validates a versioned Redis event envelope', () => {
    const event = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '0123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'message_deleted',
        thread_id: 12,
        message_id: 44,
        recipients: [7, 9],
    };
    const serialized = createSocketEventEnvelope(secret, 'socket-event-dev-current', event);
    const verified = verifySocketEventEnvelope(
        serialized,
        new Map([['socket-event-dev-current', secret]]),
        { clockTimestamp: now },
    );
    assert.deepEqual(verified, event);
    const tampered = JSON.parse(serialized);
    tampered.payload = tampered.payload.replace('"message_id":44', '"message_id":45');
    assert.throws(() => verifySocketEventEnvelope(
        JSON.stringify(tampered),
        new Map([['socket-event-dev-current', secret]]),
        { clockTimestamp: now },
    ));
    assert.throws(() => verifySocketEventEnvelope(
        serialized,
        new Map([['socket-event-dev-current', `${secret}x`]]),
        { clockTimestamp: now },
    ));
});

test('accepts a URL-free attachment hint on new-message events', () => {
    const event = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '4123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'new_message',
        thread_id: 12,
        sender_id: 7,
        sender_name: 'Sender',
        preview: 'Sent an attachment',
        recipients: [7, 9],
        message: {
            id: 44,
            thread_id: 12,
            sender_id: 7,
            message: { rendered: '' },
            date: '2026-09-05T20:00:00Z',
            iarf_likes: [],
            has_attachment: true,
        },
    };

    const serialized = createSocketEventEnvelope(secret, 'socket-event-dev-current', event);
    assert.deepEqual(
        verifySocketEventEnvelope(
            serialized,
            new Map([['socket-event-dev-current', secret]]),
            { clockTimestamp: now },
        ),
        event,
    );
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        message: { ...event.message, has_attachment: 'yes' },
    }));
});

test('accepts a listing change for one member and nothing more', () => {
    const event = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '2123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'presence_visibility_changed',
        user_id: 42,
        shows_online: false,
        sends_receipts: true,
    };
    const serialized = createSocketEventEnvelope(secret, 'socket-event-dev-current', event);
    assert.deepEqual(
        verifySocketEventEnvelope(serialized, new Map([['socket-event-dev-current', secret]]), { clockTimestamp: now }),
        event,
    );
    for (const bad of [
        { ...event, shows_online: 'no' },
        { ...event, sends_receipts: 'yes' },
        { ...event, user_id: 0 },
        { ...event, extra: true },
    ]) {
        assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', bad));
    }
});

test('accepts notification invalidations without exposing notification content', () => {
    const event = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '1123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'notification_changed',
        user_id: 42,
        notification_id: 91,
        change: 'created',
    };
    const serialized = createSocketEventEnvelope(secret, 'socket-event-dev-current', event);
    assert.deepEqual(
        verifySocketEventEnvelope(
            serialized,
            new Map([['socket-event-dev-current', secret]]),
            { clockTimestamp: now },
        ),
        event,
    );
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        notification_id: -1,
    }));
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        change: 'opened',
    }));
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        text: 'untrusted presentation',
    }));
});

test('accepts scoped task-board invalidations without task content', () => {
    const event = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '2123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'task_board_activity_changed',
        activity_id: 601,
        group_id: 10,
        change: 'task_completed',
        promoted: true,
        recipients: [8, 12],
    };
    const serialized = createSocketEventEnvelope(secret, 'socket-event-dev-current', event);
    assert.deepEqual(
        verifySocketEventEnvelope(
            serialized,
            new Map([['socket-event-dev-current', secret]]),
            { clockTimestamp: now },
        ),
        event,
    );
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        group_id: 0,
    }));
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        change: 'unexpected',
    }));
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        recipients: [],
    }));
    assert.throws(() => createSocketEventEnvelope(secret, 'socket-event-dev-current', {
        ...event,
        task_id: 243,
    }));
});

test('rejects stale, oversized, unknown, and malformed Redis events', () => {
    const base = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: 'abcdef0123456789abcdef0123456789',
        emitted_at: now,
        type: 'thread_access_revoked',
        thread_id: 8,
        user_id: 42,
    };
    const envelope = (event) => createSocketEventEnvelope(secret, 'event-key', event);
    assert.throws(() => verifySocketEventEnvelope(
        envelope({ ...base, emitted_at: now - 301 }),
        new Map([['event-key', secret]]),
        { clockTimestamp: now },
    ));
    assert.throws(() => verifySocketEventEnvelope(
        envelope({ ...base, type: 'unknown_event' }),
        new Map([['event-key', secret]]),
        { clockTimestamp: now },
    ));
    assert.throws(() => verifySocketEventEnvelope(
        envelope({ ...base, recipients: Array.from({ length: 1001 }, (_, index) => index + 1) }),
        new Map([['event-key', secret]]),
        { clockTimestamp: now },
    ));
    assert.throws(() => verifySocketEventEnvelope('x'.repeat(262145), new Map([['event-key', secret]])));
});

test('authorization leases and event replay claims have explicit bounds', () => {
    assert.equal(authorizationLeaseValid({ expiresAt: now + 1 }, now), true);
    assert.equal(authorizationLeaseValid({ expiresAt: now }, now), false);
    const replays = new SocketEventReplayCache(2, 60);
    assert.equal(replays.claim('0123456789abcdef0123456789abcdef', now), true);
    assert.equal(replays.claim('0123456789abcdef0123456789abcdef', now), false);
    assert.equal(replays.claim('1123456789abcdef0123456789abcdef', now), true);
    assert.equal(replays.claim('2123456789abcdef0123456789abcdef', now), true);
    assert.equal(replays.size(), 2);
    assert.equal(replays.claim('0123456789abcdef0123456789abcdef', now + 61), true);
});

test('positive authorization cache is fully keyed and explicitly invalidated', () => {
    const cache = new SocketAuthorizationCache(3);
    cache.set(42, 8, 3, { expiresAt: now + 30, policyVersion: '2.0.0' });
    assert.equal(cache.get(42, 8, 3, now)?.policyVersion, '2.0.0');
    assert.equal(cache.get(42, 8, 4, now), null);
    assert.equal(cache.get(42, 8, 3, now + 31), null);
    cache.set(42, 8, 3, { expiresAt: now + 30 });
    cache.set(42, 9, 3, { expiresAt: now + 30 });
    cache.invalidateThreadUser(42, 8);
    assert.equal(cache.get(42, 8, 3, now), null);
    assert.ok(cache.get(42, 9, 3, now));
    cache.invalidateUser(42);
    assert.equal(cache.get(42, 9, 3, now), null);
});

test('thread revocation fences delayed user-room events until reauthorization', () => {
    const revocations = new SocketRevocationCache(3, 600);
    assert.equal(revocations.has(42, 8, now), false);
    assert.equal(revocations.revoke(42, 8, now), true);
    assert.equal(revocations.has(42, 8, now + 599), true);
    assert.equal(revocations.has(42, 9, now + 599), false);
    assert.equal(revocations.authorize(42, 8), true);
    assert.equal(revocations.has(42, 8, now + 599), false);
    revocations.revoke(42, 8, now);
    assert.equal(revocations.has(42, 8, now + 601), false);
});

test('a message update carries only the thread, the message and its members', () => {
    const update = {
        schema: 'iarf.socket.event',
        version: 1,
        event_id: '0123456789abcdef0123456789abcdef',
        emitted_at: now,
        type: 'message_updated',
        thread_id: 12,
        message_id: 44,
        recipients: [7, 9],
    };
    assert.deepEqual(validateSocketEvent(update, { clockTimestamp: now }), update);
    const withTextOrPeople = [
        { sender_name: 'Ann' },
        { preview: 'Hello' },
        { message: { id: 44 } },
        { user_id: 7 },
        { time: '2026-12-25 10:00:00' },
    ];
    for (const extra of withTextOrPeople) {
        assert.throws(
            () => validateSocketEvent({ ...update, ...extra }, { clockTimestamp: now }),
            /Invalid socket event/,
            `refused: ${Object.keys(extra)[0]}`,
        );
    }
    assert.throws(() => validateSocketEvent({ ...update, message_id: 0 }, { clockTimestamp: now }), /Invalid socket event/);
    assert.throws(() => validateSocketEvent({ ...update, recipients: [7, 7] }, { clockTimestamp: now }), /Invalid socket event/);
});

test('a socket token version revoked for a user is refused until every token issued before it has expired', () => {
    let now = 1_000_000;
    const floor = new SocketTokenVersionFloor({ now: () => now });
    assert.equal(floor.refuses(7, 0), false, 'With nothing revoked every version is accepted.');
    assert.equal(floor.remember(7, 3), true);
    assert.equal(floor.refuses(7, 2), true, 'A token of the revoked version is refused.');
    assert.equal(floor.refuses(7, 3), false, 'A token issued after the revocation is accepted.');
    assert.equal(floor.refuses(8, 2), false, 'Another user is not affected.');
    floor.remember(7, 1);
    assert.equal(floor.refuses(7, 2), true, 'A later, lower revocation does not lower the floor.');
    now += 15 * 60 * 1000 + 30 * 1000;
    assert.equal(floor.refuses(7, 2), true, 'The memory outlives a token issued at the revocation.');
    now += 5 * 60 * 1000;
    assert.equal(floor.refuses(7, 2), false, 'Once the memory has passed, no token issued before the revocation is left.');
    assert.equal(floor.remember(7, -1), false, 'A version must be a non-negative integer.');
});

test('CORS_ORIGIN names the origins that may open the relay, with no default', () => {
    assert.throws(() => corsOriginList(undefined), /CORS_ORIGIN must name at least one origin/);
    assert.throws(() => corsOriginList(' , '), /CORS_ORIGIN must name at least one origin/);
    assert.deepEqual(
        corsOriginList(' https://a.example , https://b.example '),
        ['https://a.example', 'https://b.example'],
        'Entries are split on commas and trimmed.'
    );
});
