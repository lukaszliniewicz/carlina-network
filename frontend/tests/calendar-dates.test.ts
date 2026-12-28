import assert from 'node:assert/strict';
import test from 'node:test';
import {
    addCalendarDays,
    normalizeUtcDateString,
    parseUtcDate,
    localCalendarDate,
} from '../src/shared/utils/calendarDates.ts';

test('both clients accept UTC transport forms without corrupting explicit zones', () => {
    for (const value of [
        '2026-10-10 12:00:00',
        '2026-10-10T12:00:00Z',
        '2026-10-10T14:00:00+02:00',
    ]) {
        assert.equal(parseUtcDate(value)?.toISOString(), '2026-10-10T12:00:00.000Z');
    }
    assert.equal(normalizeUtcDateString(' 2026-10-10 '), '2026-10-10T00:00:00Z');
    assert.equal(parseUtcDate(null), null);
    assert.equal(parseUtcDate('invalid'), null);
});

test('date arithmetic crosses DST, month and leap-year boundaries without timezone shifts', () => {
    assert.equal(addCalendarDays('2026-03-29', 1), '2026-03-30');
    assert.equal(addCalendarDays('2026-10-25', -1), '2026-10-24');
    assert.equal(addCalendarDays('2028-02-28', 1), '2028-02-29');
    assert.equal(addCalendarDays('2026-12-31', 1), '2027-01-01');
    assert.equal(addCalendarDays('invalid', 1), '');
});

test("the access limit names the reader's calendar date, not the UTC date", () => {
    // Early on 1 January in the reader's zone it is still 1 January there, whatever the UTC date says.
    assert.equal(localCalendarDate(new Date(2027, 0, 1, 0, 30)), '2027-01-01');
    assert.equal(localCalendarDate(new Date(2026, 11, 31, 23, 59)), '2026-12-31');
});
