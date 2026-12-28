'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const { announceConnection, guardListener, registerThreadListeners } = require('../listeners');
const { Presence } = require('../presence');

// Stands in for a socket.io socket: it keeps the listeners it is given so a test
// can call them as socket.io would, and records what the server sends back.
function fakeSocket(userId = 7) {
    const listeners = new Map();
    const emitted = [];
    const rooms = new Set();
    return {
        data: { userId, authorizedThreads: new Map() },
        rooms,
        emitted,
        on(name, listener) {
            listeners.set(name, listener);
        },
        async join(room) {
            rooms.add(room);
        },
        async leave(room) {
            rooms.delete(room);
        },
        emit(event, payload) {
            emitted.push({ room: null, event, payload });
        },
        to(room) {
            return { emit: (event, payload) => emitted.push({ room, event, payload }) };
        },
        trigger(name, ...args) {
            return listeners.get(name)(...args);
        },
    };
}

// Authorisation stand-ins: a thread is readable only when it is in `allowed`.
function threadDeps(allowed) {
    return {
        async authorizeThreadForSocket(socket, threadId) {
            if (!allowed.includes(threadId)) return null;
            const lease = { expiresAt: Math.floor(Date.now() / 1000) + 30 };
            socket.data.authorizedThreads.set(threadId, lease);
            return lease;
        },
        async revokeThreadAccess(socket, threadId, reason = 'authorization_expired') {
            socket.data.authorizedThreads.delete(threadId);
            await socket.leave(`thread_${threadId}`);
            socket.emit('thread_authorization_error', { threadId, reason });
        },
    };
}

const malformedPayloads = [null, undefined, 7, 'thread-7', [], true];

test('malformed mark_read payloads are refused without rejecting the listener', async () => {
    for (const payload of malformedPayloads) {
        const socket = fakeSocket();
        registerThreadListeners(socket, threadDeps([42]));
        const acknowledgements = [];
        await assert.doesNotReject(
            socket.trigger('mark_read', payload, (result) => acknowledgements.push(result)),
            `mark_read with ${JSON.stringify(payload)} must not reject`,
        );
        assert.deepEqual(acknowledgements, [{ ok: false }]);
        assert.deepEqual(socket.emitted, []);
    }
});

test('malformed join and leave payloads are refused without rejecting the listener', async () => {
    for (const payload of malformedPayloads) {
        const socket = fakeSocket();
        registerThreadListeners(socket, threadDeps([42]));
        const acknowledgements = [];
        await assert.doesNotReject(
            socket.trigger('join_thread', payload, (result) => acknowledgements.push(result)),
        );
        await assert.doesNotReject(socket.trigger('leave_thread', payload));
        assert.deepEqual(acknowledgements, [{ ok: false }]);
        assert.deepEqual([...socket.rooms], []);
    }
});

// The thread room as socket.io reports it: the sockets that joined the room, with their ids and data.
function threadRoom(sockets) {
    return { in: (room) => ({ fetchSockets: async () => sockets.filter((socket) => socket.rooms.has(room)) }) };
}

async function joinThread(socket, id, userId) {
    socket.id = id;
    socket.data.userId = userId;
    await socket.join('thread_42');
    return socket;
}

// Read receipts: a member's switch decides whether their reads reach others.
function receiptsFor(switches) {
    return (readerId, memberId) => Boolean(switches[readerId]) && Boolean(switches[memberId]);
}

test('a read tells the others in the thread when both members send read receipts, and the reader\'s own devices too', async () => {
    const reader = await joinThread(fakeSocket(7), 'reader', 7);
    const ownDevice = await joinThread(fakeSocket(7), 'own-device', 7);
    const peer = await joinThread(fakeSocket(8), 'peer', 8);
    const room = [reader, ownDevice, peer];
    reader.nsp = threadRoom(room);
    registerThreadListeners(reader, { ...threadDeps([42]), canShareReadReceipt: receiptsFor({ 7: true, 8: true }) });
    const acknowledgements = [];
    await reader.trigger('mark_read', { threadId: '42' }, (result) => acknowledgements.push(result));

    assert.deepEqual(acknowledgements, [{ ok: true }]);
    assert.deepEqual(peer.emitted.map((entry) => [entry.event, entry.payload.threadId, entry.payload.userId]), [['message_read', 42, 7]]);
    assert.deepEqual(ownDevice.emitted.map((entry) => [entry.event, entry.payload.userId]), [['message_read', 7]]);
    assert.deepEqual(reader.emitted, [], 'the reader\'s own socket gets no copy and nothing goes out to the whole room');
});

