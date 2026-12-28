import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course, CourseSyllabusItem } from '../src/types/index.ts';

import {
    buildCourseIcsCalendar,
    buildCourseSessionSummary,
    cardHasFutureDate,
    courseIcsFilename,
    describeCourseSession,
    escapeIcsText,
    flattenUpcomingCourseSessions,
    foldIcsLine,
    formatIcsUtc,
    googleCalendarUrlForSession,
    htmlToCalendarText,
    isSafeHttpUrl,
    outlookCalendarUrlsForSession,
    parseCourseSessionInstant,
    plainTextTitle,
    resolveSessionZoom,
    type CourseCalendarSession,
} from '../src/features/lms/utils/courseCalendarExport.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const NOW = Date.parse('2026-09-25T12:00:00Z');
const SITE = { origin: 'https://example.org', host: 'example.org' };

const item = (
    fields: Partial<CourseSyllabusItem> & { id: number; title: string },
): CourseSyllabusItem => ({ ...fields }) as CourseSyllabusItem;

const courseWith = (syllabus: CourseSyllabusItem[], extra: Partial<Course> = {}): Course =>
    ({
        id: 7,
        slug: 'autumn-series',
        title: 'Autumn Series',
        description: '<p>Course <strong>overview</strong>.</p>',
        permalink: 'https://example.org/network/courses/autumn-series/',
        syllabus,
        ...extra,
    }) as Course;

test('canonical start_time wins, legacy start_date is UTC, local display time is ignored', () => {
    assert.equal(
        parseCourseSessionInstant('2026-10-01T10:00:00Z'),
        Date.parse('2026-10-01T10:00:00Z'),
    );
    assert.equal(
        parseCourseSessionInstant('2026-10-01 10:00:00'),
        Date.parse('2026-10-01T10:00:00Z'),
    );
    assert.equal(
        parseCourseSessionInstant('2026-10-01T12:00:00+02:00'),
        Date.parse('2026-10-01T10:00:00Z'),
    );
    for (const bad of [
        undefined,
        null,
        '',
        'TBA',
        'soon',
        '2026-10-01',
        '2026-02-30',
        '2026-10-01 25:00:00',
        'next Friday',
    ]) {
        assert.equal(parseCourseSessionInstant(bad), null);
    }
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 1,
                title: 'Both stamps',
                start_time: '2026-10-01T10:00:00Z',
                start_date: '2020-01-01 10:00:00',
                start_time_local: '2099-01-01T10:00:00',
            }),
            item({
                id: 2,
                title: 'Legacy only',
                start_date: '2026-10-02 10:00:00',
                start_time_local: '2020-01-01T10:00:00',
            }),
        ]),
        NOW,
    );
    assert.deepEqual(
        sessions.map((session) => session.sessionId),
        [1, 2],
    );
    assert.equal(sessions[0].startMs, Date.parse('2026-10-01T10:00:00Z'));
    assert.equal(sessions[1].startMs, Date.parse('2026-10-02T10:00:00Z'));
});

test('flattening keeps future rows, drops past/invalid/TBA, dedupes ids and sorts', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 1,
                title: 'Past',
                start_time: '2026-09-01T10:00:00Z',
                duration_minutes: 60,
            }),
            item({
                id: 2,
                title: 'Ongoing counts as upcoming',
                start_time: '2026-09-25T11:30:00Z',
                duration_minutes: 60,
            }),
            item({ id: 3, title: 'TBA' }),
            item({ id: 4, title: 'Invalid', start_time: 'not-a-date' }),
            item({ id: 5, title: 'Future B', start_time: '2026-10-05T10:00:00Z' }),
            item({ id: 5, title: 'Duplicate id', start_time: '2026-10-06T10:00:00Z' }),
            item({ id: 6, title: 'Future A', start_time: '2026-10-01T10:00:00Z' }),
        ]),
        NOW,
    );
    assert.deepEqual(
        sessions.map((session) => session.sessionId),
        [2, 6, 5],
    );
});

