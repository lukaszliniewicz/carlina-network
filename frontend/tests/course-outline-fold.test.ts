import assert from 'node:assert/strict';
import test from 'node:test';
import {
    earlierFoldCount,
    outlineGroups,
} from '../src/features/lms/pages/CourseView/outlineFold.ts';

const held = { held: true, ahead: false };
const ahead = { held: false, ahead: true };
const undated = { held: false, ahead: false };

test('the sessions held at the start fold, all but the last of them', () => {
    // 15 sessions, 9 held: eight fold, the ninth (the last held) and the ones ahead show.
    assert.equal(earlierFoldCount([...Array(9).fill(held), ...Array(6).fill(ahead)]), 8);
});

test('with nothing ahead the whole list shows', () => {
    assert.equal(earlierFoldCount(Array(15).fill(held)), 0);
    assert.equal(earlierFoldCount([...Array(5).fill(held), undated]), 0);
});

test('one line never folds a single session', () => {
    assert.equal(earlierFoldCount([held, held, ahead]), 0);
    assert.equal(earlierFoldCount([held, held, held, ahead]), 2);
});

test('only the run at the start folds: an undated unit ends it', () => {
    assert.equal(earlierFoldCount([undated, held, held, held, ahead]), 0);
    assert.equal(earlierFoldCount([held, held, held, undated, held, ahead]), 2);
});

test('a self-paced course, undated throughout, folds nothing', () => {
    assert.equal(earlierFoldCount(Array(12).fill(undated)), 0);
    assert.equal(earlierFoldCount([]), 0);
});

test('dated sessions divide into past and upcoming', () => {
    assert.deepEqual(outlineGroups([held, held, held, ahead]), { past: 3, upcoming: 1 });
    assert.deepEqual(outlineGroups([held, held]), { past: 2, upcoming: 0 });
    assert.deepEqual(outlineGroups([ahead, ahead]), { past: 0, upcoming: 2 });
});

test('no headings where they would mislead', () => {
    // A lesson without a date, sessions out of date order, or a single session.
    assert.equal(outlineGroups([held, undated, ahead]), null);
    assert.equal(outlineGroups([held, ahead, held]), null);
    assert.equal(outlineGroups([ahead]), null);
    assert.equal(outlineGroups([]), null);
});
