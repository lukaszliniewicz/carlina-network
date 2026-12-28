import assert from 'node:assert/strict';
import test from 'node:test';
import type { Course, CourseSyllabusItem } from '../src/types/index.ts';
import {
    normalizeUnitsOpen,
    progressStep,
    progressTarget,
    readingMinutesByUnit,
    unitLock,
    unitLockSentence,
    unitLockShort,
    type CourseProgression,
} from '../src/features/lms/utils/unitProgression.ts';
import { releasePayload } from '../src/features/lms/pages/CourseWizard/plan/outlineModel.ts';
import {
    formatPlaceTime,
    readPlace,
    writePlace,
} from '../src/features/lms/pages/CourseView/learnerPlace.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const unit = (id: number, extra: Partial<CourseSyllabusItem> = {}) =>
    ({ id, title: `Lesson ${id}`, parent_id: 0, ...extra }) as CourseSyllabusItem;
const progression = (next: number | null, done: number, total = 3): CourseProgression => ({
    units_open: 'in_order',
    next_unit_id: next,
    completed_units: done,
    total_units: total,
});

test('units_open reads anything unknown as all', () => {
    assert.equal(normalizeUnitsOpen('in_order'), 'in_order');
    assert.equal(normalizeUnitsOpen('dated'), 'dated');
    assert.equal(normalizeUnitsOpen(undefined), 'all');
    assert.equal(normalizeUnitsOpen('drip'), 'all');
});

test('a time slot without its own lock reads its unit lock', () => {
    const lock = { reason: 'order', after_unit_id: 1 } as const;
    assert.deepEqual(unitLock({ lock: null }, { lock }), lock);
    assert.deepEqual(unitLock({}, { lock }), lock);
    assert.equal(unitLock({ lock: null }), null);
});

test('reading minutes add up per unit and skip texts without them', () => {
    const minutes = readingMinutesByUnit([
        { syllabus_id: 1, reading_minutes: 4 },
        { syllabus_id: 1, reading_minutes: 3 },
        { syllabus_id: 2, reading_minutes: 0 },
    ]);
    assert.equal(minutes.get(1), 7);
    assert.equal(minutes.has(2), false);
    assert.equal(readingMinutesByUnit(undefined).size, 0);
});

test('lock wording names the date or the lesson to finish first', () => {
    const date = { reason: 'date', opens_at: '2027-01-05T09:00:00Z' } as const;
    const order = { reason: 'order', after_unit_id: 7 } as const;
    const format = (value: string) => `<${value}>`;
    assert.equal(unitLockShort(date, format), 'Opens <2027-01-05T09:00:00Z>');
    assert.equal(unitLockShort(order, format), 'Opens after the one before');
    assert.equal(
        unitLockSentence(order, (id) => (id === 7 ? 'Prayer' : undefined), format),
        'This lesson opens when you finish “Prayer”.',
    );
    assert.equal(
        unitLockSentence(order, () => undefined, format),
        'This lesson opens when you finish the lessons before it.',
    );
});

test('the main button: start, continue, again, and nothing between releases', () => {
    assert.equal(progressStep(undefined), null);
    assert.equal(progressStep(progression(1, 0)), 'start');
    assert.equal(progressStep(progression(2, 1)), 'continue');
    assert.equal(progressStep(progression(null, 3)), 'again');
    // A dated course whose remaining lessons are all still closed is not finished.
    assert.equal(progressStep({ ...progression(null, 1), units_open: 'dated' }), null);
    assert.equal(progressStep(progression(null, 0, 0)), null);
});

test('continue goes to the next lesson, the first when finished, the first closed one between releases', () => {
    const syllabus = [
        unit(1),
        unit(11, { parent_id: 1 }),
        unit(2),
        unit(3, { lock: { reason: 'date', opens_at: '2027-01-05T09:00:00Z' } }),
    ];
    const course = (p: CourseProgression) =>
        ({ syllabus, progression: p }) as Pick<Course, 'syllabus' | 'progression'>;
    assert.equal(progressTarget(course(progression(2, 1)))?.id, 2);
    assert.equal(progressTarget(course(progression(null, 3)))?.id, 1);
    assert.equal(progressTarget(course(progression(null, 2)))?.id, 3);
});

test('release dates go to the structure save as the server reads them', () => {
    // Server side: lms_course_section_service_test.php reads [{syllabus_id, at}], unit order,
    // only dated units.
    const ids: Record<string, number> = { a: 20, b: 21, c: 22 };
    assert.deepEqual(
        releasePayload(['a', 'b', 'c', 'new'], (key) => ids[key] ?? null, {
            c: '2027-01-05T09:00:00.000Z',
            a: '2026-12-20T08:00:00.000Z',
            b: null,
            new: '2027-02-01T00:00:00.000Z',
        }),
        [
            { syllabus_id: 20, at: '2026-12-20T08:00:00.000Z' },
            { syllabus_id: 22, at: '2027-01-05T09:00:00.000Z' },
        ],
    );
    assert.deepEqual(
        releasePayload(['a'], () => 20, {}),
        [],
    );
});

test('a place is kept on this device and dropped when cleared', () => {
    const store = new Map<string, string>();
    (globalThis as { window?: unknown }).window = Object.assign(
        (globalThis as { window?: object }).window ?? {},
        {
            localStorage: {
                get length() {
                    return store.size;
                },
                key: (index: number) => [...store.keys()][index] ?? null,
                getItem: (key: string) => store.get(key) ?? null,
                setItem: (key: string, value: string) => void store.set(key, value),
                removeItem: (key: string) => void store.delete(key),
            },
        },
    );
    writePlace('media:74:20', 754);
    assert.equal(readPlace('media:74:20'), 754);
    writePlace('media:74:20', null);
    assert.equal(readPlace('media:74:20'), null);
    assert.equal(readPlace('missing'), null);
});

test('recording places read as clock times', () => {
    assert.equal(formatPlaceTime(5), '0:05');
    assert.equal(formatPlaceTime(754), '12:34');
    assert.equal(formatPlaceTime(3723), '1:02:03');
});