test('parents with occurrences emit occurrences only, with own timing kept', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 10,
                title: 'Parent series',
                description: 'Parent blurb',
                start_time: '2026-10-01T10:00:00Z',
                duration_minutes: 30,
                zoom_join_url: 'https://zoom.us/j/parent',
                zoom_passcode: 'parent-code',
                occurrences: [
                    item({
                        id: 11,
                        title: 'Occurrence one',
                        description: 'Occurrence blurb',
                        start_time: '2026-10-02T10:00:00Z',
                        duration_minutes: 90,
                        zoom_join_url: 'https://zoom.us/j/one',
                        zoom_passcode: 'one-code',
                    }),
                    item({ id: 12, title: 'Occurrence past', start_time: '2026-09-01T10:00:00Z' }),
                    item({ id: 13, title: 'Occurrence TBA' }),
                ],
            }),
        ]),
        NOW,
    );
    assert.equal(sessions.length, 1);
    assert.equal(sessions[0].sessionId, 11);
    assert.equal(sessions[0].parentId, 10);
    assert.equal(sessions[0].description, 'Occurrence blurb');
    assert.equal(sessions[0].zoomUrl, 'https://zoom.us/j/one');
    assert.equal(sessions[0].zoomPasscode, 'one-code');
    assert.equal(sessions[0].endMs - sessions[0].startMs, 90 * 60000);
});

test('occurrences inherit only the parent display title, never joining fields', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 20,
                title: 'Parent',
                description: 'Parent blurb',
                permalink: 'https://example.org/network/courses/autumn-series/content/20/',
                manual_zoom_url: 'https://zoom.us/j/parent',
                manual_zoom_passcode: 'parent-code',
                occurrences: [
                    item({
                        id: 21,
                        title: '',
                        description: '',
                        start_time: '2026-10-03T10:00:00Z',
                        zoom_mode: 'none',
                        zoom_join_url: '',
                        zoom_passcode: '',
                    }),
                ],
            }),
        ]),
        NOW,
    );
    assert.equal(sessions.length, 1);
    assert.equal(sessions[0].title, 'Parent');
    assert.equal(sessions[0].description, undefined);
    assert.equal(sessions[0].permalink, undefined);
    assert.equal(sessions[0].zoomUrl, undefined);
    assert.equal(sessions[0].zoomPasscode, undefined);
});

test('an occurrence URL is never paired with a different parent passcode', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 22,
                title: 'Parent',
                description: 'Parent blurb',
                zoom_join_url: 'https://zoom.us/j/parent',
                zoom_passcode: 'parent-code',
                occurrences: [
                    item({
                        id: 23,
                        title: 'Own room, no code',
                        start_time: '2026-10-04T10:00:00Z',
                        zoom_join_url: 'https://zoom.us/j/own',
                    }),
                ],
            }),
        ]),
        NOW,
    );
    assert.equal(sessions.length, 1);
    assert.equal(sessions[0].zoomUrl, 'https://zoom.us/j/own');
    assert.equal(sessions[0].zoomPasscode, undefined);
    assert.equal(sessions[0].description, undefined);
});

test('duration uses the real value with a safe fallback instead of inventing recurrence', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({ id: 31, title: 'No duration', start_time: '2026-10-01T10:00:00Z' }),
            item({
                id: 32,
                title: 'Legacy duration field',
                start_time: '2026-10-02T10:00:00Z',
                duration: 45,
            }),
            item({
                id: 33,
                title: 'Zero duration',
                start_time: '2026-10-03T10:00:00Z',
                duration_minutes: 0,
            }),
            item({
                id: 34,
                title: 'Absurd duration',
                start_time: '2026-10-04T10:00:00Z',
                duration_minutes: 99999,
            }),
            item({
                id: 35,
                title: 'Fractional duration floors to nothing',
                start_time: '2026-10-05T10:00:00Z',
                duration_minutes: 0.5,
            }),
        ]),
        NOW,
    );
    assert.deepEqual(
        sessions.map((session) => session.durationMinutes),
        [60, 45, 60, 1440, 60],
    );
});

