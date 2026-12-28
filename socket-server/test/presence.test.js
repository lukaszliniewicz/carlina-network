'use strict';

const assert = require('node:assert/strict');
const { test } = require('node:test');
const http = require('node:http');
const { Presence, askListing, listingFromResponse } = require('../presence');
const { createServiceSignature } = require('../security');

const KEY = 'iarf:user_statuses';
const TTL = 90;

// A Redis stand-in with the commands the relay's Redis account may run on the presence hash, and no others: a
// module that needs more fails here as it would on the server.
class FakeRedis {
    constructor() {
        this.hashes = new Map();
        this.expiries = new Map();
    }

    fields(key) {
        if (!this.hashes.has(key)) this.hashes.set(key, new Map());
        return this.hashes.get(key);
    }

    async hgetall(key) {
        return this.hash(key);
    }

    async hset(key, values) {
        for (const [field, value] of Object.entries(values)) this.fields(key).set(field, String(value));
        return Object.keys(values).length;
    }

    async hdel(key, ...fields) {
        if (fields.length === 0) throw new Error("ERR wrong number of arguments for 'hdel' command");
        return fields.filter((field) => this.fields(key).delete(field)).length;
    }

    async expire(key, seconds) {
        this.expiries.set(key, seconds);
        return 1;
    }

    /** What happens when the expiry runs out. */
    runOut(key) {
        this.hashes.delete(key);
        this.expiries.delete(key);
    }

    /** What is in the hash right now, as a plain object. */
    hash(key = KEY) {
        return Object.fromEntries(this.fields(key));
    }
}

test('a relay that starts empties the list an earlier relay left behind', async () => {
    const redis = new FakeRedis();
    const earlier = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await earlier.setStatus(7, 'online');
    earlier.setListing(7, { listed: true, receipts: true });
    await earlier.setStatus(8, 'away');
    earlier.setListing(8, { listed: true, receipts: true });

    const restarted = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await restarted.clearOnStart();

    assert.deepEqual(restarted.listedSnapshot(), {});
    assert.deepEqual(redis.hash(), {});
});

test('a member who was connected before the restart is not listed until they reconnect', async () => {
    const redis = new FakeRedis();
    await new Presence({ redis, key: KEY, ttlSeconds: TTL }).setStatus(7, 'online');

    const restarted = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await restarted.clearOnStart();
    await restarted.setStatus(8, 'online');
    restarted.setListing(8, { listed: true, receipts: true });

    assert.deepEqual(restarted.listedSnapshot(), { 8: 'online' });
    assert.deepEqual(redis.hash(), { 8: 'online' });
});

test('a status is written with the short expiry, not a day', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });

    assert.equal(await presence.setStatus(7, 'online'), true);
    assert.equal(redis.hash()[7], 'online');
    assert.equal(redis.expiries.get(KEY), TTL);
});

test('setting the status a member already has reports no change and still renews the expiry', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await presence.setStatus(7, 'online');
    redis.expiries.delete(KEY);

    assert.equal(await presence.setStatus(7, 'online'), false);
    assert.equal(redis.expiries.get(KEY), TTL);
    assert.equal(await presence.setStatus(7, 'away'), true);
});

test('renewing writes every connected member again, so a lost hash comes back from this relay', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await presence.setStatus(7, 'online');
    await presence.setStatus(8, 'away');
    redis.runOut(KEY);

    await presence.renew();

    assert.deepEqual(redis.hash(), { 7: 'online', 8: 'away' });
    assert.equal(redis.expiries.get(KEY), TTL);
});

test('renewing with nobody connected writes nothing', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });

    await presence.renew();

    assert.equal(redis.hashes.has(KEY), false);
    assert.equal(redis.expiries.has(KEY), false);
});

test('a member who disconnects leaves the list, the hash and the listing', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await presence.setStatus(7, 'online');
    presence.setListing(7, { listed: true, receipts: true });
    await presence.setStatus(8, 'online');
    presence.setListing(8, { listed: true, receipts: true });

    await presence.remove(7);

    assert.deepEqual(presence.listedSnapshot(), { 8: 'online' });
    assert.deepEqual(redis.hash(), { 8: 'online' });
    assert.equal(presence.status(7), undefined);
    assert.equal(presence.isListed(7), false);
    assert.equal(presence.sendsReceipts(7), false);
});

test('a member who turned the listing off stays in the hash for the mail check but not in the online list', async () => {
    const redis = new FakeRedis();
    const presence = new Presence({ redis, key: KEY, ttlSeconds: TTL });
    await presence.setStatus(7, 'online');
    presence.setListing(7, { listed: false, receipts: true });
    await presence.setStatus(8, 'online');
    presence.setListing(8, { listed: true, receipts: true });

    assert.deepEqual(redis.hash(), { 7: 'online', 8: 'online' });
    assert.deepEqual(presence.listedSnapshot(), { 8: 'online' });
    assert.equal(presence.isListed(7), false);
});

