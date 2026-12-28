import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course, CourseSyllabusItem } from '../src/types/index.ts';
import {
    catalogueJoinMeeting,
    catalogueOffersJoin,
    catalogueSessionMeetings,
    courseNoLiveMeeting,
    decideJoin,
    formatMeetingDays as formatDays,
    formatMeetingStart,
    formatMeetingStartCompact,
    isMeetingLive,
    isPageMeeting,
    nextCourseMeeting,
    pageMeetings,
    slotName,
    syllabusUnitSchedule,
    unitMeetsLive,
    upcomingCourseMeetings,
    type CatalogueCourse,
    type UnitSchedule,
} from '../src/features/lms/utils/liveMeetings.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const NOW = Date.parse('2026-12-07T12:00:00Z');
const MINUTE = 60_000;
const at = (ms: number) => new Date(ms).toISOString().replace('.000Z', 'Z');
const LINK = 'https://zoom.example/j/123';

const row = (fields: Partial<CourseSyllabusItem> & { id: number }): CourseSyllabusItem =>
    ({ title: `Row ${fields.id}`, occurrences: [], ...fields }) as CourseSyllabusItem;

const course = (syllabus: CourseSyllabusItem[], extra: Partial<Course> = {}) =>
    ({ id: 74, slug: 'course-b', type: 'live', syllabus, ...extra }) as Course;

const unit = (fields: Partial<UnitSchedule> = {}): UnitSchedule => ({
    id: 1,
    timeSlots: false,
    zoomMeeting: false,
    dated: false,
    ...fields,
});

const live = { type: 'live' as const };
const selfPaced = { type: 'self-paced' as const };
const dripped = { type: 'self-paced' as const, content_locking: true };

// Rule 3, one test per row.

test('rule 3: a unit with time slots meets live in every kind of course', () => {
    for (const kind of [live, selfPaced, dripped, { type: 'webinar' as const }]) {
        assert.equal(unitMeetsLive(unit({ timeSlots: true }), kind), true);
    }
});

test('rule 3: a unit with a Zoom meeting meets live, even undated in a self-paced course', () => {
    assert.equal(unitMeetsLive(unit({ zoomMeeting: true }), live), true);
    assert.equal(unitMeetsLive(unit({ zoomMeeting: true }), selfPaced), true);
    assert.equal(unitMeetsLive(unit({ zoomMeeting: true, dated: true }), dripped), true);
});

test('rule 3: a dated unit is a session', () => {
    for (const kind of [live, selfPaced, { type: 'series' as const }, { type: 'event' as const }]) {
        assert.equal(unitMeetsLive(unit({ dated: true }), kind), true);
    }
});

test('rule 3: a date is a session even under the old drip flag (P10 gave release its own field)', () => {
    assert.equal(unitMeetsLive(unit({ dated: true }), dripped), true);
    for (const flag of ['1', 1, true]) {
        assert.equal(
            unitMeetsLive(unit({ dated: true }), { type: 'self-paced', content_locking: flag }),
            true,
        );
    }
});

test('rule 3: nothing scheduled is a lesson in a self-paced course', () => {
    assert.equal(unitMeetsLive(unit(), selfPaced), false);
    assert.equal(unitMeetsLive(unit(), dripped), false);
});

test('rule 3: nothing scheduled elsewhere is a session to be announced', () => {
    for (const kind of [live, { type: 'webinar' as const }, { type: 'cohort' as const }, {}]) {
        assert.equal(unitMeetsLive(unit(), kind), true);
    }
});

test('rule 3: the "no live meeting" list makes an unscheduled unit a lesson', () => {
    assert.equal(unitMeetsLive(unit({ id: 9 }), live, new Set([9])), false);
    assert.equal(unitMeetsLive(unit({ id: 8 }), live, new Set([9])), true);
});

