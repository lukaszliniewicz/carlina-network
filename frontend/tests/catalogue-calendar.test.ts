import assert from 'node:assert/strict';
import test from 'node:test';

import {
    addMonths,
    calendarSessionDays,
    entriesByDay,
    monthWeeks,
    nextMonthWithEntries,
    safeTimeZone,
    zonedDay,
    type CalendarCourse,
    type CourseUpcomingOccurrence,
} from '../src/features/lms/pages/CourseCatalog/catalogueCalendarDates.ts';

const occurrence = (
    session: number,
    leaf: number,
    start: string,
    minutes = 60,
): CourseUpcomingOccurrence => ({
    session_id: session,
    occurrence_id: leaf === session ? 0 : leaf,
    title: `Slot ${leaf}`,
    session_title: `Session ${session}`,
    start_time: start,
    duration_minutes: minutes,
    permalink: `https://example.test/network/courses/c/content/slot-${leaf}/`,
});

const course = (id: number, title: string, occurrences: CourseUpcomingOccurrence[]) =>
    ({
        id,
        slug: `c-${id}`,
        title,
        upcoming_occurrences: occurrences,
    }) as unknown as CalendarCourse;

const NOW = Date.parse('2026-01-01T00:00:00Z');

test('days are bucketed in the display zone across a DST change', () => {
    // London moves to BST at 01:00 UTC on 29 March 2026.
    assert.equal(zonedDay(Date.parse('2026-03-28T23:30:00Z'), 'Europe/London'), '2026-03-28');
    assert.equal(zonedDay(Date.parse('2026-03-29T00:30:00Z'), 'Europe/London'), '2026-03-29');
    assert.equal(zonedDay(Date.parse('2026-03-29T23:30:00Z'), 'Europe/London'), '2026-03-30');
    // New York leaves DST on 1 November 2026: 04:30 UTC is still 31 October.
    assert.equal(zonedDay(Date.parse('2026-11-01T03:30:00Z'), 'America/New_York'), '2026-10-31');
    assert.equal(zonedDay(Date.parse('2026-11-01T05:30:00Z'), 'America/New_York'), '2026-11-01');
    // Auckland moves from UTC+12 to UTC+13 at 14:00 UTC on 26 September 2026:
    // 11:30 UTC is 23:30 on the 26th before it, and the next day 00:30 on the 28th.
    assert.equal(zonedDay(Date.parse('2026-09-26T11:30:00Z'), 'Pacific/Auckland'), '2026-09-26');
    assert.equal(zonedDay(Date.parse('2026-09-27T11:30:00Z'), 'Pacific/Auckland'), '2026-09-28');
});

test('one instant falls on different days either side of the date line', () => {
    const instant = Date.parse('2026-12-05T11:00:00Z');
    assert.equal(zonedDay(instant, 'Pacific/Kiritimati'), '2026-12-06'); // UTC+14
    assert.equal(zonedDay(instant, 'Pacific/Pago_Pago'), '2026-12-05'); // UTC-11
    assert.equal(zonedDay(instant, 'UTC'), '2026-12-05');
    const late = Date.parse('2026-12-31T23:30:00Z');
    assert.equal(zonedDay(late, 'Pacific/Kiritimati'), '2027-01-01');
    assert.equal(zonedDay(late, 'Pacific/Pago_Pago'), '2026-12-31');
});

