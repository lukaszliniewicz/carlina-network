import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course } from '../src/types/index.ts';
import {
    courseCatalogueGroup,
    sessionTimestamp,
    sortRunningCourses,
} from '../src/features/lms/pages/CourseCatalog/catalogueLayout.ts';

const now = Date.parse('2026-09-10T12:00:00Z');
const row = (id: number, fields: Partial<Course> = {}) =>
    ({ id, type: 'series', ...fields }) as Course;

test('session instants normalize UTC database dates and explicit offsets, rejecting invalid dates', () => {
    for (const value of [
        '2026-09-11 10:00:00',
        '2026-09-11T10:00:00',
        '2026-09-11T10:00:00Z',
        '2026-09-11T12:00:00+02:00',
    ]) {
        assert.equal(sessionTimestamp(value), Date.parse('2026-09-11T10:00:00Z'));
    }
    for (const value of [
        undefined,
        null,
        '',
        'garbage',
        '2026-02-30',
        '2026-09-10 25:00:00',
        '2026-09-10T12:00:00Z tomorrow',
    ]) {
        assert.equal(sessionTimestamp(value), null);
    }
});

test('running sort uses upcoming instants, stable ties, first-session fallback and undated last', () => {
    const input = [
        row(1),
        row(2, { next_session_time: '2026-09-13T10:00:00Z' }),
        row(3, { next_session_date: '2026-09-11 10:00:00' }),
        row(4, { next_session_time: '2026-09-11T12:00:00+02:00' }),
        row(5, { next_session_time: '2026-09-09T10:00:00Z' }),
        row(6, { first_session_time: '2026-09-12T10:00:00Z' }),
        row(7, { next_session_time: 'garbage', next_session_date: '2026-09-14 10:00:00' }),
        row(8, {
            next_session_time: '2026-09-12T09:00:00Z',
            next_session_date: '2026-09-15 10:00:00',
        }),
    ];
    const before = structuredClone(input);
    assert.deepEqual(
        sortRunningCourses(input, now).map((course) => course.id),
        [3, 4, 8, 6, 2, 7, 1, 5],
    );
    assert.deepEqual(input, before, 'Sorting does not mutate fetched query data');
});

test('self-paced placement is not completion and explicit editorial overrides still win', () => {
    const independent = row(1, {
        type: 'self-paced',
        catalogue_group: 'current',
        is_completed: false,
    });
    assert.equal(courseCatalogueGroup(independent), 'self_paced');
    assert.equal(
        courseCatalogueGroup({ ...independent, catalogue_group_override: 'past' }),
        'past',
    );
    assert.equal(independent.is_completed, false);
    assert.equal(
        courseCatalogueGroup({ ...independent, catalogue_group_override: 'current' }),
        'current',
    );
    assert.equal(courseCatalogueGroup(row(2, { catalogue_group: 'current' })), 'current');
    assert.equal(courseCatalogueGroup(row(3, { is_completed: true })), 'past');
});