test('rows with nonpositive or nonfinite ids are rejected', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({ id: 0, title: 'Zero id', start_time: '2026-10-01T10:00:00Z' }),
            item({ id: -3, title: 'Negative id', start_time: '2026-10-01T10:00:00Z' }),
            item({ id: NaN, title: 'NaN id', start_time: '2026-10-01T10:00:00Z' }),
            item({ id: 36, title: 'Valid id', start_time: '2026-10-01T10:00:00Z' }),
        ]),
        NOW,
    );
    assert.deepEqual(
        sessions.map((session) => session.sessionId),
        [36],
    );
});

test('instants stay absolute across a DST boundary', () => {
    // Europe switches on 2026-03-29, but UTC exports must not shift.
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 41,
                title: 'Across DST',
                start_time: '2026-03-29T00:30:00Z',
                duration_minutes: 120,
            }),
        ]),
        Date.parse('2026-03-01T00:00:00Z'),
    );
    assert.equal(sessions.length, 1);
    assert.equal(sessions[0].endMs - sessions[0].startMs, 120 * 60000);
    assert.equal(formatIcsUtc(sessions[0].startMs), '20260329T003000Z');
    assert.equal(formatIcsUtc(sessions[0].endMs), '20260329T023000Z');
});

test('card visibility uses thin summaries only and the dialog range is recomputed', () => {
    const future = { next_session_time: '2026-10-01T10:00:00Z' } as Course;
    const legacy = { first_session_date: '2026-10-01 10:00:00' } as Course;
    const past = {
        next_session_time: '2026-09-01T10:00:00Z',
        first_session_date: '2026-09-02 10:00:00',
    } as Course;
    const tba = {} as Course;
    assert.equal(cardHasFutureDate(future, NOW), true);
    assert.equal(cardHasFutureDate(legacy, NOW), true);
    assert.equal(cardHasFutureDate(past, NOW), false);
    assert.equal(cardHasFutureDate(tba, NOW), false);
});

test('card slots prefer canonical instants over stale legacy ones', () => {
    const staleLegacyBeatsNothing = {
        next_session_time: '2026-09-01T10:00:00Z',
        next_session_date: '2026-12-01 10:00:00',
    } as Course;
    assert.equal(cardHasFutureDate(staleLegacyBeatsNothing, NOW), false);
    const legacyFillsMissingCanonical = {
        next_session_date: '2026-12-01 10:00:00',
    } as Course;
    assert.equal(cardHasFutureDate(legacyFillsMissingCanonical, NOW), true);
});

test('zoom_mode none suppresses stale fields and orphan passcodes stay out', () => {
    assert.deepEqual(
        resolveSessionZoom({
            zoom_mode: 'none',
            zoom_join_url: 'https://zoom.us/j/stale',
            zoom_passcode: 'stale-code',
        }),
        {},
    );
    assert.deepEqual(
        resolveSessionZoom({ zoom_passcode: 'orphan-code', manual_zoom_passcode: '' }),
        {},
    );
    assert.deepEqual(resolveSessionZoom({ zoom_join_url: 'https://zoom.us/j/only' }), {
        url: 'https://zoom.us/j/only',
    });
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({
                id: 71,
                title: 'Explicitly offline',
                start_time: '2026-10-01T10:00:00Z',
                zoom_mode: 'none',
                zoom_join_url: 'https://zoom.us/j/stale',
                zoom_passcode: 'stale-code',
            }),
        ]),
        NOW,
    );
    assert.equal(sessions.length, 1);
    assert.equal(sessions[0].zoomUrl, undefined);
    assert.equal(sessions[0].zoomPasscode, undefined);
});

test('titles combine without needless duplication', () => {
    assert.equal(
        buildCourseSessionSummary('Autumn Series', 'Autumn Series: Opening night'),
        'Autumn Series: Opening night',
    );
    assert.equal(
        buildCourseSessionSummary('Autumn Series', 'Opening night'),
        'Autumn Series: Opening night',
    );
    assert.equal(
        buildCourseSessionSummary('Opening night', 'Autumn Series: Opening night'),
        'Autumn Series: Opening night',
    );
});

