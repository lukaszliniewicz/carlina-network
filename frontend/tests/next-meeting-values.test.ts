import test from 'node:test';
import assert from 'node:assert/strict';
import {
    furtherDates,
    nextMeetingDate,
    suggestedDays,
} from '../src/features/groups/components/meetings/drafts/nextMeetingDates.ts';
import { movedStart } from '../src/features/groups/components/meetings/drafts/repeatValues.ts';
import { nextMeetingValues } from '../src/features/groups/components/meetings/drafts/nextMeetingValues.ts';

const WARSAW = 'Europe/Warsaw';
const at = (moment: string) => new Date(moment);

test('a month later means the same weekday of the month, at the same hour across a clock change', () => {
    // The third Sunday of March 2027 in winter time, then the third Sunday of April in summer time.
    assert.equal(
        nextMeetingDate('2027-03-21T15:00:00+00:00', WARSAW, 'monthly', at('2027-03-22T00:00:00Z')),
        '2027-04-18T14:00:00.000Z',
    );
    assert.equal(
        nextMeetingDate('2027-03-21T15:00:00+00:00', WARSAW, 'weekly', at('2027-03-22T00:00:00Z')),
        '2027-03-28T14:00:00.000Z',
    );
});

test('a fifth weekday is followed by the last one, and by a fifth again where there is one', () => {
    const start = '2027-01-31T10:00:00+00:00';
    assert.equal(
        nextMeetingDate(start, 'UTC', 'monthly', at('2027-02-01T00:00:00Z')),
        '2027-02-28T10:00:00.000Z',
    );
    assert.equal(
        nextMeetingDate(start, 'UTC', 'monthly', at('2027-05-01T00:00:00Z')),
        '2027-05-30T10:00:00.000Z',
    );
});

test('the day is the one on the calendar of the meeting, and the year may change', () => {
    // Half past midnight on Monday in Tokyo is still Sunday in UTC.
    assert.equal(
        nextMeetingDate(
            '2026-12-20T15:30:00+00:00',
            'Asia/Tokyo',
            'monthly',
            at('2026-12-27T00:00:00Z'),
        ),
        '2027-01-17T15:30:00.000Z',
    );
});

test('dates that have passed are skipped, and one that starts this minute has passed', () => {
    const start = '2026-01-04T12:00:00+00:00';
    assert.equal(
        nextMeetingDate(start, 'UTC', 'four_weeks', at('2026-12-27T00:00:00Z')),
        '2027-01-03T12:00:00.000Z',
    );
    assert.equal(
        nextMeetingDate(start, 'UTC', 'weekly', at('2026-01-11T12:00:00Z')),
        '2026-01-18T12:00:00.000Z',
    );
    assert.equal(nextMeetingDate(null, 'UTC', 'weekly'), null);
    assert.equal(nextMeetingDate('not a date', 'UTC', 'weekly'), null);
});

test('each day is suggested once, under the longest rhythm that reaches it', () => {
    assert.deepEqual(
        suggestedDays('2026-12-20T15:00:00+00:00', WARSAW, at('2026-12-27T18:00:00Z')),
        [
            { rhythm: 'fortnightly', day: '2027-01-03' },
            { rhythm: 'monthly', day: '2027-01-17' },
        ],
    );
    assert.deepEqual(
        suggestedDays('2026-12-06T15:00:00+00:00', WARSAW, at('2026-12-06T18:00:00Z')).map(
            ({ day }) => day,
        ),
        ['2026-12-13', '2026-12-20', '2027-01-03'],
    );
    assert.deepEqual(suggestedDays(null, WARSAW), []);
});

