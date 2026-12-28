import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createMessageSendIdempotencyKey,
    getMessageSendRetryIdentity,
    type MessageSendLogicalPayload,
} from '../src/features/messaging/messageSendReliability.ts';

const payload: MessageSendLogicalPayload = {
    renderedMessage: '<p>Hello</p>',
    attachmentData: {
        attachmentId: 71,
        url: 'https://example.test/file.pdf',
        type: 'application/pdf',
        name: 'file.pdf',
    },
    replyToData: { id: 42, name: 'Ernest', content: '<p>Quoted</p>' },
    recipients: [12, 34],
    threadId: null,
    isNewConversation: true,
};

test('identical logical sends retain the same retry key', () => {
    const keys = ['message-key-0001', 'message-key-0002'];
    const first = getMessageSendRetryIdentity(
        payload,
        null,
        () => keys.shift() || 'unexpected-key',
    );
    const retry = getMessageSendRetryIdentity(
        payload,
        first,
        () => keys.shift() || 'unexpected-key',
    );

    assert.equal(retry.key, first.key);
    assert.equal(retry.signature, first.signature);
    assert.deepEqual(keys, ['message-key-0002']);
});

test('a changed logical payload receives a fresh retry key', () => {
    const first = getMessageSendRetryIdentity(payload, null, () => 'message-key-0001');
    const changed = getMessageSendRetryIdentity(
        { ...payload, renderedMessage: '<p>Hello again</p>' },
        first,
        () => 'message-key-0002',
    );

    assert.notEqual(changed.signature, first.signature);
    assert.equal(changed.key, 'message-key-0002');
});

test('structured attachment retries use stable attachment identity rather than expiring URLs', () => {
    const first = getMessageSendRetryIdentity(payload, null, () => 'message-key-0001');
    const refreshedUrl = {
        ...payload,
        attachmentData: {
            ...payload.attachmentData!,
            url: 'https://example.test/file.pdf?expires=later',
        },
    };
    const retry = getMessageSendRetryIdentity(refreshedUrl, first, () => 'message-key-0002');

    assert.equal(retry.key, first.key);
    assert.equal(retry.signature, first.signature);
});

test('idempotency keys use UUIDs when available and valid entropy fallbacks otherwise', () => {
    const uuid = '123e4567-e89b-12d3-a456-426614174000';
    assert.equal(createMessageSendIdempotencyKey({ randomUUID: () => uuid }), uuid);

    const entropyFallback = createMessageSendIdempotencyKey({
        getRandomValues: (bytes) => {
            bytes.fill(0xab);
            return bytes;
        },
    });
    assert.match(entropyFallback, /^[A-Za-z0-9_.:-]{16,128}$/);
    assert.equal(entropyFallback.length, 48);

    const compatibilityFallback = createMessageSendIdempotencyKey({});
    assert.match(compatibilityFallback, /^[A-Za-z0-9_.:-]{16,128}$/);
});

test('clearing retained identity after success forces a new key', () => {
    const first = getMessageSendRetryIdentity(payload, null, () => 'message-key-0001');
    const retainedIdentity = null;
    const next = getMessageSendRetryIdentity(payload, retainedIdentity, () => 'message-key-0002');

    assert.notEqual(next.key, first.key);
});
