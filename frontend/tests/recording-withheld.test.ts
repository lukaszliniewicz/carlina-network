import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course, CourseSyllabusItem } from '../src/types/index.ts';
// A namespace import: the cases for the flag fail on a build without it, not the whole file.
import * as recordingPlan from '../src/features/lms/utils/recordingPlan.ts';

// The server flags a session whose released recording this reader may not open, and says nothing
// more about it. The page then shows that a recording is available, never that one is planned.

const session = (id: number, extra: Partial<CourseSyllabusItem> = {}): CourseSyllabusItem => ({
    id,
    title: `Session ${id}`,
    start_date: '2000-01-01 10:00:00',
    ...extra,
});

const course = (syllabus: CourseSyllabusItem[]): Course =>
    ({
        id: 1,
        slug: 'fixture',
        title: 'Fixture',
        description: '',
        type: 'webinar',
        status: 'published',
        instructor_id: 0,
        syllabus,
    }) as unknown as Course;

test('a session with a withheld recording counts as having one', () => {
    assert.equal(recordingPlan.recordingWithheld(session(10, { recording_released: true })), true);
    assert.equal(recordingPlan.recordingWithheld(session(11)), false);
    assert.equal(
        recordingPlan.recordingWithheld(session(12, { recording_released: false })),
        false,
    );
});

test('a session whose time slot has a withheld recording counts as having one', () => {
    const parent = session(60, { occurrences: [session(61, { recording_released: true })] });
    assert.equal(recordingPlan.recordingWithheld(parent), true);
});

test('the page of a withheld recording has its recording section, even with nothing planned', () => {
    const withheld = course([session(10, { recording_released: true })]);
    assert.equal(
        recordingPlan.recordingSectionShown({
            course: withheld,
            session: withheld.syllabus![0],
            isPast: true,
            isUpcoming: false,
        }),
        true,
    );
    const nothing = course([session(10)]);
    assert.equal(
        recordingPlan.recordingSectionShown({
            course: nothing,
            session: nothing.syllabus![0],
            isPast: true,
            isUpcoming: false,
        }),
        false,
    );
});

test('a time slot page has the recording section for a withheld recording of its session', () => {
    const slot = session(61);
    const fixture = course([session(60, { recording_released: true, occurrences: [slot] })]);
    assert.equal(
        recordingPlan.recordingSectionShown({
            course: fixture,
            session: slot,
            isPast: true,
            isUpcoming: false,
            parent: fixture.syllabus![0],
        }),
        true,
    );
});