test('a reader who sends no receipts tells nobody in the thread, though their own devices stay in step', async () => {
    const reader = await joinThread(fakeSocket(7), 'reader', 7);
    const ownDevice = await joinThread(fakeSocket(7), 'own-device', 7);
    const peer = await joinThread(fakeSocket(8), 'peer', 8);
    reader.nsp = threadRoom([reader, ownDevice, peer]);
    registerThreadListeners(reader, { ...threadDeps([42]), canShareReadReceipt: receiptsFor({ 7: false, 8: true }) });
    await reader.trigger('mark_read', { threadId: '42' }, () => {});

    assert.deepEqual(peer.emitted, []);
    assert.deepEqual(ownDevice.emitted.map((entry) => entry.event), ['message_read']);
});

test('a member who sends no receipts is not told when others read, and the reader\'s own devices still are', async () => {
    const reader = await joinThread(fakeSocket(7), 'reader', 7);
    const ownDevice = await joinThread(fakeSocket(7), 'own-device', 7);
    const peer = await joinThread(fakeSocket(8), 'peer', 8);
    reader.nsp = threadRoom([reader, ownDevice, peer]);
    registerThreadListeners(reader, { ...threadDeps([42]), canShareReadReceipt: receiptsFor({ 7: true, 8: false }) });
    await reader.trigger('mark_read', { threadId: '42' }, () => {});

    assert.deepEqual(peer.emitted, []);
    assert.deepEqual(ownDevice.emitted.map((entry) => entry.event), ['message_read']);
});

test('a listener failure is logged and does not escape the guard', async (t) => {
    const logged = [];
    t.mock.method(console, 'error', (...args) => logged.push(args));

    const guarded = guardListener('probe', async () => {
        throw new TypeError('boom');
    });
    await assert.doesNotReject(guarded());
    assert.equal(logged.length, 1);
    assert.match(String(logged[0][0]), /probe/);
    assert.equal(logged[0][1], 'boom');
});

test('a synchronous listener failure is logged and does not escape the guard', (t) => {
    const logged = [];
    t.mock.method(console, 'error', (...args) => logged.push(args));

    const guarded = guardListener('sync-probe', () => {
        throw new TypeError('sync boom');
    });
    assert.equal(guarded(), undefined);
    assert.equal(logged.length, 1);
    assert.equal(logged[0][1], 'sync boom');
});

// The part of server.js around a connection, with a hash in memory and a WordPress that answers when told to.
function connection({ connected = true } = {}) {
    const redis = { hset: async () => {}, hdel: async () => {}, expire: async () => {}, hgetall: async () => ({}) };
    const presence = new Presence({ redis, key: 'k', ttlSeconds: 60 });
    const said = [];
    const socket = { ...fakeSocket(7), connected };
    let answer;
    const answered = new Promise((resolve) => { answer = resolve; });
    const updateStatus = async (userId, status = 'online') => {
        if (await presence.setStatus(userId, status) && presence.isListed(userId)) said.push(status);
    };
    const applyListing = async (userId, listing) => {
        const wasListed = presence.isListed(userId);
        presence.setListing(userId, listing);
        if (wasListed !== presence.isListed(userId)) said.push(presence.isListed(userId) ? presence.status(userId) : 'offline');
    };
    return { presence, said, socket, answer, updateStatus, run: () => announceConnection(socket, { presence, fetchListing: () => answered, applyListing, updateStatus }) };
}

test('a member is announced once WordPress has answered', async () => {
    const { presence, said, socket, answer, run } = connection();
    const done = run();
    assert.deepEqual(said, []);
    answer({ listed: true, receipts: true });
    assert.equal(await done, true);
    assert.deepEqual(said, ['online']);
    assert.deepEqual(socket.emitted.at(-1).payload, presence.listedSnapshot());
});

test('a browser that has gone while WordPress was answering is not announced', async () => {
    const { presence, said, socket, answer, run } = connection();
    const done = run();
    socket.connected = false;
    answer({ listed: true, receipts: true });
    assert.equal(await done, false);
    assert.equal(presence.status(7), undefined);
    assert.deepEqual([said, socket.emitted], [[], []]);
});

test('a status that came before the answer reaches the others with the answer', async () => {
    const { said, answer, updateStatus, run } = connection();
    const done = run();
    await updateStatus(7, 'online');
    assert.deepEqual(said, []);
    answer({ listed: true, receipts: true });
    await done;
    assert.deepEqual(said, ['online']);
});

// socket.io drops an event that has no listener yet, and the browser joins a conversation the moment it connects.
test('every listener of a connection is there before the server waits for anything', () => {
    const source = fs.readFileSync(path.join(__dirname, '../server.js'), 'utf8');
    const start = source.indexOf("io.on('connection'");
    const handler = source.slice(start, source.indexOf("\nredisSub.on('close'", start));
    const waits = handler.indexOf('await announceConnection(');
    assert.ok(waits > 0);
    for (const listener of ["socket.on('client_active'", "socket.on('client_idle'", 'registerThreadListeners(socket', "socket.on('disconnect'"]) {
        const at = handler.indexOf(listener);
        assert.ok(at > 0 && at < waits, `${listener} comes first`);
    }
});
