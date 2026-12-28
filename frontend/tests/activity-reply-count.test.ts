import assert from 'node:assert/strict';
import test from 'node:test';
import {
    countNestedActivityReplies,
    getActivityReplyCount,
} from '../src/shared/utils/flattenThreads.ts';
import type { Activity } from '../src/types/index.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const reply = (id: number, comments: Activity[] = []): Activity => ({
    id,
    type: 'activity_comment',
    component: 'activity',
    user_id: id,
    item_id: 1,
    secondary_item_id: 1,
    date: '2026-07-31T00:00:00Z',
    content: '',
    comments,
});

test('reply counts include every level in a nested activity tree', () => {
    const comments = [reply(2, [reply(3, [reply(4), reply(5, [reply(6)])])]), reply(7)];

    assert.equal(countNestedActivityReplies(comments), 6);
    assert.equal(getActivityReplyCount({ comments, comment_count: 2 }), 6);
});

test('the server count remains the fallback when comments were not embedded', () => {
    assert.equal(getActivityReplyCount({ comments: undefined, comment_count: 11 }), 11);
    assert.equal(getActivityReplyCount({ comments: [], comment_count: undefined }), 0);
});

test('deep trees are counted iteratively without recursive stack growth', () => {
    let tree = reply(2501);
    for (let id = 2500; id >= 1; id -= 1) {
        tree = reply(id, [tree]);
    }

    assert.equal(countNestedActivityReplies([tree]), 2501);
});