test('the listing and the read receipts are kept apart', () => {
    const presence = new Presence({ redis: new FakeRedis(), key: KEY, ttlSeconds: TTL });

    presence.setListing(7, { listed: false, receipts: true });
    assert.equal(presence.isListed(7), false);
    assert.equal(presence.sendsReceipts(7), true);

    presence.setListing(8, { listed: true, receipts: false });
    assert.equal(presence.isListed(8), true);
    assert.equal(presence.sendsReceipts(8), false);
});

test('a change of listing is reported only when it changes', () => {
    const presence = new Presence({ redis: new FakeRedis(), key: KEY, ttlSeconds: TTL });

    assert.equal(presence.setListing(7, { listed: true, receipts: true }), true);
    assert.equal(presence.setListing(7, { listed: true, receipts: false }), false);
    assert.equal(presence.setListing(7, { listed: false, receipts: false }), true);
    assert.equal(presence.setListing(7, { listed: false, receipts: false }), false);
});

test('an answer that could not be had keeps the listing already known', () => {
    const presence = new Presence({ redis: new FakeRedis(), key: KEY, ttlSeconds: TTL });
    presence.setListing(7, { listed: true, receipts: true });

    assert.equal(presence.setListing(7, null), false);
    assert.equal(presence.isListed(7), true);
    assert.equal(presence.sendsReceipts(7), true);
});

test('with nothing known, an answer that could not be had hides the member and sends no receipts', () => {
    const presence = new Presence({ redis: new FakeRedis(), key: KEY, ttlSeconds: TTL });

    assert.equal(presence.setListing(9, null), false);
    assert.equal(presence.isListed(9), false);
    assert.equal(presence.sendsReceipts(9), false);
});

test('WordPress answers the listing and the receipts together; anything incomplete is unknown', () => {
    assert.deepEqual(listingFromResponse(200, '{"shows_online":true,"sends_receipts":false}'), { listed: true, receipts: false });
    assert.deepEqual(listingFromResponse(200, '{"shows_online":false,"sends_receipts":true}'), { listed: false, receipts: true });
    assert.equal(listingFromResponse(200, '{"shows_online":true}'), null);
    assert.equal(listingFromResponse(200, '{"shows_online":"true","sends_receipts":true}'), null);
    assert.equal(listingFromResponse(200, 'not json'), null);
    assert.equal(listingFromResponse(403, ''), null);
    assert.equal(listingFromResponse(500, ''), null);
});

test('a WordPress from before the switches lists every member and lets them send receipts', () => {
    assert.deepEqual(listingFromResponse(404, ''), { listed: true, receipts: true });
});

test('asks WordPress with a signed request and reads its answer', async (t) => {
    const secret = 'a-service-secret-of-more-than-thirty-two-characters';
    const route = '/iarf/v1/socket/presence';
    const seen = [];
    let answer = { status: 200, body: JSON.stringify({ shows_online: true, sends_receipts: false }) };
    const server = http.createServer((request, response) => {
        let body = '';
        request.on('data', (chunk) => { body += chunk; });
        request.on('end', () => {
            seen.push({ method: request.method, url: request.url, headers: request.headers, body });
            response.writeHead(answer.status, { 'content-type': 'application/json' });
            response.end(answer.body);
        });
    });
    await new Promise((resolve) => { server.listen(0, '127.0.0.1', resolve); });
    t.after(() => server.close());
    t.mock.method(console, 'error', () => {});
    const options = {
        url: `http://127.0.0.1:${server.address().port}/wp-json${route}`,
        route,
        secret,
        keyId: 'relay-1',
        timeoutMs: 2000,
    };

    assert.deepEqual(await askListing(7, options), { listed: true, receipts: false });
    assert.equal(seen[0].method, 'POST');
    assert.equal(seen[0].body, '{"user_id":7}');
    assert.equal(seen[0].headers['x-iarf-signature'], createServiceSignature(secret, {
        scope: 'socket_authorize',
        method: 'POST',
        path: route,
        timestamp: Number(seen[0].headers['x-iarf-timestamp']),
        nonce: seen[0].headers['x-iarf-nonce'],
        body: seen[0].body,
        keyId: 'relay-1',
    }));

    answer = { status: 404, body: '{"code":"rest_no_route"}' };
    assert.deepEqual(await askListing(7, options), { listed: true, receipts: true }, 'A WordPress without the route lists everybody, as before.');
    answer = { status: 503, body: '' };
    assert.equal(await askListing(7, options), null, 'A failing WordPress gives no answer.');
    assert.equal(await askListing(7, { ...options, url: 'http://127.0.0.1:1/' }), null, 'An unreachable WordPress gives no answer.');
    assert.equal(console.error.mock.callCount(), 2, 'Each missing answer is logged.');
});
