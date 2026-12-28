import assert from 'node:assert/strict';
import test from 'node:test';
import type {
    Course,
    CourseMaterial,
    CourseMediaTrack,
    CourseSyllabusItem,
    CourseTextEntry,
} from '../src/types/index.ts';
import {
    findTextEntry,
    headingIdFromHash,
    isTeaser,
    navigableOutline,
    planSeek,
    readerAddressAtPage,
    readingTimeLabel,
    recordingOwner,
    referencedMaterial,
    seekStartFromSearch,
    textNeighbours,
    unitTexts,
    withSeekTime,
} from '../src/features/lms/pages/CourseView/texts/courseTexts.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

// The reading side of course texts (lessons plan P3): decision 14, where a recording time leads,
// the teaser, and previous and next. The fallback line follows the read as given, so the browser
// test checks it. Invented data throughout.
installWpI18nStub();

const NOW = Date.parse('2026-12-07T12:00:00Z');
const PAST = '2026-11-21T16:00:00Z';
const FUTURE = '2026-12-19T16:00:00Z';

const recording = (id: number): CourseMediaTrack =>
    ({
        id,
        role: 'main',
        readiness_status: 'ready',
        sources: [{ provider: 'library', readiness_status: 'ready', source_url: `/rec-${id}.mp4` }],
    }) as CourseMediaTrack;

const item = (id: number, fields: Partial<CourseSyllabusItem> = {}): CourseSyllabusItem =>
    ({
        id,
        slug: `unit-${id}`,
        title: `Unit ${id}`,
        start_date: PAST,
        occurrences: [],
        media_tracks: [],
        attachments: [],
        ...fields,
    }) as CourseSyllabusItem;

const entry = (id: number, unitId: number, title = `Text ${id}`): CourseTextEntry => ({
    id,
    syllabus_id: unitId,
    title,
    sort_order: id,
    reading_minutes: 6,
    word_count: 1200,
});

const course = (syllabus: CourseSyllabusItem[], pages: CourseTextEntry[] = []): Course =>
    ({
        id: 74,
        slug: 'path',
        title: 'Course',
        syllabus,
        structure: { pages },
        course_materials: [],
        media_tracks: [],
    }) as unknown as Course;

test('a unit lists its own texts in the order the read gives them', () => {
    const read = course([item(1), item(2)], [entry(10, 1), entry(11, 2), entry(12, 1)]);
    assert.deepEqual(
        unitTexts(read, 1).map((text) => text.id),
        [10, 12],
    );
    assert.deepEqual(
        unitTexts(read, '2').map((text) => text.id),
        [11],
    );
    assert.deepEqual(unitTexts(read, 3), []);
    assert.deepEqual(unitTexts({ structure: undefined }, 1), []);
    assert.deepEqual(unitTexts(read, null), []);
    assert.equal(findTextEntry(read, '11')?.syllabus_id, 2);
    assert.equal(findTextEntry(read, 99), null);
});

test('previous and next step through the unit’s texts, then to the unit and the next unit', () => {
    const units = [item(1), item(2), item(3)];
    const read = course(units, [entry(10, 2), entry(11, 2), entry(12, 2), entry(20, 3)]);

    const first = textNeighbours(read, units[1], 10);
    assert.deepEqual(first.previous, { kind: 'unit', unit: units[1] });
    assert.equal(first.next?.kind === 'text' && first.next.entry.id, 11);

    const middle = textNeighbours(read, units[1], '11');
    assert.equal(middle.previous?.kind === 'text' && middle.previous.entry.id, 10);
    assert.equal(middle.next?.kind === 'text' && middle.next.entry.id, 12);

    const last = textNeighbours(read, units[1], 12);
    assert.equal(last.previous?.kind === 'text' && last.previous.entry.id, 11);
    assert.deepEqual(last.next, { kind: 'unit', unit: units[2] });

    const finalUnit = textNeighbours(read, units[2], 20);
    assert.deepEqual(finalUnit.previous, { kind: 'unit', unit: units[2] });
    assert.equal(finalUnit.next, null);

    const unknown = textNeighbours(read, units[1], 99);
    assert.deepEqual(unknown, { previous: { kind: 'unit', unit: units[1] }, next: null });
});

test('a recording time seeks the unit’s own recording in place and opens it from the text’s page', () => {
    const unit = item(1, { media_tracks: [recording(1)] });
    const read = course([unit]);
    const plan = (inPlace: boolean, seconds: string | null = '582', slot: string | null = null) =>
        planSeek({ course: read, unit, seconds, slot, inPlace, now: NOW });

    assert.deepEqual(plan(true), { kind: 'here', seconds: 582 });
    assert.deepEqual(plan(false), { kind: 'open', item: unit, seconds: 582 });
    // The unit named as its own slot is the unit.
    assert.deepEqual(plan(true, '582', '1'), { kind: 'here', seconds: 582 });
    // Invalid times stay plain.
    for (const seconds of [null, '', '-5', '1234567', '9.5', '09:42'])
        assert.deepEqual(plan(true, seconds), { kind: 'plain' }, `seconds ${seconds}`);
});

test('a recording time without a recording is plain text', () => {
    const plain = { kind: 'plain' };
    const noRecording = item(1);
    assert.deepEqual(
        planSeek({
            course: course([noRecording]),
            unit: noRecording,
            seconds: '30',
            slot: null,
            inPlace: true,
            now: NOW,
        }),
        plain,
    );
    // A recording not yet ready, or a unit still to come, has nothing to play.
    const notReady = item(2, {
        media_tracks: [{ ...recording(2), readiness_status: 'processing' } as CourseMediaTrack],
    });
    const upcoming = item(3, { start_date: FUTURE, media_tracks: [recording(3)] });
    // A Zoom cloud link plays elsewhere and cannot seek.
    const cloud = item(4, { recording_url: 'https://zoom.example/rec/1' });
    for (const unit of [notReady, upcoming, cloud]) {
        assert.equal(hasPlan(unit, true), 'plain', `unit ${unit.id}`);
    }
});

