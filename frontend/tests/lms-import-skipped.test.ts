import assert from 'node:assert/strict';
import test from 'node:test';
import './support/wp-i18n-stub.ts';

const { importSkippedItems, importSkippedSentence } =
    await import('../src/features/lms/utils/importSkipped.ts');

test('a session video the course page cannot play says that its file became a material', () => {
    assert.equal(
        importSkippedSentence({
            kind: 'session_video',
            title: 'Slides and talk',
            reason: 'not_playable',
        }),
        'Slides and talk: the course page cannot play its file, so the file was added as a material.',
    );
});

test('an item the import changed for a reason this screen does not know still names the item', () => {
    assert.equal(
        importSkippedSentence({ kind: 'unknown_kind', title: 'Lesson 3', reason: 'future_reason' }),
        'Lesson 3 was not brought over as it is in the Library.',
    );
});

test('a part below the second level says that it was added as a time of its session', () => {
    assert.equal(
        importSkippedSentence({ kind: 'time', title: 'Deep time', reason: 'flattened' }),
        'Deep time was added as a separate time slot of its session, because the course page shows two levels.',
    );
});

test('a recording left out of a course with sessions says so', () => {
    assert.equal(
        importSkippedSentence({
            kind: 'course_video',
            title: 'Spring talk',
            reason: 'sessions_present',
        }),
        'Spring talk has a recording of its own, but the course has sessions, so the recording was not imported.',
    );
});

test('an answer from a server without the skipped list reads as nothing skipped', () => {
    assert.deepEqual(importSkippedItems({}), []);
    assert.deepEqual(importSkippedItems({ skipped: null }), []);
    assert.deepEqual(importSkippedItems({ skipped: 'none' as unknown as [] }), []);
});

test('an answer with a skipped list passes the list on unchanged', () => {
    const skipped = [{ kind: 'time', title: 'Deep time', reason: 'flattened' }];
    assert.equal(importSkippedItems({ skipped }), skipped);
});
