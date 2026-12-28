import assert from 'node:assert/strict';
import { test } from 'node:test';
import { assigneeRequestParams } from '../src/features/lms/pages/CourseWizard/components/translationAssigneeQuery.ts';

test('the name typed is sent trimmed, and a blank search is left out', () => {
    assert.deepEqual(assigneeRequestParams('  Ada ', 0), { search: 'Ada', include: undefined });
    assert.deepEqual(assigneeRequestParams('   ', 0), { search: undefined, include: undefined });
});

test('the person already chosen is sent, so the list still names them', () => {
    assert.deepEqual(assigneeRequestParams('', 9), { search: undefined, include: '9' });
    assert.deepEqual(assigneeRequestParams('Ada', 9), { search: 'Ada', include: '9' });
});

test('an unassigned, negative or fractional choice sends no person', () => {
    for (const value of [0, -3, 4.5, Number.NaN]) {
        assert.deepEqual(assigneeRequestParams('', value), {
            search: undefined,
            include: undefined,
        });
    }
});
