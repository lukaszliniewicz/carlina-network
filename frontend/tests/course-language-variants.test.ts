import assert from 'node:assert/strict';
import test from 'node:test';
import { resolveAvailableCourseLanguage } from '../src/features/lms/pages/CourseView/contentLanguagePreference.ts';

// Two variants of one language, as a server that offers Simplified and Traditional Chinese lists them.
const variants = ['en', 'zh-Hans', 'zh-Hant'];

test('the variant asked for is the one served, not the first of its language', () => {
    assert.equal(
        resolveAvailableCourseLanguage({
            requestedLanguage: 'zh-Hant',
            sourceLanguage: 'en',
            availableLanguages: variants,
        }),
        'zh-Hant',
    );
});

test('an exact variant match ignores case', () => {
    assert.equal(
        resolveAvailableCourseLanguage({
            requestedLanguage: 'ZH-hant',
            sourceLanguage: 'en',
            availableLanguages: variants,
        }),
        'zh-Hant',
    );
});

test('a source language variant is preferred over another variant of the same language', () => {
    assert.equal(
        resolveAvailableCourseLanguage({
            requestedLanguage: 'fr-FR',
            sourceLanguage: 'zh-Hant',
            availableLanguages: ['zh-Hans', 'zh-Hant'],
        }),
        'zh-Hant',
    );
});

test('a language with no exact variant still resolves to one of its own', () => {
    assert.equal(
        resolveAvailableCourseLanguage({
            requestedLanguage: 'fr-FR',
            sourceLanguage: 'en',
            availableLanguages: ['en', 'fr'],
        }),
        'fr',
    );
});
