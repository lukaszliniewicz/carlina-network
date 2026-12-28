import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

let saved = '';
const settings: Record<string, unknown> = {};
Object.defineProperty(globalThis, 'navigator', { value: { language: 'ja' }, configurable: true });
Object.assign(globalThis, {
    window: {
        IARF_Settings: settings,
        // The theme's language control keeps the reader's choice.
        IARFContentLanguage: { version: '1', get: () => saved, set: () => {}, clear: () => {} },
    },
    document: { documentElement: { lang: 'nl' }, cookie: '' },
});

const { pageLanguagePreference, primaryLanguage } =
    await import('../src/features/lms/pageLanguage.ts');
const { themeOwnsContentLanguage } = await import('../src/features/lms/contentLanguageChoice.ts');

beforeEach(() => {
    saved = '';
    for (const key of Object.keys(settings)) delete settings[key];
    settings.locale = 'fr_FR';
});

test("the address decides first, then the reader's saved choice", () => {
    saved = 'pl';
    assert.equal(pageLanguagePreference('?lang=de', 'es').requestedLanguage, 'es');
    assert.equal(pageLanguagePreference('?lang=de', null).requestedLanguage, 'de');
    const reader = pageLanguagePreference('', null);
    assert.deepEqual([reader.requestedLanguage, reader.origin], ['pl', 'saved']);
});

test("the browser's language counts only without the theme's language control", () => {
    const automatic = pageLanguagePreference('', null);
    assert.deepEqual([automatic.requestedLanguage, automatic.origin], ['ja', 'automatic']);
    settings.content_language_control = 'theme';
    assert.ok(themeOwnsContentLanguage(settings), 'the fixture must name the setting correctly');
    assert.equal(pageLanguagePreference('', null).requestedLanguage, 'fr_FR');
});

test('header texts follow the primary subtag of the interface language', () => {
    assert.equal(primaryLanguage(' pt-BR '), 'pt');
    assert.equal(primaryLanguage('de_CH'), 'de');
    assert.equal(primaryLanguage(''), '');
});
