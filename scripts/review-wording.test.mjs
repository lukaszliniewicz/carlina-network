import assert from "node:assert/strict";
import { describe, test } from "node:test";
import {
  answersFor,
  missingTranslations,
  parseCatalogue,
  render,
} from "./review-wording.mjs";
import { entryId } from "./i18n-catalogue.mjs";

const SOURCE = `
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\\n"

#. The page where volunteers review.
msgctxt "translation review"
msgid "Translations"
msgstr ""

#, php-format
msgctxt "translation review"
msgid "%d item"
msgid_plural "%d items"
msgstr[0] ""
msgstr[1] ""
`;

const POLISH = `
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\\n"

#. The page where volunteers review.
msgctxt "translation review"
msgid "Translations"
msgstr "Tlumaczenia"

msgctxt "translation review"
msgid "%d item"
msgid_plural "%d items"
msgstr[0] "%d element"
msgstr[1] "%d elementy"
msgstr[2] "%d elementow"
`;

describe("review wording", () => {
  test("parses context, notes, references, plurals and continuations", () => {
    const entries = parseCatalogue(
      '#: frontend/src/features/translations/reviewWording.ts:3\n#. Hello\nmsgctxt "translation review"\nmsgid "One "\n"part"\nmsgid_plural "Many"\nmsgstr[0] "a"\nmsgstr[1] "b"\n',
    );
    assert.equal(entries.length, 1);
    assert.equal(entries[0].msgid, "One part");
    assert.equal(entries[0].msgidPlural, "Many");
    assert.deepEqual(entries[0].msgstrs, ["a", "b"]);
    assert.deepEqual(entries[0].comments, ["Hello"]);
    assert.deepEqual(entries[0].references, [
      "frontend/src/features/translations/reviewWording.ts:3",
    ]);
  });

  test("renders literal calls under the Network domain through its i18n bridge", () => {
    const source = render(parseCatalogue(SOURCE));
    assert.match(
      source,
      /_x\('Translations', 'translation review', 'iarf-network'\)/,
    );
    assert.match(source, /_nx\(\s*'%d item',\s*'%d items',\s*count,/);
    assert.match(source, /translators: The page where volunteers review\./);
    assert.match(source, /from '@\/shared\/i18n\/wordpress'/);
  });

  test("refuses an unexpected context and a duplicate entry", () => {
    const other = parseCatalogue(
      'msgctxt "elsewhere"\nmsgid "Translations"\nmsgstr ""\n',
    );
    assert.throws(() => render(other), /unexpected context/);
    const twice = parseCatalogue(
      'msgctxt "translation review"\nmsgid "Same"\nmsgstr ""\n\nmsgctxt "translation review"\nmsgid "Same"\nmsgstr ""\n',
    );
    assert.throws(() => render(twice), /duplicate/);
  });

  test("answers fill only entries with no translation yet", () => {
    const existing = parseCatalogue(SOURCE);
    const incoming = parseCatalogue(POLISH);
    const { translations, missing, differing } = answersFor(SOURCE, incoming);
    assert.deepEqual(missing, []);
    assert.deepEqual(differing, []);
    assert.equal(translations[entryId(incoming[0])], "Tlumaczenia");
    assert.deepEqual(translations[entryId(incoming[1])], [
      "%d element",
      "%d elementy",
      "%d elementow",
    ]);
    assert.equal(existing.length, 2);
  });

  test("accepts an entry already carrying the vendored translation", () => {
    const { translations, missing, differing } = answersFor(
      POLISH,
      parseCatalogue(POLISH),
    );
    assert.deepEqual(missing, []);
    assert.deepEqual(differing, []);
    assert.equal(Object.keys(translations).length, 2);
  });

  test("names entries a catalogue lacks or carries differently", () => {
    const incoming = parseCatalogue(POLISH);
    const absent = answersFor('msgid ""\nmsgstr ""\n', incoming);
    assert.deepEqual(absent.missing, ["Translations", "%d item"]);
    const other =
      'msgid ""\nmsgstr ""\n\nmsgctxt "translation review"\nmsgid "Translations"\nmsgstr "Inne"\n';
    const conflict = answersFor(other, incoming);
    assert.deepEqual(conflict.differing, ["Translations"]);
    assert.deepEqual(conflict.missing, ["%d item"]);
  });

  test("names the entries that do not carry the vendored translation", () => {
    const incoming = parseCatalogue(POLISH);
    assert.deepEqual(missingTranslations(SOURCE, incoming), [
      "Translations",
      "%d item",
    ]);
    assert.deepEqual(missingTranslations(POLISH, incoming), []);
  });
});