test('slots of one session on one day form one entry; other days stay apart', () => {
    const courses = [
        course(1, 'Peace course', [
            occurrence(10, 101, '2026-03-28T22:00:00Z'),
            occurrence(10, 102, '2026-03-28T08:00:00Z'),
            occurrence(10, 103, '2026-03-29T00:30:00Z'),
            occurrence(11, 11, '2026-03-28T12:00:00Z', 90),
        ]),
    ];
    const london = calendarSessionDays(courses, 'Europe/London', NOW);
    assert.deepEqual(
        london.map((entry) => [entry.day, entry.sessionId, entry.slots.map((slot) => slot.leafId)]),
        [
            ['2026-03-28', 10, [102, 101]],
            ['2026-03-28', 11, [11]],
            ['2026-03-29', 10, [103]],
        ],
    );
    assert.equal(london[1].slots[0].endMs - london[1].slots[0].startMs, 90 * 60_000);
    assert.equal(london[1].slots[0].leafId, 11, 'a single session is its own slot');
    // In Tokyo (UTC+9) the 22:00 and 00:30 UTC slots fall on the 29th together.
    const tokyo = calendarSessionDays(courses, 'Asia/Tokyo', NOW);
    assert.deepEqual(
        tokyo.map((entry) => [entry.day, entry.slots.map((slot) => slot.leafId)]),
        [
            ['2026-03-28', [102]],
            ['2026-03-28', [11]],
            ['2026-03-29', [101, 103]],
        ],
    );
    assert.deepEqual([...entriesByDay(tokyo).keys()], ['2026-03-28', '2026-03-29']);
});

test('finished slots drop out, running ones stay, and bad times are ignored', () => {
    const now = Date.parse('2026-05-01T10:30:00Z');
    const courses = [
        course(1, 'A', [
            occurrence(1, 1, '2026-05-01T09:00:00Z'), // ended 10:00
            occurrence(2, 2, '2026-05-01T10:00:00Z'), // running until 11:00
            occurrence(3, 3, '2026-05-01T10:00:00Z', 0), // no length: an hour
            occurrence(4, 4, 'not a time'),
        ]),
    ];
    assert.deepEqual(
        calendarSessionDays(courses, 'UTC', now).map((entry) => entry.sessionId),
        [2, 3],
    );
});

test('month grids follow the first day of the week', () => {
    const days = (weeks: ReturnType<typeof monthWeeks>) =>
        weeks.map((week) => week.map((cell) => cell.day));
    const monday = days(monthWeeks('2026-03', 1));
    assert.equal(monday.length, 6);
    assert.deepEqual(monday[0], [null, null, null, null, null, null, '2026-03-01']);
    assert.deepEqual(monday.at(-1), ['2026-03-30', '2026-03-31', null, null, null, null, null]);
    const sunday = days(monthWeeks('2026-03', 0));
    assert.equal(sunday.length, 5);
    assert.equal(sunday[0][0], '2026-03-01');
    assert.equal(days(monthWeeks('2028-02', 1)).flat().filter(Boolean).length, 29, 'leap February');
    const keys = monthWeeks('2026-03', 1)
        .flat()
        .map((cell) => cell.key);
    assert.equal(new Set(keys).size, keys.length, 'cell keys are unique');
});

test('month stepping and the next month with sessions', () => {
    assert.equal(addMonths('2026-12', 1), '2027-01');
    assert.equal(addMonths('2026-01', -1), '2025-12');
    assert.equal(addMonths('2026-11', 12), '2027-11');
    const entries = calendarSessionDays(
        [
            course(1, 'A', [
                occurrence(1, 1, '2026-02-10T10:00:00Z'),
                occurrence(2, 2, '2026-05-10T10:00:00Z'),
            ]),
        ],
        'UTC',
        NOW,
    );
    assert.equal(nextMonthWithEntries(entries, '2026-01', '2027-01'), '2026-02');
    assert.equal(nextMonthWithEntries(entries, '2026-02', '2027-01'), '2026-05');
    assert.equal(nextMonthWithEntries(entries, '2026-05', '2027-01'), null);
    assert.equal(nextMonthWithEntries(entries, '2026-01', '2026-04'), '2026-02');
});

test('an unknown zone falls back to UTC', () => {
    assert.equal(safeTimeZone('Mars/Olympus_Mons'), 'UTC');
    assert.equal(zonedDay(Date.parse('2026-12-05T23:30:00Z'), 'Mars/Olympus_Mons'), '2026-12-05');
});
