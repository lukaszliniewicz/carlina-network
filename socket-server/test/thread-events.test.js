'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { deliverThreadEvent } = require('../thread-events');

// Stands in for the socket.io server: it records what is sent to each room.
function fakeIo() {
    const sent = [];
    return {
        sent,
        to(room) {
            return { emit: (event, payload) => sent.push({ room, event, payload }) };
        },
    };
}

// Stands in for the revocation cache: a [member, thread] pair listed here has lost access.
function dependencies(io, revoked = []) {
    const pairs = new Set(revoked.map(([userId, threadId]) => `${userId}:${threadId}`));
    const joined = [];
    return {
        joined,
        io,
        revocationCache: { has: (userId, threadId) => pairs.has(`${userId}:${threadId}`) },
        emitMessageToJoinedRecipientSockets: async (recipients, threadId, message) => {
            joined.push({ recipients, threadId, message });
        },
    };
}

const message = {
    id: 44,
    thread_id: 12,
    sender_id: 7,
    message: { rendered: '&lt;anna@example.org&gt;' },
    date: '2026-12-25T10:00:00+00:00',
    iarf_likes: [],
};

function newMessage(overrides = {}) {
    return {
        type: 'new_message',
        thread_id: 12,
        sender_id: 7,
        sender_name: 'Ann',
        preview: 'Hello',
        message,
        recipients: [7, 9],
        ...overrides,
    };
}

test('a notice carries the typed preview and name as plain text, only folding whitespace', async () => {
    const io = fakeIo();
    const deps = dependencies(io);
    await deliverThreadEvent(
        newMessage({
            sender_name: '  Ann &  <Bo>\n',
            preview: ' <anna@example.org>\n\tTom &amp; Jerry ',
        }),
        12,
        [7, 9],
        deps,
    );
    assert.deepEqual(io.sent, [{
        room: 'user_9',
        event: 'thread_updated',
        payload: {
            thread_id: 12,
            message_id: 44,
            sender_id: 7,
            sender_name: 'Ann & <Bo>',
            preview: '<anna@example.org> Tom &amp; Jerry',
        },
    }]);
    assert.equal(deps.joined.length, 1);
});

test('without a preview, the rendered text stands in, with its markup removed', async () => {
    const io = fakeIo();
    await deliverThreadEvent(
        newMessage({ preview: '', message: { ...message, message: { rendered: '<p>Hi &amp; bye</p>' } } }),
        12,
        [7, 9],
        dependencies(io),
    );
    assert.equal(io.sent[0].payload.preview, 'Hi & bye');
});

test('a member whose access was revoked receives no notice, and the others still do', async () => {
    const io = fakeIo();
    await deliverThreadEvent(newMessage({ recipients: [7, 9, 11] }), 12, [7, 9, 11], dependencies(io, [[9, 12]]));
    assert.deepEqual(io.sent.map((item) => item.room), ['user_11']);
});

test('a deleted message is announced by id, and not to a revoked member', async () => {
    const io = fakeIo();
    await deliverThreadEvent(
        { type: 'message_deleted', thread_id: 12, message_id: 44, recipients: [7, 9] },
        12,
        [7, 9],
        dependencies(io, [[9, 12]]),
    );
    assert.deepEqual(io.sent, [{
        room: 'user_7',
        event: 'message_deleted',
        payload: { threadId: 12, messageId: 44 },
    }]);
});

test('a read receipt refreshes only the reader, and only while the reader still has access', async () => {
    const io = fakeIo();
    await deliverThreadEvent(
        { type: 'message_read', thread_id: 12, user_id: 9, time: '2026-12-25 10:00:00', recipients: [7, 9] },
        12,
        [7, 9],
        dependencies(io),
    );
    assert.deepEqual(io.sent, [{ room: 'user_9', event: 'thread_read_sync', payload: { threadId: 12 } }]);
});

test('an edit is announced by ids only, to every member including the editor, and not to a revoked one', async () => {
    const io = fakeIo();
    const deps = dependencies(io, [[11, 12]]);
    await deliverThreadEvent(
        { type: 'message_updated', thread_id: 12, message_id: 44, recipients: [7, 9, 11] },
        12,
        [7, 9, 11],
        deps,
    );
    assert.deepEqual(io.sent, [
        { room: 'user_7', event: 'message_updated', payload: { threadId: 12, messageId: 44 } },
        { room: 'user_9', event: 'message_updated', payload: { threadId: 12, messageId: 44 } },
    ]);
    assert.equal(deps.joined.length, 0);
});

test('an edit never produces a notice, a new message or a thread update', async () => {
    const io = fakeIo();
    await deliverThreadEvent(
        { type: 'message_updated', thread_id: 12, message_id: 44, recipients: [7, 9] },
        12,
        [7, 9],
        dependencies(io),
    );
    const names = new Set(io.sent.map((item) => item.event));
    assert.deepEqual([...names], ['message_updated']);
});
