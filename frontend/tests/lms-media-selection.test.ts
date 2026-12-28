import assert from 'node:assert/strict';
import test from 'node:test';
import type { CourseMediaTrack } from '../src/types/index.ts';
import {
    defaultSpokenTrackIndex,
    mediaTrackLanguage,
} from '../src/features/lms/utils/mediaSelection.ts';

const published: CourseMediaTrack[] = [
    { role: 'dub', language: 'hu', is_default: true },
    { role: 'main', language: 'en' },
    { role: 'dub', language: 'de' },
];

test('English learner selection wins over an earlier default Hungarian dub', () => {
    assert.equal(defaultSpokenTrackIndex(published, 'en', 'en'), 1);
    assert.equal(defaultSpokenTrackIndex(published, 'de', 'en'), 2);
    assert.equal(mediaTrackLanguage(published[0]), 'hu');
});

test('working and immutable learner records select the same spoken language', () => {
    const working = published.map(({ language, ...track }) => ({
        ...track,
        language_code: language,
    }));
    for (const language of ['en', 'hu', 'de', 'fr']) {
        assert.equal(
            defaultSpokenTrackIndex(working, language, 'en'),
            defaultSpokenTrackIndex(published, language, 'en'),
        );
    }
});

test('missing requested speech falls back to the original before an unrelated default dub', () => {
    assert.equal(defaultSpokenTrackIndex(published, 'fr', 'en'), 1);
    assert.equal(defaultSpokenTrackIndex(published, 'und'), 1);
    assert.equal(
        defaultSpokenTrackIndex(
            [{ role: 'dub', language: 'hu', is_default: true }, { role: 'main' }],
            'en',
            'en',
        ),
        1,
    );
    assert.equal(defaultSpokenTrackIndex([], 'en', 'en'), -1);
});

test('locale normalization accepts regional URL and stored language codes', () => {
    assert.equal(defaultSpokenTrackIndex(published, 'EN_us', 'en'), 1);
    assert.equal(mediaTrackLanguage({ language_code: ' PT_br ' }), 'pt-br');
});
