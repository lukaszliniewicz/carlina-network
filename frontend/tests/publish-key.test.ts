import test from 'node:test';
import assert from 'node:assert/strict';
import { createPublishKey, publishKeyFor } from '../src/shared/drafts/publishKey.ts';

const VALID = /^[A-Za-z0-9_.:-]{16,128}$/;

test('the same request keeps the key it was first sent with', () => {
    const keys = ['publish-key-0001-aaaa', 'publish-key-0002-bbbb'];
    const next = () => keys.shift() || 'unexpected-key';
    const first = publishKeyFor('{"content":"<p>Hi</p>"}', null, next);
    const retry = publishKeyFor('{"content":"<p>Hi</p>"}', first, next);

    assert.equal(retry, first);
    assert.equal(retry.key, 'publish-key-0001-aaaa');
    assert.deepEqual(keys, ['publish-key-0002-bbbb'], 'no second key was made');
});

test('a changed request gets a new key', () => {
    const first = publishKeyFor('{"content":"<p>Hi</p>"}', null, () => 'publish-key-0001-aaaa');
    const changed = publishKeyFor(
        '{"content":"<p>Hi again</p>"}',
        first,
        () => 'publish-key-0002-bbbb',
    );

    assert.equal(changed.key, 'publish-key-0002-bbbb');
    assert.equal(changed.signature, '{"content":"<p>Hi again</p>"}');
});

test('a key the browser cannot make from a UUID still meets the server pattern', () => {
    const uuid = '123e4567-e89b-12d3-a456-426614174000';
    assert.equal(createPublishKey({ randomUUID: () => uuid }), uuid);

    const fromBytes = createPublishKey({
        getRandomValues: (bytes) => {
            bytes.fill(0xab);
            return bytes;
        },
    });
    assert.match(fromBytes, VALID);
    assert.equal(fromBytes.length, 48);

    assert.match(createPublishKey({}), VALID);
    assert.match(
        createPublishKey({
            randomUUID: () => {
                throw new Error('no secure context');
            },
        }),
        VALID,
    );
});