test('rule 3: the "no live meeting" list cannot hide a meeting', () => {
    const listed = new Set([1]);
    assert.equal(unitMeetsLive(unit({ dated: true }), live, listed), true);
    assert.equal(unitMeetsLive(unit({ timeSlots: true }), live, listed), true);
    assert.equal(unitMeetsLive(unit({ zoomMeeting: true }), live, listed), true);
});

test('rule 3: the stored "no live meeting" list is read from the course by default (P7)', () => {
    const marked = { ...live, structure: { pages: [], no_meeting: [9] } };
    assert.equal(unitMeetsLive(unit({ id: 9 }), marked), false);
    assert.equal(unitMeetsLive(unit({ id: 8 }), marked), true);
    assert.equal(unitMeetsLive(unit({ id: 9, dated: true }), marked), true);
    // An explicit list still wins, as before.
    assert.equal(unitMeetsLive(unit({ id: 9 }), marked, new Set()), true);
    assert.equal(courseNoLiveMeeting(marked), courseNoLiveMeeting(marked), 'one set per list');
    assert.equal(courseNoLiveMeeting(live).size, 0);
});

test('rule 3 reads slots, Zoom and dates from a unit of the course read', () => {
    assert.deepEqual(syllabusUnitSchedule(row({ id: 3 })), unit({ id: 3 }));
    assert.equal(
        syllabusUnitSchedule(row({ id: 3, occurrences: [row({ id: 4 })] })).timeSlots,
        true,
    );
    assert.equal(syllabusUnitSchedule(row({ id: 3, zoom_mode: 'generated' })).zoomMeeting, true);
    assert.equal(syllabusUnitSchedule(row({ id: 3, zoom_mode: 'manual' })).zoomMeeting, true);
    assert.equal(
        syllabusUnitSchedule(row({ id: 3, zoom_mode: 'none', zoom_join_url: LINK })).zoomMeeting,
        false,
    );
    // A read from before the mode was named: a link is a meeting.
    assert.equal(syllabusUnitSchedule(row({ id: 3, zoom_join_url: LINK })).zoomMeeting, true);
    assert.equal(
        syllabusUnitSchedule(row({ id: 3, start_date: '2026-12-19 16:00:00' })).dated,
        true,
    );
    assert.equal(syllabusUnitSchedule(row({ id: 3, start_date: 'TBA' })).dated, false);
});

// The next meeting.

test('the next meeting is the soonest of any session, whatever the outline order', () => {
    const later = row({ id: 1, start_time: at(NOW + 3 * 86_400_000), zoom_join_url: LINK });
    const sooner = row({ id: 2, start_time: at(NOW + 86_400_000), zoom_join_url: LINK });
    const next = nextCourseMeeting(course([later, sooner]), NOW);
    assert.equal(next?.meeting.unit.id, 2);
    assert.equal(next?.meeting.slot, null);
    assert.deepEqual(
        next?.sessionMeetings.map((meeting) => meeting.unit.id),
        [2],
    );
});

test('a session held at two times: the soonest slot, with both slots listed by time', () => {
    const japan = row({ id: 22, title: 'Japan-friendly discussion', duration_minutes: 30 });
    const main = row({ id: 21, title: 'Main session', duration_minutes: 90 });
    japan.start_time = at(NOW + 2 * 86_400_000);
    main.start_time = at(NOW + 86_400_000);
    main.zoom_join_url = LINK;
    const session = row({ id: 20, title: 'Session 2', occurrences: [japan, main] });
    const next = nextCourseMeeting(course([session]), NOW);
    assert.equal(next?.meeting.unit.id, 20);
    assert.equal(next?.meeting.slot?.title, 'Main session');
    assert.equal(next?.meeting.joinUrl, LINK);
    assert.deepEqual(
        next?.sessionMeetings.map((meeting) => meeting.slot?.title),
        ['Main session', 'Japan-friendly discussion'],
    );
    // The slot keeps its own length and never borrows another slot's link.
    assert.equal(next?.sessionMeetings[1].endMs, Date.parse(japan.start_time) + 30 * MINUTE);
    assert.equal(next?.sessionMeetings[1].joinUrl, '');
});