const hasPlan = (unit: CourseSyllabusItem, inPlace: boolean, slot: string | null = null) =>
    planSeek({ course: course([unit]), unit, seconds: '10', slot, inPlace, now: NOW }).kind;

test('a named time slot means that slot’s recording, and only that', () => {
    const slotWith = item(11, { media_tracks: [recording(11)] });
    const slotWithout = item(12);
    const unit = item(1, { media_tracks: [recording(1)], occurrences: [slotWith, slotWithout] });
    const read = course([unit]);
    const at = (slot: string | null, inPlace = true) =>
        planSeek({ course: read, unit, seconds: '4682', slot, inPlace, now: NOW });

    assert.deepEqual(at('11'), { kind: 'open', item: slotWith, seconds: 4682 });
    assert.deepEqual(at('11', false), { kind: 'open', item: slotWith, seconds: 4682 });
    // Another timeline: never the unit's own recording instead.
    assert.deepEqual(at('12'), { kind: 'plain' });
    assert.deepEqual(at('99'), { kind: 'plain' });
});

test('without a slot, a unit with no recording of its own uses its only slot recording', () => {
    const one = item(1, { occurrences: [item(11, { media_tracks: [recording(11)] }), item(12)] });
    assert.equal(recordingOwner(course([one]), one, null, NOW)?.id, 11);
    assert.equal(hasPlan(one, true), 'open');

    const two = item(2, {
        occurrences: [
            item(21, { media_tracks: [recording(21)] }),
            item(22, { media_tracks: [recording(22)] }),
        ],
    });
    assert.equal(recordingOwner(course([two]), two, null, NOW), null);
    assert.equal(hasPlan(two, false), 'plain');
});

test('the time travels as ?t= and keeps the draft preview flag and the place', () => {
    assert.equal(
        withSeekTime('/network/courses/path/content/unit-1/', 582),
        '/network/courses/path/content/unit-1/?t=582',
    );
    assert.equal(
        withSeekTime('/network/courses/path/content/unit-1/?view=working_draft&t=3#recording', 9),
        '/network/courses/path/content/unit-1/?view=working_draft&t=9#recording',
    );
    assert.equal(seekStartFromSearch('?t=582'), 582);
    assert.equal(seekStartFromSearch('?view=working_draft&t=0'), 0);
    assert.equal(seekStartFromSearch('?t=abc'), null);
    assert.equal(seekStartFromSearch(''), null);
});

test('a teaser has no body; an empty text has an empty one', () => {
    assert.equal(isTeaser({ body: null }), true);
    assert.equal(isTeaser({ body: '' }), false);
    assert.equal(isTeaser({ body: '<p>Text</p>' }), false);
});

test('a material reference names the unit’s material first, then the course’s', () => {
    const own = { id: 137, title: 'Reader' } as CourseMaterial;
    const shared = { id: 138, title: 'Handout' } as CourseMaterial;
    const read = { course_materials: [shared] };
    const unit = { attachments: [own] };
    assert.equal(referencedMaterial(read, unit, '137'), own);
    assert.equal(referencedMaterial(read, unit, '138'), shared);
    assert.equal(referencedMaterial(read, unit, '139'), null);
    assert.equal(referencedMaterial(read, unit, 'x'), null);
    assert.equal(referencedMaterial(read, { attachments: undefined }, null), null);
});

test('a PDF in the Library reader opens at the page; anything else opens as it is', () => {
    const reader = 'https://iarf.example/library/reader/41';
    assert.equal(readerAddressAtPage(reader, 'pdf', '16'), `${reader}?reader_page=16`);
    assert.equal(
        readerAddressAtPage(`${reader}/?toc=x`, 'pdf', '3'),
        `${reader}/?toc=x&reader_page=3`,
    );
    assert.equal(readerAddressAtPage(reader, 'epub', '16'), reader);
    assert.equal(readerAddressAtPage(reader, 'pdf', null), reader);
    assert.equal(readerAddressAtPage(reader, 'pdf', '0'), reader);
    const download = 'https://iarf.example/wp-json/iarf-lms/v1/courses/1/attachments/2/download';
    assert.equal(readerAddressAtPage(download, 'pdf', '16'), download);
});

test('learners see a text as its title and its reading time', () => {
    assert.equal(readingTimeLabel(6), '6 min read');
    assert.equal(readingTimeLabel(1), '1 min read');
    assert.equal(readingTimeLabel(0), '');
});

test('an address’s heading is read safely, and an outline entry without an id is left out', () => {
    assert.equal(headingIdFromHash(''), '');
    assert.equal(headingIdFromHash('#'), '');
    assert.equal(headingIdFromHash('#reading-the-sources'), 'reading-the-sources');
    assert.equal(headingIdFromHash('#caf%C3%A9'), 'café');
    assert.equal(headingIdFromHash('#%'), '');
    assert.equal(headingIdFromHash('#%E0%A4'), '');
    assert.deepEqual(
        navigableOutline([
            { id: 'one', text: 'One', level: 2 },
            { id: '', text: 'Nowhere', level: 2 },
            { id: '  ', text: 'Blank', level: 3 },
            { id: 'two', text: 'Two', level: 3 },
        ]).map((entry) => entry.id),
        ['one', 'two'],
    );
});
