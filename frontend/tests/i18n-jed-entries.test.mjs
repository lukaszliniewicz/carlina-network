import assert from 'node:assert/strict';
import test from 'node:test';

import { jedEntryMatches } from '../../scripts/i18n.mjs';

const header = (pluralForms) => ({ domain: 'iarf-network', 'plural-forms': pluralForms });
const japanese = header('nplurals=1; plural=0;');
const polish = header(
    'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
);
const german = header('nplurals=2; plural=(n != 1);');

test('a plural entry has one form per plural form of the locale', () => {
    assert.equal(jedEntryMatches(['%d件'], true, japanese), true);
    assert.equal(jedEntryMatches(['%d plik', '%d pliki', '%d plików'], true, polish), true);
    assert.equal(jedEntryMatches(['%d Datei', '%d Dateien'], true, german), true);
    assert.equal(jedEntryMatches(['%d plik', '%d pliki'], true, polish), false);
    assert.equal(jedEntryMatches(['%d Datei'], true, german), false);
});

test('untranslated and singular entries pass, anything else fails', () => {
    assert.equal(jedEntryMatches([''], true, polish), true);
    assert.equal(jedEntryMatches(['Speichern'], false, german), true);
    assert.equal(jedEntryMatches(undefined, false, german), false);
    assert.equal(jedEntryMatches('Speichern', false, german), false);
    assert.equal(jedEntryMatches(['a', 'b'], true, {}), true);
});