test("a slot never borrows its session's meeting link", () => {
    const slot = row({ id: 31, start_time: at(NOW + 3_600_000) });
    const session = row({ id: 30, zoom_join_url: LINK, zoom_mode: 'manual', occurrences: [slot] });
    assert.equal(nextCourseMeeting(course([session]), NOW)?.meeting.joinUrl, '');
});

test('a slot that has ended gives way to the next slot of the same session', () => {
    const done = row({ id: 41, start_time: at(NOW - 3 * 3_600_000), duration_minutes: 90 });
    const coming = row({ id: 42, start_time: at(NOW + 3_600_000) });
    const next = nextCourseMeeting(course([row({ id: 40, occurrences: [done, coming] })]), NOW);
    assert.equal(next?.meeting.slot?.id, 42);
    assert.equal(next?.sessionMeetings.length, 1);
});

test('the live window runs from ten minutes before the start until the end', () => {
    const start = NOW + 20 * MINUTE;
    const meeting = { startMs: start, endMs: start + 90 * MINUTE };
    assert.equal(isMeetingLive(meeting, start - 11 * MINUTE), false);
    assert.equal(isMeetingLive(meeting, start - 10 * MINUTE), true);
    assert.equal(isMeetingLive(meeting, start + 89 * MINUTE), true);
    assert.equal(isMeetingLive(meeting, start + 90 * MINUTE), false);
});

test('a meeting under way stays the next meeting until it ends', () => {
    const running = row({ id: 1, start_time: at(NOW - 30 * MINUTE), duration_minutes: 90 });
    const tomorrow = row({ id: 2, start_time: at(NOW + 86_400_000) });
    const next = nextCourseMeeting(course([tomorrow, running]), NOW);
    assert.equal(next?.meeting.unit.id, 1);
    assert.equal(isMeetingLive(next!.meeting, NOW), true);
    // Without a length a meeting lasts an hour, as on the rest of the course page.
    const short = row({ id: 3, start_time: at(NOW - 59 * MINUTE) });
    assert.equal(nextCourseMeeting(course([short]), NOW)?.meeting.unit.id, 3);
    assert.equal(nextCourseMeeting(course([short]), NOW + 2 * MINUTE), null);
});

test('a meeting without a link has no join address of its own', () => {
    // The read for someone who may not view the content carries no link at all.
    const withheld = row({ id: 1, start_time: at(NOW + 3_600_000), zoom_mode: 'generated' });
    assert.equal(nextCourseMeeting(course([withheld]), NOW)?.meeting.joinUrl, '');
    const unsafe = row({ id: 2, start_time: at(NOW + 3_600_000), zoom_join_url: 'javascript:x' });
    assert.equal(nextCourseMeeting(course([unsafe]), NOW)?.meeting.joinUrl, '');
});

test('nothing upcoming: no next meeting', () => {
    assert.equal(nextCourseMeeting(course([]), NOW), null);
    const past = row({ id: 1, start_time: at(NOW - 86_400_000) });
    const toBeAnnounced = row({ id: 2 });
    assert.equal(nextCourseMeeting(course([past, toBeAnnounced]), NOW), null);
});

test('only units that meet live have meetings', () => {
    const lesson = row({ id: 1 });
    const question = row({
        id: 2,
        occurrences: [row({ id: 3, start_time: at(NOW + 7_200_000) })],
    });
    const meetings = upcomingCourseMeetings(
        course([lesson, question], { type: 'self-paced' }),
        NOW,
    );
    assert.deepEqual(
        meetings.map((meeting) => meeting.slot?.id ?? meeting.unit.id),
        [3],
    );
});

// A unit's own page (lessons plan 6.2): its own meetings, or when it was held.