const meeting = {
    id: 31,
    group_id: 42,
    type_id: 4,
    title: 'Trustees, December',
    description: 'Monthly call',
    announcement: '<p>See you there</p>',
    status: 'scheduled',
    start_at: '2026-12-20T15:00:00+00:00',
    timezone: WARSAW,
    duration_minutes: 90,
    scheduling_poll_id: 12,
    zoom_meeting_id: '123',
    zoom_join_url: 'https://zoom.example/j/123',
    zoom_passcode: 'secret',
    zoom_created: true,
    storage_provider: 'gdrive' as const,
    gdrive_parent_id: 'materials',
    gdrive_folder_id: 'folder-of-december',
    calendar_event_id: 77,
    calendar_category_id: 9,
    export_to_calendar: true,
    calendar_audience: 'public' as const,
    share_zoom_with_calendar: false,
    notify_all: true,
    publish_activity: false,
    activity_id: 900,
    can_manage: true,
    notification_audience: 'selected' as const,
    reminders: {
        enabled: true,
        days_before: [7],
        audience: 'selected' as const,
        channels: ['email' as const],
    },
    artifacts: [
        {
            id: 1,
            meeting_id: 31,
            group_id: 42,
            kind: 'agenda' as const,
            title: 'Agenda',
            provider: 'gdrive' as const,
            origin: 'created_google',
            shared_with_calendar: false,
            sort_order: 0,
        },
        {
            id: 2,
            meeting_id: 31,
            group_id: 42,
            kind: 'minutes' as const,
            title: 'Minutes',
            provider: 'gdrive' as const,
            shared_with_calendar: false,
            sort_order: 1,
        },
    ],
};
const participants = [
    { user_id: 21, name: 'Member', role: 'participant', status: 'invited' },
    { user_id: 99, name: 'Guest', role: 'participant', status: 'invited' },
];
const type = { id: 4, group_id: 42, name: 'Board', default_calendar_category_id: 1 };
const source = {
    meeting,
    participants,
    folders: [{ id: 'root' }, { id: 'materials' }],
    usualFolder: 'root',
};
const now = at('2026-12-27T18:00:00Z');
type Types = Parameters<typeof nextMeetingValues>[1];

test('the settings of the meeting are taken over with a new date', () => {
    const values = nextMeetingValues(source, [type] as unknown as Types, 'gdrive', now);
    assert.equal(values.title, 'Trustees, December');
    assert.equal(values.description, 'Monthly call');
    assert.equal(values.announcement, '<p>See you there</p>');
    assert.equal(values.type_id, 4);
    assert.equal(values.schedule_mode, 'date');
    assert.equal(values.start_at, '2027-01-17T15:00:00.000Z');
    assert.equal(values.timezone, WARSAW);
    assert.equal(values.duration_minutes, 90);
    assert.deepEqual(values.participant_user_ids, [21, 99]);
    assert.equal(values.notification_audience, 'selected');
    assert.deepEqual(values.reminders, meeting.reminders);
    assert.equal(values.notify_all, true);
    assert.equal(values.export_to_calendar, true);
    assert.equal(values.calendar_category_id, 9);
    assert.equal(values.calendar_audience, 'public');
    assert.equal(values.share_zoom_with_calendar, false);
    assert.equal(values.gdrive_parent_id, 'materials');
    assert.equal(values.create_agenda, true);
});

test('what belongs to that one meeting stays with it', () => {
    const values = nextMeetingValues(source, [type] as unknown as Types, 'gdrive', now);
    assert.deepEqual(values.artifacts, []);
    assert.deepEqual(values.poll?.poll_options, []);
    // A Zoom meeting that was made for it is made again; its link and passcode are not reused.
    assert.equal(values.generate_zoom, true);
    assert.equal(values.zoom_join_url, '');
    assert.equal(values.zoom_passcode, '');
    const text = JSON.stringify(values);
    for (const own of ['folder-of-december', 'zoom.example', 'secret', '900', '"id"'])
        assert.equal(text.includes(own), false, own);
});

test('a link somebody typed is a standing room and stays', () => {
    const values = nextMeetingValues(
        { ...source, meeting: { ...meeting, zoom_created: false } },
        [],
        'gdrive',
        now,
    );
    assert.equal(values.generate_zoom, false);
    assert.equal(values.zoom_join_url, 'https://zoom.example/j/123');
    assert.equal(values.zoom_passcode, 'secret');
});

