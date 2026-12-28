import assert from 'node:assert/strict';
import { test } from 'node:test';
import { buildRosterItemPayload } from '../src/features/groups/components/roster/rosterItemPayload.ts';
import type { RosterContainer } from '../src/api/roster.ts';
import type { RosterItemFormValues } from '../src/features/groups/components/roster/rosterModels.ts';

const container = { id: 3, container_type: 'schedule' } as RosterContainer;
const draft = (patch: Partial<RosterItemFormValues> = {}): RosterItemFormValues => ({
    name: 'Session',
    date: '2026-10-10T12:00',
    end_date: '',
    timezone: 'Europe/Warsaw',
    zoom_link: '',
    notes: '',
    status: 'Planned',
    manager_id: '7',
    participants: {},
    has_sessions: false,
    is_course: false,
    is_recurring: false,
    recurrence_type: 'weekly',
    recurrence_occurrences: 10,
    sessions: [],
    course_items: [],
    ...patch,
});

test('single item preserves wall time/timezone and omits an empty end time', () => {
    const input = draft();
    const before = structuredClone(input);
    const result = buildRosterItemPayload(container, input, true);
    assert.equal(result.date, input.date);
    assert.equal(result.timezone, 'Europe/Warsaw');
    assert.equal(result.end_date, undefined);
    assert.equal(result.manager_id, 7);
    assert.equal(result.roster_id, 3);
    assert.deepEqual(input, before);
});
test('participant serialization excludes blank roles and preserves guest and member identities', () => {
    const result = buildRosterItemPayload(
        container,
        draft({
            participants: {
                blank: { name: '   ', email: '', id: 0 },
                guest: { name: 'Guest', email: 'guest@example.test', id: 0 },
                member: { name: '', email: '', id: '12' },
            },
        }),
        false,
    );
    assert.deepEqual(result.participants, {
        guest: { name: 'Guest', email: 'guest@example.test', id: 0 },
        member: { name: '', email: '', id: 12 },
    });
});
test('duty containers use the canonical block name and retain both boundaries', () => {
    const result = buildRosterItemPayload(
        { ...container, container_type: 'duty_roster' },
        draft({ end_date: '2026-10-11T12:00' }),
        false,
    );
    assert.equal(result.name, 'Duty Block');
    assert.equal(result.end_date, '2026-10-11T12:00');
});
test('course occurrences preserve existing session IDs and discard empty occurrence dates', () => {
    const result = buildRosterItemPayload(
        container,
        draft({
            is_course: true,
            course_items: [
                {
                    name: 'Part one',
                    date: '',
                    sessions: [
                        { id: 19, name: '', date: '2026-10-10T12:00' },
                        { name: 'Blank', date: '' },
                    ],
                },
                { name: 'Part two', date: '2026-10-12T12:00', sessions: [] },
            ],
        }),
        true,
    );
    assert.equal(result.is_course, true);
    assert.deepEqual(result.items, [
        { name: 'Part one', sessions: [{ id: 19, name: 'Part one', date: '2026-10-10T12:00' }] },
        { name: 'Part two', date: '2026-10-12T12:00' },
    ]);
    assert.equal(result.date, undefined);
});
test('multi-session payload uses submitted flags and preserves session identity', () => {
    const result = buildRosterItemPayload(
        container,
        draft({
            has_sessions: true,
            sessions: [{ id: 29, name: 'Occurrence', date: '2026-10-10T12:00' }],
        }),
        true,
    );
    assert.equal(result.has_sessions, true);
    assert.deepEqual(result.sessions, [{ id: 29, name: 'Occurrence', date: '2026-10-10T12:00' }]);
    assert.equal(result.is_course, undefined);
});
test('recurrence is create-only and defaults an empty count to ten', () => {
    const input = draft({ is_recurring: true, recurrence_occurrences: '' });
    const created = buildRosterItemPayload(container, input, false);
    assert.equal(created.is_recurring, true);
    assert.equal(created.recurrence_occurrences, 10);
    assert.equal(created.recurrence_type, 'weekly');
    const edited = buildRosterItemPayload(container, input, true);
    assert.equal(edited.is_recurring, undefined);
    assert.equal(edited.date, input.date);
});
test('a course keeps the ids of its lessons, so a save changes them rather than replacing them', () => {
    const result = buildRosterItemPayload(
        container,
        draft({
            is_course: true,
            course_items: [
                { id: 41, name: 'Part one', date: '2026-10-10T12:00', sessions: [] },
                {
                    id: 42,
                    name: 'Part two',
                    date: '',
                    sessions: [{ id: 43, name: 'EU', date: '2026-10-12T12:00' }],
                },
            ],
        }),
        true,
    );
    assert.deepEqual(result.items, [
        { id: 41, name: 'Part one', date: '2026-10-10T12:00' },
        { id: 42, name: 'Part two', sessions: [{ id: 43, name: 'EU', date: '2026-10-12T12:00' }] },
    ]);
});
test('a lesson nobody touched sends no time, so it keeps its own zone', () => {
    const opened = [
        { id: 41, name: 'Part one', date: '2026-10-10T12:00', sessions: [] },
        {
            id: 42,
            name: 'Part two',
            date: '2026-10-12T12:00',
            sessions: [{ id: 43, name: 'EU', date: '2026-10-12T12:00' }],
        },
        { id: 44, name: 'Part three', date: '2026-10-19T12:00', sessions: [] },
    ];
    const edited = structuredClone(opened);
    edited[0].name = 'Part one, revised';
    edited[2].date = '2026-10-20T12:00';
    const result = buildRosterItemPayload(
        container,
        draft({
            is_course: true,
            course_items: [
                ...edited,
                { name: 'Part four', date: '2026-10-27T12:00', sessions: [] },
            ],
        }),
        true,
        { timezone: 'Europe/Warsaw', lessons: opened },
    );
    assert.deepEqual(result.items, [
        { id: 41, name: 'Part one, revised' },
        { id: 42 },
        { id: 44, date: '2026-10-20T12:00' },
        { name: 'Part four', date: '2026-10-27T12:00' },
    ]);
    assert.deepEqual(result.known_ids, [41, 42, 43, 44]);
});
test('with another time zone chosen, a course sends every time as the form shows it', () => {
    const lessons = [{ id: 41, name: 'Part one', date: '2026-10-10T12:00', sessions: [] }];
    const result = buildRosterItemPayload(
        container,
        draft({ is_course: true, timezone: 'Europe/London', course_items: lessons }),
        true,
        { timezone: 'Europe/Warsaw', lessons },
    );
    assert.equal(result.timezone, 'Europe/London');
    assert.deepEqual(result.items, [{ id: 41, date: '2026-10-10T12:00' }]);
});
test('of a lesson with several times, only the changed time is sent, and removing all of them says so', () => {
    const lesson = {
        id: 42,
        name: 'Part two',
        date: '2026-10-12T12:00',
        sessions: [
            { id: 43, name: 'EU', date: '2026-10-12T12:00' },
            { id: 45, name: 'US', date: '2026-10-12T20:00' },
        ],
    };
    const save = (edited: typeof lesson) =>
        buildRosterItemPayload(
            container,
            draft({ is_course: true, course_items: [edited] }),
            true,
            {
                timezone: 'Europe/Warsaw',
                lessons: [lesson],
            },
        ).items;
    const moved = structuredClone(lesson);
    moved.sessions[1].date = '2026-10-12T21:00';
    assert.deepEqual(save(moved), [
        { id: 42, sessions: [{ id: 43 }, { id: 45, date: '2026-10-12T21:00' }] },
    ]);
    assert.deepEqual(save({ ...lesson, sessions: [], date: '2026-10-13T12:00' }), [
        { id: 42, date: '2026-10-13T12:00', sessions: [] },
    ]);
});
test('an unknown manager is left out, so the server records the signed-in member', () => {
    const unknown = buildRosterItemPayload(container, draft({ manager_id: '' }), false);
    assert.equal('manager_id' in unknown, false);
    const known = buildRosterItemPayload(container, draft({ manager_id: '7' }), true);
    assert.equal(known.manager_id, 7);
});
