import assert from 'node:assert/strict';
import test from 'node:test';
import {
    joinDescriptionSegments,
    replaceDescriptionSegment,
} from '../src/features/lms/pages/CourseWizard/components/translationDescriptionSegments.ts';

test('clearing the middle of three segments keeps the third in third place', () => {
    const segments = ['<p>First</p>', '<p>Second</p>', '<p>Third</p>'];
    const cleared = replaceDescriptionSegment(segments, 1, '');
    assert.equal(cleared.length, 3);
    assert.equal(cleared[0], '<p>First</p>');
    assert.equal(cleared[2], '<p>Third</p>');

    const joined = joinDescriptionSegments(cleared);
    const rejoined = joined.split('\n');
    assert.equal(rejoined.length, 3);
    assert.equal(rejoined[0], '<p>First</p>');
    // The cleared middle segment is kept as an empty paragraph in place.
    assert.equal(rejoined[1].replace(/<[^>]*>/g, '').trim(), '');
    assert.equal(rejoined[2], '<p>Third</p>');
});

test('clearing the first segment does not move the others up', () => {
    const joined = joinDescriptionSegments(
        replaceDescriptionSegment(['<p>First</p>', '<p>Second</p>'], 0, ''),
    );
    assert.deepEqual(joined.split('\n'), ['<p></p>', '<p>Second</p>']);
});

test('replacing a segment beyond the current end pads the gap in place', () => {
    const segments = replaceDescriptionSegment(['<p>Only</p>'], 2, '<p>Third</p>');
    assert.deepEqual(segments, ['<p>Only</p>', '', '<p>Third</p>']);
    assert.deepEqual(joinDescriptionSegments(segments).split('\n'), [
        '<p>Only</p>',
        '<p></p>',
        '<p>Third</p>',
    ]);
});