test("a session's page has its own meetings until the last of them ends", () => {
    const main = row({ id: 51, title: 'Main session', start_time: at(NOW + 86_400_000) });
    const japan = row({ id: 52, title: 'Japan', start_time: at(NOW + 2 * 86_400_000) });
    main.zoom_join_url = LINK;
    const session = row({ id: 50, occurrences: [main, japan] });
    const other = row({ id: 60, start_time: at(NOW + 3_600_000) });
    const kind = { type: 'live' as const };
    const page = pageMeetings(kind, session, NOW);
    assert.equal(page.held, null);
    assert.deepEqual(
        page.own?.sessionMeetings.map((meeting) => meeting.slot?.title),
        ['Main session', 'Japan'],
    );
    assert.equal(page.own?.meeting.joinUrl, LINK);
    // The course's next meeting (another session, an hour away) is not the page's own.
    const next = nextCourseMeeting(course([session, other]), NOW);
    assert.equal(next?.meeting.unit.id, 60);
    assert.equal(isPageMeeting(next!.meeting, page.own), false);
    assert.equal(isPageMeeting(page.own!.meeting, page.own), true);
    // Once both slots are over the page says when it was held: the first and the last start.
    const after = pageMeetings(kind, session, NOW + 3 * 86_400_000);
    assert.equal(after.own, null);
    assert.deepEqual(after.held, {
        firstMs: Date.parse(main.start_time),
        lastMs: Date.parse(japan.start_time),
    });
});

test("a time slot's page has that slot's meeting alone", () => {
    const main = row({ id: 51, title: 'Main session', start_time: at(NOW - 3 * 3_600_000) });
    const japan = row({ id: 52, title: 'Japan', start_time: at(NOW + 86_400_000) });
    const session = row({ id: 50, occurrences: [main, japan] });
    const kind = { type: 'live' as const };
    const onJapan = pageMeetings(kind, { ...japan, parent: session }, NOW);
    assert.deepEqual(
        onJapan.own?.sessionMeetings.map((meeting) => meeting.slot?.id),
        [52],
    );
    // The main slot is over, though its session still meets at the other time.
    const onMain = pageMeetings(kind, { ...main, parent: session }, NOW);
    assert.equal(onMain.own, null);
    assert.deepEqual(onMain.held, {
        firstMs: Date.parse(main.start_time),
        lastMs: Date.parse(main.start_time),
    });
    assert.notEqual(pageMeetings(kind, session, NOW).own, null);
});

test('a page with no date yet, or a unit that does not meet live, says nothing of a time', () => {
    assert.deepEqual(pageMeetings({ type: 'live' }, row({ id: 1 }), NOW), {
        own: null,
        held: null,
    });
    // An undated lesson in a self-paced course is not a meeting at all.
    assert.deepEqual(pageMeetings(selfPaced, row({ id: 2 }), NOW), { own: null, held: null });
    // A dated unit was a meeting, the old drip flag notwithstanding (P10).
    const dated = row({ id: 3, start_time: at(NOW - 86_400_000) });
    assert.equal(pageMeetings(dripped, dated, NOW).held?.firstMs, Date.parse(dated.start_time));
});

test('a session with an undated time slot beside past ones was not held yet', () => {
    const past = row({ id: 51, title: 'Main session', start_time: at(NOW - 2 * 86_400_000) });
    const undated = row({ id: 52, title: 'To follow' });
    const session = row({ id: 50, occurrences: [past, undated] });
    assert.deepEqual(pageMeetings(live, session, NOW), { own: null, held: null });
    // The past slot's own page was held.
    assert.equal(
        pageMeetings(live, { ...past, parent: session }, NOW).held?.firstMs,
        Date.parse(past.start_time),
    );
});