test('titles decode to plain text before summaries and provider subjects', () => {
    assert.equal(plainTextTitle('Live <b>session</b> &amp; Q&amp;A'), 'Live session & Q&A');
    assert.equal(plainTextTitle('Party &#x1F389; time'), 'Party 🎉 time');
    assert.equal(plainTextTitle('Nul\x00byte'), 'Nulbyte');
    assert.equal(plainTextTitle('  spaced   out  '), 'spaced out');
    const session: CourseCalendarSession = {
        sessionId: 55,
        title: 'Live <b>session</b> &amp; Q&amp;A',
        startMs: Date.parse('2026-10-01T10:00:00Z'),
        endMs: Date.parse('2026-10-01T11:00:00Z'),
        durationMinutes: 60,
    };
    const event = describeCourseSession(
        { id: 7, title: 'Autumn &amp; Fall Series', description: '' },
        session,
        SITE,
    );
    assert.equal(event.summary, 'Autumn & Fall Series: Live session & Q&A');
    assert.doesNotMatch(event.summary, /<|>|&amp;/);
    const google = new URL(googleCalendarUrlForSession(event));
    assert.equal(google.searchParams.get('text'), 'Autumn & Fall Series: Live session & Q&A');
});

test('descriptions stay readable and unsafe URLs are dropped', () => {
    const text = htmlToCalendarText(
        '<p>First paragraph.</p><p>Join <a href="https://example.org/join">the lobby</a> or ' +
            '<a href="javascript:alert(1)">click</a>.</p><script>alert("x")</script>',
    );
    assert.match(
        text,
        /First paragraph\.\n\nJoin the lobby \(https:\/\/example\.org\/join\) or click\./,
    );
    assert.doesNotMatch(text, /javascript:/);
    assert.doesNotMatch(text, /<script/);
    assert.equal(htmlToCalendarText('<p>Party &#x1F389; and &#128079;</p>'), 'Party 🎉 and 👏');
    assert.equal(htmlToCalendarText('<p>nul\x00byte</p>'), 'nulbyte');
    assert.equal(isSafeHttpUrl('https://zoom.us/j/1'), true);
    assert.equal(isSafeHttpUrl('http://example.org/x'), true);
    assert.equal(isSafeHttpUrl('ftp://example.org/x'), false);
    assert.equal(isSafeHttpUrl('javascript:alert(1)'), false);
    assert.equal(isSafeHttpUrl(''), false);
});

test('gated DTOs export no Zoom or private session description', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([item({ id: 51, title: 'Gated session', start_time: '2026-10-01T10:00:00Z' })], {
            description: '<p>Public overview.</p>',
        }),
        NOW,
    );
    const event = describeCourseSession(
        {
            id: 7,
            title: 'Autumn Series',
            description: '<p>Public overview.</p>',
            permalink: 'https://example.org/network/courses/autumn-series/',
        },
        sessions[0],
        SITE,
        '/network/courses/autumn-series/content/gated-session/',
    );
    assert.equal(event.location, undefined);
    assert.doesNotMatch(event.description, /Join online:/);
    assert.doesNotMatch(event.description, /Passcode:/);
    assert.match(event.description, /Public overview\./);
    assert.match(
        event.description,
        /More info: https:\/\/example\.org\/network\/courses\/autumn-series\//,
    );
    assert.equal(
        event.url,
        'https://example.org/network/courses/autumn-series/content/gated-session/',
    );
});

test('full DTOs include validated Zoom URL and passcode, never raw markup', () => {
    const session: CourseCalendarSession = {
        sessionId: 61,
        title: 'Live <b>session</b>',
        description: '<p> bring <a href="https://example.org/notes">notes</a></p>',
        startMs: Date.parse('2026-10-01T10:00:00Z'),
        endMs: Date.parse('2026-10-01T11:00:00Z'),
        durationMinutes: 60,
        zoomUrl: 'https://zoom.us/j/123',
        zoomPasscode: 'pass;word,1',
    };
    const event = describeCourseSession(
        { id: 7, title: 'Autumn Series', description: '', permalink: '' },
        session,
        SITE,
        '/network/courses/autumn-series/content/61/',
    );
    assert.equal(event.summary, 'Autumn Series: Live session');
    assert.equal(event.location, 'https://zoom.us/j/123');
    assert.match(event.description, /bring notes \(https:\/\/example\.org\/notes\)/);
    assert.match(event.description, /Join online: https:\/\/zoom\.us\/j\/123/);
    assert.match(event.description, /Passcode: pass;word,1/);
    assert.equal(event.url, 'https://example.org/network/courses/autumn-series/content/61/');
});

