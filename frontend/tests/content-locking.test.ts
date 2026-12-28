import assert from 'node:assert/strict';
import test from 'node:test';
import { isCourseFlagEnabled } from '../src/features/lms/utils/contentLocking.ts';

test('course flags read the API string, numeric and boolean forms', () => {
    for (const on of [true, 1, '1']) assert.equal(isCourseFlagEnabled(on), true, String(on));
    for (const off of [false, 0, '0', '', null, undefined, 'false', '2']) {
        assert.equal(isCourseFlagEnabled(off), false, String(off));
    }
});