test('the days a page was held are one day or a range in the reader zone', () => {
    // ICU sets thin spaces around the range's dash, plain ones in older versions.
    const formatMeetingDays = (...args: Parameters<typeof formatDays>) =>
        formatDays(...args).replace(/\s/g, ' ');
    const first = Date.parse('2026-11-21T16:00:00Z');
    const second = Date.parse('2026-11-21T23:30:00Z');
    // One day in London, two in Berlin, where the second slot falls after midnight.
    assert.equal(formatMeetingDays(first, second, 'Europe/London', 'en-GB'), '21 November 2026');
    assert.equal(
        formatMeetingDays(first, second, 'Europe/Berlin', 'en-GB'),
        '21 – 22 November 2026',
    );
    assert.equal(formatMeetingDays(second, second, 'Europe/Berlin', 'de-DE'), '22. November 2026');
    assert.equal(
        formatMeetingDays(first, Date.parse('2026-12-01T16:00:00Z'), 'Europe/Berlin', 'en-GB'),
        '21 November – 1 December 2026',
    );
});

// Times in the reader's zone, on either side of the date line.

test('the start is shown in the reader zone with the zone named', () => {
    const start = Date.parse('2026-12-19T16:00:00Z');
    assert.equal(formatMeetingStart(start, 'Europe/Berlin', 'en-GB'), 'Sat 19 Dec, 17:00 CET');
    assert.equal(
        formatMeetingStart(start, 'Europe/Berlin', 'en-GB', 'long'),
        'Saturday 19 December at 17:00 CET',
    );
    assert.equal(formatMeetingStart(start, 'Europe/Berlin', 'de-DE'), 'Sa., 19. Dez., 17:00 MEZ');
});

test('the compact start for a narrow bar has the day, month and time in the reader zone', () => {
    const start = Date.parse('2026-12-19T16:00:00Z');
    assert.equal(formatMeetingStartCompact(start, 'Europe/Warsaw', 'en-GB'), '19 Dec, 17:00');
    assert.equal(formatMeetingStartCompact(start, 'Pacific/Kiritimati', 'en-GB'), '20 Dec, 06:00');
});

test('either side of the date line the same meeting falls on different days', () => {
    const start = Date.parse('2026-12-19T16:00:00Z');
    assert.equal(
        formatMeetingStart(start, 'Pacific/Kiritimati', 'en-GB'),
        'Sun 20 Dec, 06:00 GMT+14',
    );
    assert.equal(
        formatMeetingStart(start, 'Pacific/Pago_Pago', 'en-GB'),
        'Sat 19 Dec, 05:00 GMT-11',
    );
    // Which meeting is next never depends on the zone.
    const meeting = row({ id: 1, start_time: at(start) });
    assert.equal(nextCourseMeeting(course([meeting]), NOW)?.meeting.startMs, start);
});

// The join address.

const joinCourse = (startMs: number, fields: Partial<CourseSyllabusItem> = {}) =>
    course([
        row({ id: 5, slug: 'session-5', start_time: at(startMs), zoom_join_url: LINK, ...fields }),
    ]);

test('join: someone who may not view the content is never sent to a meeting', () => {
    const live = joinCourse(NOW - 5 * MINUTE);
    assert.deepEqual(
        decideJoin({ course: live, canViewContent: false, signedIn: false, nowMs: NOW }),
        {
            kind: 'sign-in',
        },
    );
    assert.deepEqual(
        decideJoin({ course: live, canViewContent: false, signedIn: true, nowMs: NOW }),
        {
            kind: 'course',
        },
    );
});

test('join: a live meeting, or one within the hour, opens the meeting', () => {
    const viewer = { canViewContent: true, signedIn: true, nowMs: NOW };
    for (const start of [NOW - 30 * MINUTE, NOW + 5 * MINUTE, NOW + 60 * MINUTE]) {
        assert.deepEqual(decideJoin({ course: joinCourse(start), ...viewer }), {
            kind: 'meeting',
            url: LINK,
        });
    }
    // A public course: signed-out visitors may view the content, so they join too.
    assert.deepEqual(
        decideJoin({ course: joinCourse(NOW), canViewContent: true, signedIn: false, nowMs: NOW }),
        { kind: 'meeting', url: LINK },
    );
});