test('UIDs are stable per site and session occurrence', () => {
    const base: CourseCalendarSession = {
        sessionId: 71,
        title: 'Session',
        startMs: Date.parse('2026-10-01T10:00:00Z'),
        endMs: Date.parse('2026-10-01T11:00:00Z'),
        durationMinutes: 60,
    };
    const first = describeCourseSession({ id: 7, title: 'C', description: '' }, base, SITE);
    const second = describeCourseSession({ id: 7, title: 'C', description: '' }, base, SITE);
    assert.equal(first.uid, 'lms-course-7-session-71@example.org');
    assert.equal(first.uid, second.uid);
    const other = describeCourseSession({ id: 7, title: 'C', description: '' }, base, {
        origin: 'https://other.test',
        host: 'other.test',
    });
    assert.equal(other.uid, 'lms-course-7-session-71@other.test');
});

test('escaping, injection resistance and UTF-8 folding hold for hostile input', () => {
    assert.equal(escapeIcsText('a\\b;c,d\ne'), 'a\\\\b\\;c\\,d\\ne');
    const hostile = 'SUMMARY:Hi\nATTENDEE:mallory@example.org\r\nEND:VEVENT';
    assert.doesNotMatch(escapeIcsText(hostile), /\r|\n/);
    const emojiLine = `DESCRIPTION:${'🎉'.repeat(40)} plus trailing text that keeps going`;
    const folded = foldIcsLine(emojiLine);
    const encoder = new TextEncoder();
    for (const part of folded) {
        assert.ok(encoder.encode(part).length <= 75, `folded part too long: ${part}`);
    }
    assert.ok(folded.length > 1);
    assert.ok(folded.slice(1).every((part) => part.startsWith(' ')));
    const unfolded =
        folded[0] +
        folded
            .slice(1)
            .map((part) => part.slice(1))
            .join('');
    assert.equal(unfolded, emojiLine);
    const ascii = `DESCRIPTION:${'x'.repeat(200)}`;
    assert.deepEqual(
        foldIcsLine(ascii).map((part) => encoder.encode(part).length <= 75),
        [true, true, true],
    );
});

test('ICS payload counts events, folds, terminates CRLF and avoids invitations', () => {
    const sessions = flattenUpcomingCourseSessions(
        courseWith([
            item({ id: 81, title: 'One', start_time: '2026-10-01T10:00:00Z' }),
            item({ id: 82, title: 'Two', start_time: '2026-10-02T10:00:00Z' }),
        ]),
        NOW,
    );
    const events = sessions.map((session) =>
        describeCourseSession({ id: 7, title: 'Autumn Series', description: '' }, session, SITE),
    );
    const payload = buildCourseIcsCalendar('Autumn Series', events, NOW);
    assert.equal(payload.match(/BEGIN:VEVENT/g)?.length, 2);
    assert.equal(payload.match(/END:VEVENT/g)?.length, 2);
    assert.ok(payload.endsWith('\r\n'));
    assert.doesNotMatch(payload, /\bATTENDEE\b/);
    assert.doesNotMatch(payload, /\bORGANIZER\b/);
    assert.doesNotMatch(payload, /METHOD:REQUEST/);
    assert.match(payload, /DTSTART:20261001T100000Z/);
    assert.match(payload, /DTEND:20261001T110000Z/);
    assert.match(payload, /UID:lms-course-7-session-81@example\.org/);
    assert.match(payload, /SUMMARY:Autumn Series: One/);
    const encoder = new TextEncoder();
    for (const line of payload.replace(/\r\n$/, '').split('\r\n')) {
        assert.ok(
            encoder.encode(line).length <= 75,
            `unfolded line too long: ${line.slice(0, 40)}`,
        );
    }
});

