import assert from 'node:assert/strict';
import test from 'node:test';
import type { CourseSyllabusItem } from '../src/types/index.ts';
import { courseSessionProgressPercent } from '../src/features/lms/pages/CourseView/courseSessionProgress.ts';

const row = (id: number, occurrences: CourseSyllabusItem[] = []) =>
    ({ id, title: `Row ${id}`, occurrences }) as CourseSyllabusItem;

// Two sessions offered at two time slots each, as the projected course syllabus
// nests them: session rows on top, time slots as their occurrences.
const repeated = [row(11, [row(21), row(22)]), row(12, [row(23), row(24)])];

test('marking one time slot completes its session once', () => {
    assert.equal(courseSessionProgressPercent(repeated, [22]), 50);
    assert.equal(courseSessionProgressPercent(repeated, [11, 21, 22]), 50);
    assert.equal(courseSessionProgressPercent(repeated, [21, 24]), 100);
});

test('marking the session itself still counts, whatever the id type', () => {
    assert.equal(courseSessionProgressPercent(repeated, [11, '12']), 100);
});

test('marks for rows outside the outline do not count', () => {
    assert.equal(courseSessionProgressPercent(repeated, [31, 999]), 0);
    assert.equal(courseSessionProgressPercent([], [11]), 0);
});

test('a course without time slots keeps its figures', () => {
    assert.equal(courseSessionProgressPercent([row(41), row(42), row(43)], [41]), 33);
});
