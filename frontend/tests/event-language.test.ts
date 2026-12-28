import assert from 'node:assert/strict';
import test from 'node:test';
import {
    eventLanguageOptions,
    eventLanguagePayload,
} from '../src/features/groups/utils/eventLanguage.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const choices = {
    default: 'en',
    languages: [
        { code: 'en', name: 'English' },
        { code: 'de', name: 'Deutsch (German)' },
    ],
};

test('no field while event translations are switched off', () => {
    assert.equal(eventLanguageOptions(null, 'de'), null);
    assert.equal(eventLanguageOptions(undefined), null);
    assert.deepEqual(eventLanguagePayload(null, false, true, 'de'), {});
});

test('a stored language the registry no longer offers stays selectable', () => {
    const options = eventLanguageOptions(choices, 'nl');
    assert.deepEqual(
        options?.languages.map((language) => language.code),
        ['en', 'de', 'nl'],
    );
    assert.equal(options?.languages[2].name, 'nl (not enabled)');
    assert.equal(choices.languages.length, 2, 'the shared settings are not mutated');
    assert.equal(eventLanguageOptions(choices, 'de')?.languages.length, 2);
});

test('a new event states its language; an edit only when it changed', () => {
    assert.deepEqual(eventLanguagePayload(choices, false, false, 'en'), {
        content_language: 'en',
    });
    assert.deepEqual(eventLanguagePayload(choices, true, false, 'en'), {});
    assert.deepEqual(eventLanguagePayload(choices, true, true, 'de'), {
        content_language: 'de',
    });
    assert.deepEqual(eventLanguagePayload(choices, false, false, ''), {});
});
