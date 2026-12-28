import assert from 'node:assert/strict';
import test from 'node:test';
import { keywordTags } from '../src/features/activity/utils/activityTags.ts';

test('routing tags of a course post are not shown as keywords', () => {
    assert.deepEqual(keywordTags(['course-74', 'type:discussion']), []);
    assert.deepEqual(keywordTags(['type:announcement', 'reading', 'course-7']), ['reading']);
});

test("a member's own keywords are kept, also when they resemble a routing tag", () => {
    assert.deepEqual(keywordTags(['news', 'course-notes', 'prototype', 'courses']), [
        'news',
        'course-notes',
        'prototype',
        'courses',
    ]);
    assert.deepEqual(keywordTags(undefined), []);
});
