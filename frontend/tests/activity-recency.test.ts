import assert from 'node:assert/strict';
import test from 'node:test';
import {
    RECENTLY_ACTIVE_WINDOW_MS,
    isRecentlyBumped,
} from '../src/features/activity/utils/activityRecency.ts';

// The server sends both dates with their offset, for example "2026-12-20T10:00:00+01:00".
const at = (iso: string) => Date.parse(iso);
const DAY = 24 * 60 * 60 * 1000;
const now = at('2026-12-26T12:00:00+01:00');

test('a thread answered within three days is recently active', () => {
    const created = at('2025-06-01T09:00:00+02:00');
    assert.equal(isRecentlyBumped(created, at('2026-12-24T11:00:00+01:00'), now), true);
    assert.equal(RECENTLY_ACTIVE_WINDOW_MS, 3 * DAY);
    assert.equal(isRecentlyBumped(created, now - 3 * DAY, now), true);
});

test('a thread last answered longer ago is not labelled, however old its reply', () => {
    const created = at('2025-06-01T09:00:00+02:00');
    assert.equal(isRecentlyBumped(created, now - 3 * DAY - 1000, now), false);
    assert.equal(isRecentlyBumped(created, at('2025-07-02T08:00:00+02:00'), now), false);
});

test('a thread that was never answered is not labelled', () => {
    const created = at('2026-12-25T08:00:00+01:00');
    assert.equal(isRecentlyBumped(created, created, now), false);
    assert.equal(isRecentlyBumped(created, created + 30_000, now), false);
});

test('an unreadable date is not labelled', () => {
    assert.equal(isRecentlyBumped(Number.NaN, now, now), false);
    assert.equal(isRecentlyBumped(now - DAY, Number.NaN, now), false);
});

test('a reply stamped a little after this device clock still counts as recent', () => {
    const created = at('2025-06-01T09:00:00+02:00');
    assert.equal(isRecentlyBumped(created, now + 5 * 60_000, now), true);
});
