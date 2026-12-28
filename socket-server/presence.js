'use strict';

const crypto = require('node:crypto');
const { readBoundedResponse, serviceRequestHeaders } = require('./security');

/**
 * Who is connected to this relay, and what others may see of each member.
 *
 * The Redis hash holds one field per connected member. The WordPress plugin reads it to tell whether a member
 * is connected (the unread-mail check), so every connected member stays in it. What others see is narrower: a
 * member who turned off "Show when I am online" is left out of the online list for everybody, and a member who
 * turned off "Send read receipts" has their reads kept from others. The relay is the only writer of the hash. It
 * empties the hash when it starts, and renews the hash's short expiry on every write and on a timer, so nothing
 * stays behind once the relay stops.
 *
 * The relay's Redis account may run HGET, HGETALL, HSET, HDEL and EXPIRE on this key and nothing else, so there is
 * no DEL and no transaction here.
 */
class Presence {
    constructor({ redis, key, ttlSeconds }) {
        this.redis = redis;
        this.key = key;
        this.ttlSeconds = ttlSeconds;
        this.statuses = new Map();
        this.listings = new Map();
    }

    async clearOnStart() {
        this.statuses.clear();
        this.listings.clear();
        const left = Object.keys(await this.redis.hgetall(this.key));
        if (left.length > 0) await this.redis.hdel(this.key, ...left);
    }

    /** Resolves true when the member's status changed, false when it was already this status. */
    async setStatus(userId, status) {
        const changed = this.statuses.get(userId) !== status;
        this.statuses.set(userId, status);
        await this.write({ [userId]: status });
        return changed;
    }

    /**
     * Records what WordPress says about a member: whether others see them in the online list, and whether they
     * send read receipts. An answer that could not be had keeps what is known; with nothing known, both count as
     * off. Returns true when the member's listing in the online list changed.
     */
    setListing(userId, answer) {
        const known = this.listings.get(userId);
        const next = answer
            ? { listed: answer.listed === true, receipts: answer.receipts === true }
            : (known ?? { listed: false, receipts: false });
        this.listings.set(userId, next);
        return (known?.listed === true) !== next.listed;
    }

    isListed(userId) {
        return this.listings.get(userId)?.listed === true;
    }

    sendsReceipts(userId) {
        return this.listings.get(userId)?.receipts === true;
    }

    async remove(userId) {
        this.statuses.delete(userId);
        this.listings.delete(userId);
        await this.redis.hdel(this.key, String(userId));
    }

    status(userId) {
        return this.statuses.get(userId);
    }

    /** The statuses of the connected members who are listed, keyed by member id. */
    listedSnapshot() {
        return Object.fromEntries([...this.statuses].filter(([userId]) => this.isListed(userId)));
    }

    /** Writes every connected member's status again and renews the expiry. Nothing is written with nobody connected. */
    async renew() {
        if (this.statuses.size === 0) return;
        await this.write(Object.fromEntries(this.statuses));
    }

    async write(statuses) {
        await this.redis.hset(this.key, statuses);
        await this.redis.expire(this.key, this.ttlSeconds);
    }
}

/**
 * Reads WordPress's answer about a member's listing and read receipts. A WordPress from before the switches has no
 * such route, so every member is listed and sends receipts, as before. An answer that is not complete returns null,
 * which means unknown.
 */
function listingFromResponse(status, body) {
    if (status === 404) return { listed: true, receipts: true };
    if (status !== 200) return null;
    try {
        const answer = JSON.parse(body);
        if (typeof answer?.shows_online !== 'boolean' || typeof answer?.sends_receipts !== 'boolean') return null;
        return { listed: answer.shows_online, receipts: answer.sends_receipts };
    } catch {
        return null;
    }
}

/**
 * Asks WordPress, with a signed request, whether a member is listed as online and sends read receipts. Null when the
 * answer could not be had; the log then says why, because the member stays out of the online list until it can.
 */
async function askListing(userId, { url, route, secret, keyId, timeoutMs }) {
    const body = JSON.stringify({ user_id: userId });
    const fields = {
        scope: 'socket_authorize',
        method: 'POST',
        path: route,
        timestamp: Math.floor(Date.now() / 1000),
        nonce: crypto.randomBytes(24).toString('base64url'),
        body,
        keyId,
    };
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: serviceRequestHeaders(secret, fields),
            body,
            redirect: 'error',
            signal: AbortSignal.timeout(timeoutMs),
        });
        const listing = listingFromResponse(response.status, response.ok ? await readBoundedResponse(response, 1024) : '');
        if (!listing) console.error(`WordPress gave no usable presence answer: ${response.status}`);
        return listing;
    } catch (error) {
        console.error('Unable to ask WordPress about presence:', error.message);
        return null;
    }
}

module.exports = { Presence, askListing, listingFromResponse };