test('direct calendar URLs carry the selected session values', () => {
    const session: CourseCalendarSession = {
        sessionId: 91,
        title: 'Opening night',
        startMs: Date.parse('2026-10-01T10:00:00Z'),
        endMs: Date.parse('2026-10-01T11:30:00Z'),
        durationMinutes: 90,
        zoomUrl: 'https://zoom.us/j/999',
    };
    const event = describeCourseSession(
        { id: 7, title: 'Autumn Series', description: '' },
        session,
        SITE,
    );
    const google = new URL(googleCalendarUrlForSession(event));
    assert.equal(google.hostname, 'calendar.google.com');
    assert.equal(google.searchParams.get('action'), 'TEMPLATE');
    assert.equal(google.searchParams.get('text'), 'Autumn Series: Opening night');
    assert.equal(google.searchParams.get('dates'), '20261001T100000Z/20261001T113000Z');
    assert.equal(google.searchParams.get('location'), 'https://zoom.us/j/999');
    const outlook = outlookCalendarUrlsForSession(event);
    const personal = new URL(outlook.personal);
    const work = new URL(outlook.work);
    assert.equal(personal.hostname, 'outlook.live.com');
    assert.equal(work.hostname, 'outlook.office.com');
    for (const url of [personal, work]) {
        assert.equal(url.searchParams.get('subject'), 'Autumn Series: Opening night');
        assert.equal(url.searchParams.get('startdt'), '2026-10-01T10:00:00Z');
        assert.equal(url.searchParams.get('enddt'), '2026-10-01T11:30:00Z');
    }
});

test('filenames are safe slugs for single and batch downloads', () => {
    assert.equal(
        courseIcsFilename({ id: 7, slug: 'Autumn Series!' }, 'all'),
        'autumn-series-sessions.ics',
    );
    assert.equal(
        courseIcsFilename({ id: 7, slug: 'Autumn Series!' }, 'single', 91),
        'autumn-series-session-91.ics',
    );
    assert.equal(courseIcsFilename({ id: 7, slug: '' }, 'all'), 'course-7-sessions.ics');
});

test('a long description is cut to fit the links in any script, and the links to the session stay whole', () => {
    const session: CourseCalendarSession = {
        sessionId: 92,
        title: 'Late session',
        description: '',
        startMs: Date.parse('2026-10-02T10:00:00Z'),
        endMs: Date.parse('2026-10-02T11:00:00Z'),
        durationMinutes: 60,
        zoomUrl: 'https://zoom.us/j/111',
        zoomPasscode: 'abc123',
    };
    const path = '/courses/long-course/content/late-session/';
    for (const description of [
        '日本語の説明です。'.repeat(400),
        'यह एक लंबा विवरण है। '.repeat(600).trimEnd(),
        '😀'.repeat(400),
    ]) {
        const event = describeCourseSession(
            { id: 8, title: 'Long course', description: '' },
            { ...session, description },
            SITE,
            path,
        );
        const google = googleCalendarUrlForSession(event);
        assert.ok(google.length < 4000, 'the whole Google address stays under 4,000 characters');
        const outlook = new URL(outlookCalendarUrlsForSession(event).personal);
        for (const link of [
            new URL(google).searchParams.get('details') ?? '',
            outlook.searchParams.get('body') ?? '',
        ]) {
            const text = link.slice(0, link.indexOf('More info:'));
            assert.ok(
                encodeURIComponent(text).length <= 1515,
                'the text before the links fits about 1,500 encoded characters',
            );
            assert.doesNotMatch(
                text,
                /[\uD800-\uDBFF](?![\uDC00-\uDFFF])/,
                'no surrogate pair is split',
            );
            assert.match(link, /More info: https:\/\/example\.org\/courses\/long-course/);
            assert.match(link, /Join online: https:\/\/zoom\.us\/j\/111/);
            assert.match(link, /Passcode: abc123/);
        }
        assert.ok(
            event.description.includes(description),
            'the calendar file keeps the whole text',
        );
    }
});