test("join: a meeting further off opens the session's page", () => {
    const decision = decideJoin({
        course: joinCourse(NOW + 61 * MINUTE),
        canViewContent: true,
        signedIn: true,
        nowMs: NOW,
    });
    assert.equal(decision.kind, 'page');
    assert.equal(decision.kind === 'page' && decision.session.id, 5);
});

test('join: a slot without a link opens its own page', () => {
    const slot = row({ id: 51, slug: 'japan-friendly', start_time: at(NOW + 10 * MINUTE) });
    const session = row({ id: 50, occurrences: [slot] });
    const decision = decideJoin({
        course: course([session]),
        canViewContent: true,
        signedIn: true,
        nowMs: NOW,
    });
    assert.equal(decision.kind === 'page' && decision.session.id, 51);
    // Further off, the session's page, which lists every slot.
    const later = decideJoin({
        course: course([session]),
        canViewContent: true,
        signedIn: true,
        nowMs: NOW - 2 * 3_600_000,
    });
    assert.equal(later.kind === 'page' && later.session.id, 50);
});

test('join: a session without a link inside the hour opens its page', () => {
    const decision = decideJoin({
        course: joinCourse(NOW + 10 * MINUTE, { zoom_join_url: undefined }),
        canViewContent: true,
        signedIn: true,
        nowMs: NOW,
    });
    assert.equal(decision.kind === 'page' && decision.session.id, 5);
});

test('join: nothing upcoming opens the course page', () => {
    const past = joinCourse(NOW - 3 * 3_600_000);
    assert.deepEqual(
        decideJoin({ course: past, canViewContent: true, signedIn: true, nowMs: NOW }),
        {
            kind: 'course',
        },
    );
});

// The catalogue: dates and slots from the list read, never a link.

const listed = (extra: CatalogueCourse): CatalogueCourse => ({ type: 'live', ...extra });

test('catalogue: one meeting per session from upcoming_sessions, Join from thirty minutes', () => {
    const entry = listed({
        upcoming_sessions: [
            { session_id: 2, title: 'Second', start_time: at(NOW + 86_400_000) },
            {
                session_id: 1,
                title: 'First',
                start_time: at(NOW + 20 * MINUTE),
                duration_minutes: 90,
            },
        ],
    });
    const meetings = catalogueSessionMeetings(entry, NOW);
    assert.deepEqual(
        meetings.map((meeting) => [meeting.sessionId, meeting.title]),
        [
            [1, 'First'],
            [2, 'Second'],
        ],
    );
    assert.equal(catalogueOffersJoin(meetings[0], NOW), true);
    assert.equal(catalogueOffersJoin(meetings[0], NOW - 11 * MINUTE), false);
    assert.equal(catalogueOffersJoin(meetings[1], NOW), false);
    assert.equal(catalogueJoinMeeting(entry, NOW)?.sessionId, 1);
    assert.equal(catalogueJoinMeeting(entry, NOW - 11 * MINUTE), null);
    // No field of a catalogue meeting can carry a link.
    assert.deepEqual(Object.keys(meetings[0]).sort(), [
        'endMs',
        'occurrenceId',
        'sessionId',
        'startMs',
        'title',
    ]);
});

test('catalogue: a session under way comes from upcoming_occurrences and keeps its title', () => {
    const entry = listed({
        // The list read's upcoming_sessions start after the read: session 7 has its later slot.
        upcoming_sessions: [
            {
                session_id: 7,
                occurrence_id: 72,
                title: 'Sitzung 2',
                start_time: at(NOW + 86_400_000),
            },
        ],
        upcoming_occurrences: [
            {
                session_id: 7,
                occurrence_id: 71,
                title: 'Main session',
                session_title: 'Session 2',
                start_time: at(NOW - 15 * MINUTE),
                duration_minutes: 90,
            },
            {
                session_id: 7,
                occurrence_id: 72,
                title: 'Japan-friendly discussion',
                session_title: 'Session 2',
                start_time: at(NOW + 86_400_000),
                duration_minutes: 30,
            },
            {
                session_id: 8,
                occurrence_id: 0,
                title: 'Session 3',
                session_title: 'Session 3',
                start_time: at(NOW - 2 * 3_600_000),
                duration_minutes: 60,
            },
        ],
    });
    const meetings = catalogueSessionMeetings(entry, NOW);
    assert.deepEqual(
        meetings.map((meeting) => [meeting.sessionId, meeting.occurrenceId, meeting.title]),
        [[7, 71, 'Sitzung 2']],
    );
    assert.equal(catalogueJoinMeeting(entry, NOW)?.occurrenceId, 71);
});

