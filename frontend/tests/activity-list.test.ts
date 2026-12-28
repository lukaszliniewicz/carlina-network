import assert from 'node:assert/strict';
import test from 'node:test';
import {
    listHoldsActivity,
    uniqueActivities,
    withPostFirst,
} from '../src/features/activity/utils/activityList.ts';

// The feed as members see it: a post and its replies, replies nested to any depth, pages that can overlap.

const post = (id: number, comments: ReturnType<typeof post>[] = []) => ({ id, comments });

test('a post is found, and so is a reply at any depth under it', () => {
    const list = [post(1, [post(11, [post(12, [post(13)])])]), post(2)];

    assert.equal(listHoldsActivity(list, 2), true);
    assert.equal(listHoldsActivity(list, 1), true);
    assert.equal(listHoldsActivity(list, 13), true);
    assert.equal(listHoldsActivity(list, 99), false);
});

test('a post that arrives on two pages is listed once, where it first appeared', () => {
    const firstPage = [post(5, [post(51)]), post(4)];
    const secondPage = [post(4), post(3)];

    const list = uniqueActivities([firstPage, secondPage]);

    assert.deepEqual(
        list.map((item) => item.id),
        [5, 4, 3],
    );
    assert.deepEqual(
        list[0].comments.map((item) => item.id),
        [51],
    );
});

test('a post fetched by its own address goes to the top, unless the list already holds it', () => {
    const list = [post(7), post(8, [post(81)])];

    assert.deepEqual(
        withPostFirst(list, post(6)).map((item) => item.id),
        [6, 7, 8],
    );
    assert.equal(withPostFirst(list, post(8)), list);
    assert.equal(withPostFirst(list, post(81)), list);
    assert.equal(withPostFirst(list, null), list);
});
