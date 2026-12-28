import assert from 'node:assert/strict';
import test from 'node:test';
import { formatStoredUtcTime } from '../src/features/lms/utils/storedUtcTime.ts';

// The server writes expiries in UTC without a zone. A viewer in another zone must see the
// same instant shifted to their own clock, not the stored digits read as local time.
process.env.TZ = 'America/New_York';

const hourAndMinute: Intl.DateTimeFormatOptions = {
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
};

test('a stored UTC expiry shows on the viewer’s clock', () => {
    assert.equal(formatStoredUtcTime('2026-12-26 10:00:00', 'en-GB', hourAndMinute), '05:00');
});

test('a value that is not a time is not turned into one', () => {
    assert.equal(formatStoredUtcTime('', 'en-GB', hourAndMinute), null);
    assert.equal(formatStoredUtcTime('not a time', 'en-GB', hourAndMinute), null);
});
