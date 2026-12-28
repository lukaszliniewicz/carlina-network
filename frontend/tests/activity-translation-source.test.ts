import assert from 'node:assert/strict';
import test from 'node:test';
import { activityTranslationLanguage } from '../src/features/activity/utils/activityTranslation.ts';

test('an English site serves its launched languages other than English', () => {
    assert.equal(activityTranslationLanguage(true, null, 'de-DE', ['en', 'de', 'pl'], 'en'), 'de');
    assert.equal(
        activityTranslationLanguage(true, null, 'en-GB', ['en', 'de', 'pl'], 'en'),
        undefined,
    );
});

test('a French site leaves out French as the source, and serves English as a launched language', () => {
    assert.equal(
        activityTranslationLanguage(true, null, 'fr-FR', ['fr', 'de', 'en'], 'fr'),
        undefined,
    );
    assert.equal(activityTranslationLanguage(true, null, 'en-GB', ['fr', 'de', 'en'], 'fr'), 'en');
    assert.equal(activityTranslationLanguage(true, null, 'de-DE', ['fr', 'de', 'en'], 'fr'), 'de');
});

test('a requested language is served only when it is launched and not the source', () => {
    assert.equal(activityTranslationLanguage(true, 'en', 'fr-FR', ['fr', 'de', 'en'], 'fr'), 'en');
    // An override that is not served falls back to the reader's own launched language, never to the source.
    assert.equal(activityTranslationLanguage(true, 'fr', 'de-DE', ['fr', 'de', 'en'], 'fr'), 'de');
    assert.equal(
        activityTranslationLanguage(true, 'fr', 'fr-FR', ['fr', 'de', 'en'], 'fr'),
        undefined,
    );
    assert.equal(activityTranslationLanguage(true, 'nl', 'en-GB', ['fr', 'de', 'en'], 'fr'), 'en');
});

test('the original text, or a disabled feature, shows no translation', () => {
    assert.equal(
        activityTranslationLanguage(true, 'original', 'de-DE', ['en', 'de'], 'en'),
        undefined,
    );
    assert.equal(activityTranslationLanguage(false, null, 'de-DE', ['en', 'de'], 'en'), undefined);
});