test('catalogue: the summary fields of an older list read still count', () => {
    const entry = listed({
        next_session_id: 4,
        next_session_title: 'Opening',
        next_session_date: '2026-12-07 12:20:00',
        next_session_duration_minutes: 45,
    });
    const [meeting] = catalogueSessionMeetings(entry, NOW);
    assert.equal(meeting.sessionId, 4);
    assert.equal(meeting.endMs - meeting.startMs, 45 * MINUTE);
    assert.equal(catalogueJoinMeeting(entry, NOW)?.title, 'Opening');
});

test('catalogue: dated sessions of a self-paced course meet live, drip flag or not (P10)', () => {
    const entry = listed({
        type: 'self-paced',
        content_locking: '1',
        upcoming_sessions: [
            { session_id: 1, title: 'Lesson released', start_time: at(NOW + 5 * MINUTE) },
            {
                session_id: 2,
                occurrence_id: 3,
                title: 'Question hour',
                start_time: at(NOW + 10 * MINUTE),
            },
        ],
    });
    assert.deepEqual(
        catalogueSessionMeetings(entry, NOW).map((meeting) => meeting.sessionId),
        [1, 2],
    );
});

test('a slot is named by its own words when its title repeats the session title', () => {
    const session = row({ id: 1, title: 'The Concept of Freedom' });
    const name = (title: string) => slotName({ unit: session, slot: row({ id: 2, title }) });
    assert.equal(
        name('The Concept of Freedom \u2014 First session (BEYOND)'),
        'First session (BEYOND)',
    );
    assert.equal(name('The Concept of Freedom \u2013 Asia'), 'Asia');
    assert.equal(name('the concept of freedom: Europe'), 'Europe');
    assert.equal(name('The Concept of Freedom - Americas'), 'Americas');
    assert.equal(name('The Concept of Freedom \u00b7 Late'), 'Late');
    assert.equal(name('The Concept of Freedom | Early'), 'Early');
});

test('a slot keeps its whole title when there is nothing to strip', () => {
    const session = row({ id: 1, title: 'Week 1' });
    const name = (title: string) => slotName({ unit: session, slot: row({ id: 2, title }) });
    assert.equal(name('Main session'), 'Main session');
    // A longer word that starts with the session title is not a repeat of it.
    assert.equal(name('Week 10 \u2014 Review'), 'Week 10 \u2014 Review');
    // Words after the title without a separator are part of one title.
    assert.equal(name('Week 1 opening'), 'Week 1 opening');
    // A hyphen or an en dash without spaces joins a range or a word; it does not separate.
    assert.equal(name('Week 1-2 review'), 'Week 1-2 review');
    assert.equal(name('Week 1\u20132 review'), 'Week 1\u20132 review');
    assert.equal(
        slotName({ unit: row({ id: 1, title: 'Self' }), slot: row({ id: 2, title: 'Self-care' }) }),
        'Self-care',
    );
    // Nothing after the separator: the slot is still named.
    assert.equal(name('Week 1 \u2014 '), 'Week 1 \u2014');
    assert.equal(name('Week 1'), 'Week 1');
});

test('a session without slots is named by its own title', () => {
    assert.equal(slotName({ unit: row({ id: 1, title: ' Week 2 ' }), slot: null }), 'Week 2');
});
