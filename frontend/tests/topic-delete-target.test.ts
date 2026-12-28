import assert from 'node:assert/strict';
import test from 'node:test';
import { topicDeleteGroupId } from '../src/features/activity/utils/topicDelete.ts';

test('a group topic listed among the sitewide topics is deleted in its own group', () => {
    assert.equal(topicDeleteGroupId({ group_id: 7 }, null), 7);
});

test('a sitewide topic keeps the sitewide scope of the list', () => {
    assert.equal(topicDeleteGroupId({ group_id: 0 }, null), null);
    assert.equal(topicDeleteGroupId({}, null), null);
});

test('a topic on a group page is deleted in that group', () => {
    assert.equal(topicDeleteGroupId({ group_id: 7 }, 7), 7);
    assert.equal(topicDeleteGroupId({}, 7), 7);
});
