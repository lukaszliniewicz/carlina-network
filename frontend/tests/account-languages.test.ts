import assert from 'node:assert/strict';
import test from 'node:test';
import {
    accountLanguageForPage,
    accountLanguagesFromSettings,
} from '../src/features/directory/registration/accountLanguages.ts';

// The choices as the page settings carry them (interface_languages in inc/site-languages.php, names from its list).
const seven = [
    { value: 'en', label: 'English' },
    { value: 'de', label: 'Deutsch' },
    { value: 'hi', label: 'हिन्दी' },
    { value: 'hu', label: 'Magyar' },
    { value: 'ja', label: '日本語' },
    { value: 'nl', label: 'Nederlands' },
    { value: 'pl', label: 'Polski' },
];

test('the sign-up choice offers the languages the server sends, in its order', () => {
    assert.deepEqual(
        accountLanguagesFromSettings({ interface_languages: seven, source_language: 'en' }),
        seven,
    );
});

test('entries without a code or a name are not offered', () => {
    const offered = accountLanguagesFromSettings({
        interface_languages: [
            { value: '', label: 'None' },
            { value: 'fr', label: 'Français' },
            { value: 'es' },
        ] as never,
    });
    assert.deepEqual(offered, [{ value: 'fr', label: 'Français' }]);
});

test('a page that sends no choices offers its own language alone, so no choice is shown', () => {
    assert.deepEqual(accountLanguagesFromSettings({ source_language: 'fr' }), [
        { value: 'fr', label: 'fr' },
    ]);
    assert.deepEqual(accountLanguagesFromSettings(undefined), [{ value: 'en', label: 'en' }]);
});

test('the choice is preselected from the page language, then the first choice the site offers', () => {
    assert.equal(accountLanguageForPage(seven, 'pl', 'en-US'), 'pl');
    assert.equal(accountLanguageForPage(seven, '', 'de-DE'), 'de');
    assert.equal(accountLanguageForPage(seven, 'pl-PL', ''), 'pl');
    assert.equal(accountLanguageForPage(seven, 'xx', 'fr-FR'), 'en');
    assert.equal(accountLanguageForPage(seven, '', ''), 'en');
    assert.equal(accountLanguageForPage([{ value: 'fr', label: 'Français' }], 'de', 'en'), 'fr');
});
