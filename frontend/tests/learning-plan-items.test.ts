import assert from 'node:assert/strict';
import test from 'node:test';
import { planItemsOf } from '../src/features/lms/learning/learningPlanItems.ts';

// The record lists every published session and each time slot as a row of its own, with a status
// per row: a learner who has not begun a session still sees it.

test('every published session is listed, including one not begun, in course order', () => {
    const items = planItemsOf({
        items: [
            {
                syllabus_id: 1,
                parent_id: 0,
                title: 'Week one',
                status: 'completed',
                completed_at: '2026-11-01 10:00:00',
            },
            { syllabus_id: 2, parent_id: 0, title: 'Week two', status: 'not_started' },
        ],
    });
    assert.deepEqual(items, [
        { syllabus_id: 1, title: 'Week one', completed: true, completed_at: '2026-11-01 10:00:00' },
        { syllabus_id: 2, title: 'Week two', completed: false, completed_at: null },
    ]);
});

test('a session offered at several times is one row, complete when any of its times is', () => {
    const items = planItemsOf({
        items: [
            { syllabus_id: 1, parent_id: 0, title: 'Week one', status: 'not_started' },
            { syllabus_id: 11, parent_id: 1, title: 'Tuesday', status: 'not_started' },
            {
                syllabus_id: 12,
                parent_id: 1,
                title: 'Thursday',
                status: 'completed',
                completed_at: '2026-11-05 18:00:00',
            },
        ],
    });
    assert.deepEqual(items, [
        { syllabus_id: 1, title: 'Week one', completed: true, completed_at: '2026-11-05 18:00:00' },
    ]);
});

test('the earliest completion of a session is the one kept', () => {
    const items = planItemsOf({
        items: [
            { syllabus_id: 1, parent_id: 0, title: 'Week one', status: 'not_started' },
            {
                syllabus_id: 11,
                parent_id: 1,
                title: 'Tuesday',
                status: 'completed',
                completed_at: '2026-11-07 18:00:00',
            },
            {
                syllabus_id: 12,
                parent_id: 1,
                title: 'Thursday',
                status: 'waived',
                completed_at: '2026-11-05 18:00:00',
            },
        ],
    });
    assert.equal(items[0].completed_at, '2026-11-05 18:00:00');
});

test('a time slot is never a row of its own', () => {
    const items = planItemsOf({
        items: [
            { syllabus_id: 1, parent_id: 0, title: 'Week one', status: 'not_started' },
            { syllabus_id: 11, parent_id: 1, title: 'Tuesday', status: 'not_started' },
        ],
    });
    assert.deepEqual(
        items.map((item) => item.syllabus_id),
        [1],
    );
});

test('a course with no published session lists nothing', () => {
    assert.deepEqual(planItemsOf({ items: [] }), []);
});

test('a record that lists the sessions itself is read as it is', () => {
    const items = planItemsOf({
        plan_items: [
            {
                syllabus_id: 3,
                title: 'Week three',
                completed: true,
                completed_at: '2026-12-01 09:00:00',
            },
            { syllabus_id: 4, title: 'Week four', completed: false },
        ],
        items: [],
    });
    assert.deepEqual(items, [
        {
            syllabus_id: 3,
            title: 'Week three',
            completed: true,
            completed_at: '2026-12-01 09:00:00',
        },
        { syllabus_id: 4, title: 'Week four', completed: false, completed_at: null },
    ]);
});
