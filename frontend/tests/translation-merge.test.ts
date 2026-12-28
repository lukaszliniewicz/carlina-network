import assert from 'node:assert/strict';
import test from 'node:test';
import { mergeBlocks } from '../src/features/lms/pages/CourseWizard/components/translationWorkspace/translationMerge.ts';

const merge = (base: string, mine: string, theirs: string, prefer: 'mine' | 'theirs' = 'mine') => {
    const { blocks, clash } = mergeBlocks([...base], [...mine], [...theirs], prefer);
    return [blocks.join(''), clash];
};

test('what only one person changed is taken from that person', () => {
    assert.deepEqual(merge('abc', 'Abc', 'abC'), ['AbC', false]);
    assert.deepEqual(merge('abc', 'Abc', 'aBc'), ['ABc', false], 'neighbouring passages');
    assert.deepEqual(merge('abc', 'axbc', 'abcy'), ['axbcy', false], 'additions');
    assert.deepEqual(merge('abc', 'ac', 'abcd'), ['acd', false], 'a removal');
    assert.deepEqual(merge('', 'a', ''), ['a', false]);
    assert.deepEqual(merge('abc', 'xbc', 'xbc'), ['xbc', false], 'the same change');
});

test('a passage both changed is a clash, decided by the preference', () => {
    assert.deepEqual(merge('abc', 'Xbc', 'YbC'), ['XbC', true]);
    assert.deepEqual(merge('abc', 'Xbc', 'YbC', 'theirs'), ['YbC', true]);
    assert.deepEqual(merge('a', 'ax', 'ay', 'theirs'), ['ay', true]);
});
