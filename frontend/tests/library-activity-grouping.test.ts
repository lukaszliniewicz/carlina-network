import assert from 'node:assert/strict';
import test from 'node:test';
import type { Activity } from '../src/types/index.ts';
import {
    groupDailyLibraryActivities,
    isLibraryAdditionActivity,
} from '../src/features/activity/utils/libraryActivityGrouping.ts';

const activity = (id: number, overrides: Partial<Activity> = {}): Activity => ({
    id,
    user_id: 1,
    type: 'activity_update',
    action: '',
    content: '',
    date: `2026-09-02T${String(12 - id).padStart(2, '0')}:00:00`,
    ...overrides,
});

test('library additions group by user and local calendar day without disturbing feed position', () => {
    const groups = groupDailyLibraryActivities([
        activity(1, { type: 'new_library_book', user_id: 7, date: '2026-09-02T12:00:00' }),
        activity(2),
        activity(3, { type: 'new_library_video', user_id: 9, date: '2026-09-02T11:00:00' }),
        activity(4, { type: 'new_library_article', user_id: 7, date: '2026-09-02T10:00:00' }),
        activity(5, { type: 'new_library_book', user_id: 7, date: '2026-09-01T23:00:00' }),
        activity(6, { type: 'new_library_book', user_id: 9, date: '2026-09-02T08:00:00' }),
    ]);

    assert.deepEqual(
        groups.map((group) => group.activities.map((item) => item.id)),
        [[1, 4], [2], [3, 6], [5]],
    );
    assert.deepEqual(
        groups.map((group) => group.isLibraryGroup),
        [true, false, true, false],
    );
});

test('single, invalid-date, and unidentified library activities remain independent', () => {
    const groups = groupDailyLibraryActivities([
        activity(10, { type: 'new_library_book', date: 'not-a-date' }),
        activity(11, { type: 'new_library_book', user_id: 0, user_nicename: undefined }),
        activity(12, { type: 'new_library_book', user_id: 4, date: '2026-09-02T09:00:00' }),
    ]);

    assert.deepEqual(
        groups.map((group) => group.activities.map((item) => item.id)),
        [[10], [11], [12]],
    );
    assert.ok(groups.every((group) => !group.isLibraryGroup));
});

test('only native library-addition activity types are eligible', () => {
    assert.equal(isLibraryAdditionActivity(activity(20, { type: 'new_library_book' })), true);
    assert.equal(isLibraryAdditionActivity(activity(21, { type: 'new_recommendation' })), false);
    assert.equal(
        isLibraryAdditionActivity(activity(22, { type: 'course_recording_added' })),
        false,
    );
});

test('the newest addition is featured even when an API page is not pre-sorted', () => {
    const groups = groupDailyLibraryActivities([
        activity(30, { type: 'new_library_book', user_id: 7, date: '2026-09-02T09:00:00' }),
        activity(31, { type: 'new_library_book', user_id: 7, date: '2026-09-02T14:00:00' }),
        activity(32, { type: 'new_library_book', user_id: 7, date: '2026-09-02T11:00:00' }),
    ]);

    assert.deepEqual(
        groups[0].activities.map((item) => item.id),
        [31, 32, 30],
    );
});