test('a deleted type, a folder that is not offered and a site without Drive fall back', () => {
    const other = { ...type, id: 5 };
    assert.equal(
        nextMeetingValues(source, [other, { ...type, id: 6 }] as unknown as Types, 'gdrive', now)
            .type_id,
        0,
    );
    assert.equal(nextMeetingValues(source, [other] as unknown as Types, 'gdrive', now).type_id, 5);
    assert.equal(
        nextMeetingValues({ ...source, folders: [{ id: 'root' }] }, [], 'gdrive', now)
            .gdrive_parent_id,
        '',
    );
    assert.equal(
        nextMeetingValues({ ...source, usualFolder: 'materials' }, [], 'gdrive', now)
            .gdrive_parent_id,
        '',
    );
    const local = nextMeetingValues(source, [], 'local', now);
    assert.equal(local.storage_provider, 'local');
    assert.equal(local.gdrive_parent_id, '');
    assert.equal(local.create_agenda, false);
});

test('further dates keep the hour of the meeting across a clock change', () => {
    assert.deepEqual(furtherDates('2027-02-21T15:00:00Z', WARSAW, 'monthly', 3), [
        '2027-03-21T15:00:00.000Z',
        '2027-04-18T14:00:00.000Z',
        '2027-05-16T14:00:00.000Z',
    ]);
    assert.deepEqual(furtherDates('2027-03-14T15:00:00Z', WARSAW, 'fortnightly', 2), [
        '2027-03-28T14:00:00.000Z',
        '2027-04-11T14:00:00.000Z',
    ]);
    assert.deepEqual(furtherDates(null, WARSAW, 'weekly', 2), []);
});

test('the further dates follow the first one, and wait while its field is being typed', () => {
    const values = {
        start_at: '2027-02-21T15:00:00Z',
        timezone: WARSAW,
        repeat: {
            rhythm: 'weekly',
            also_at: ['2027-02-28T15:00:00.000Z', '2027-03-07T15:00:00.000Z'],
        },
    } as Parameters<typeof movedStart>[0];
    assert.deepEqual(movedStart(values, { start_at: '2027-02-22T16:00:00Z' }, values).repeat, {
        rhythm: 'weekly',
        also_at: ['2027-03-01T16:00:00.000Z', '2027-03-08T16:00:00.000Z'],
    });
    assert.deepEqual(movedStart(values, { start_at: null }, values), { start_at: null });
    // In Tokyo the clocks do not change, in Warsaw they do: the zone decides about the hour.
    const spring = { ...values, repeat: { rhythm: 'monthly' as const, also_at: ['a', 'b'] } };
    assert.deepEqual(
        movedStart(spring, { timezone: 'Asia/Tokyo', start_at: '2027-02-21T07:00:00Z' }, spring)
            .repeat?.also_at,
        ['2027-03-21T07:00:00.000Z', '2027-04-18T07:00:00.000Z'],
    );
    assert.deepEqual(
        movedStart({ ...values, repeat: null }, { start_at: '2027-02-22T16:00:00Z' }, values),
        {
            start_at: '2027-02-22T16:00:00Z',
        },
    );
});

test('a date somebody left out stays out when the hour or the zone changes', () => {
    const start = { start_at: '2027-05-16T16:00:00Z', timezone: WARSAW };
    const all = furtherDates(start.start_at, WARSAW, 'monthly', 5);
    // As the server gives them back, without the third.
    const also_at = all
        .filter((_, step) => step !== 2)
        .map((date) => date.replace('.000Z', '+00:00'));
    const values = { ...start, repeat: { rhythm: 'monthly', also_at } } as Parameters<
        typeof movedStart
    >[0];
    const later = ['2027-06-20', '2027-07-18', '2027-09-19', '2027-10-17'];
    assert.deepEqual(
        movedStart(values, { start_at: '2027-05-16T16:30:00Z' }, start).repeat?.also_at,
        later.map((day) => `${day}T16:30:00.000Z`),
    );
    // The field was empty in between, so only the start given last says how the dates were counted.
    assert.deepEqual(
        movedStart({ ...values, start_at: null }, { start_at: '2027-05-16T17:00:00Z' }, start)
            .repeat?.also_at,
        later.map((day) => `${day}T17:00:00.000Z`),
    );
});

test('the next meeting has a post again and does not name the dates of the last series', () => {
    const post =
        '<p>Bring your reports.</p><p class="iarf-further-dates">Further dates: 17 January 2027</p>';
    const values = nextMeetingValues(
        { meeting: { ...meeting, announcement: post }, participants: [] },
        [],
        undefined,
    );
    assert.equal(values.announcement, '<p>Bring your reports.</p>');
    assert.equal(values.publish_activity, true);
});
