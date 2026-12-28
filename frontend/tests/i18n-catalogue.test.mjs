import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import {
    correctTranslations,
    entryId,
    fillTranslations,
    missingReport,
    parsePo,
    translationProblems,
} from '../../scripts/i18n-catalogue.mjs';

const header = (plural = 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 ? 1 : 2);') =>
    ['msgid ""', 'msgstr ""', '"Language: pl_PL\\n"', `"Plural-Forms: ${plural}\\n"`, ''].join(
        '\n',
    );

const polish = [
    header(),
    '#: src/a.tsx',
    'msgid "Save"',
    'msgstr "Zapisz"',
    '',
    '#. translators: %s: a name.',
    '#: inc/b.php',
    '#, php-format',
    'msgid "Hello %s"',
    'msgstr ""',
    '',
    '#: src/levels.ts',
    'msgctxt "sensitivity level"',
    'msgid "General"',
    'msgstr ""',
    '',
    '#: src/count.ts',
    '#, fuzzy, js-format',
    'msgid "%d change"',
    'msgid_plural "%d changes"',
    'msgstr[0] "%d zmiana"',
    'msgstr[1] ""',
    'msgstr[2] ""',
    '',
    '#: inc/mail.php',
    'msgid ""',
    '"Hello %1$s,\\n"',
    '"\\n"',
    '"Say \\"yes\\".\\n"',
    'msgstr ""',
    '',
].join('\n');

const byMsgid = (catalogue, msgid) => catalogue.entries.find((entry) => entry.msgid === msgid);

test('reads context, plural forms, continued strings and escapes', () => {
    const catalogue = parsePo(polish);
    assert.equal(catalogue.nplurals, 3);
    assert.equal(catalogue.entries.length, 5);
    assert.equal(byMsgid(catalogue, 'Save').translated, true);
    assert.equal(byMsgid(catalogue, 'Hello %s').translated, false);
    assert.deepEqual(byMsgid(catalogue, 'Hello %s').notes, ['translators: %s: a name.']);
    assert.equal(byMsgid(catalogue, 'General').msgctxt, 'sensitivity level');
    assert.equal(byMsgid(catalogue, 'General').key, 'sensitivity level\u0004General');
    const plural = byMsgid(catalogue, '%d change');
    assert.equal(plural.msgidPlural, '%d changes');
    assert.deepEqual(plural.flags, ['fuzzy', 'js-format']);
    assert.equal(plural.translated, false, 'a fuzzy or partly filled entry is not translated');
    assert.ok(byMsgid(catalogue, 'Hello %1$s,\n\nSay "yes".\n'));
});

test('a work-file id depends on the context and the message only', () => {
    const plain = { msgctxt: null, msgid: 'General' };
    const level = { msgctxt: 'sensitivity level', msgid: 'General' };
    assert.match(entryId(plain), /^[0-9a-f]{10}$/);
    assert.equal(entryId(plain), entryId({ ...plain, msgidPlural: 'Generals' }));
    assert.notEqual(entryId(plain), entryId(level));
});

test('a translation keeps the placeholders, names and tags of the English', () => {
    const entry = (msgid, msgidPlural = null) => ({ msgid, msgidPlural });
    const errors = (msgid, value, nplurals = 2, msgidPlural = null) =>
        translationProblems(entry(msgid, msgidPlural), value, nplurals).errors;

    assert.deepEqual(errors('%1$s invited %2$s', '%2$s zaprosił(a) %1$s'), []);
    assert.equal(
        errors('%s of %d', '%d z %s').length,
        1,
        'unnumbered conversions keep their order',
    );
    assert.deepEqual(errors('%s of %d', '%2$d z %1$s'), []);
    assert.equal(errors('<actor/> joined <group/>', '<actor/> dołączył(a)').length, 1);
    assert.deepEqual(
        errors('Read <link>the guide</link>.', 'Przeczytaj <link>przewodnik</link>.'),
        [],
    );
    assert.equal(errors('Next ({current} of {total})', 'Dalej ({current})').length, 1);
    assert.equal(errors('Hello\n', 'Cześć').length, 1, 'a closing newline stays');
    assert.equal(errors('Save', '  ').length, 1);
    assert.equal(errors('Save', ['Zapisz']).length, 1);
    assert.equal(
        errors('50% done', '50% gotowe').length,
        0,
        'a percent sign in prose is not a placeholder',
    );
});

test('a plural entry takes one form per plural form, each like the singular or the plural', () => {
    const entry = { msgid: 'One member', msgidPlural: '%d members' };
    assert.deepEqual(
        translationProblems(entry, ['Jeden członek', '%d członków', '%d członków'], 3).errors,
        [],
    );
    assert.deepEqual(translationProblems(entry, ['%d メンバー'], 1).errors, []);
    assert.equal(translationProblems(entry, ['Jeden członek', '%d członków'], 3).errors.length, 1);
    assert.equal(translationProblems(entry, 'Jeden członek', 3).errors.length, 1);
    assert.deepEqual(
        translationProblems({ msgid: 'Zoom', msgidPlural: null }, 'Zoom', 2).warnings,
        [],
    );
    assert.equal(
        translationProblems({ msgid: 'Members', msgidPlural: null }, 'Members', 2).warnings.length,
        1,
    );
});

test('the report counts what each language file lacks and lists what is left to translate', () => {
    const template = parsePo(
        [
            header(),
            '#: src/a.tsx',
            'msgid "Save"',
            'msgstr ""',
            '',
            '#: inc/b.php',
            '#: src/c.tsx',
            'msgid "Hello %s"',
            'msgstr ""',
            '',
            '#: src/levels.ts',
            'msgctxt "sensitivity level"',
            'msgid "General"',
            'msgstr ""',
            '',
            '#: src/new.tsx',
            'msgid "New"',
            'msgstr ""',
            '',
        ].join('\n'),
    );
    const { locales, items } = missingReport(template, { pl_PL: parsePo(polish) });
    assert.deepEqual(
        { ...locales.pl_PL, plural_forms: undefined },
        {
            plural_forms: undefined,
            nplurals: 3,
            absent: 1,
            retired: 2,
            stale_references: 1,
            untranslated: 2,
        },
    );
    assert.deepEqual(
        items.map(({ msgid, msgctxt, locales: needed }) => [msgid, msgctxt, needed]),
        [
            ['Hello %s', undefined, ['pl_PL']],
            ['General', 'sensitivity level', ['pl_PL']],
            ['New', undefined, ['pl_PL']],
        ],
    );
    assert.deepEqual(items[0].files, ['inc/b.php', 'src/c.tsx']);

    const since = new Set(['Save', 'Hello %s']);
    assert.deepEqual(
        missingReport(template, { pl_PL: parsePo(polish) }, since).items.map(({ msgid }) => msgid),
        ['General', 'New'],
    );
});

test('translations fill untranslated entries and leave reviewed text alone', () => {
    const catalogue = parsePo(polish);
    const id = (msgid) => entryId(byMsgid(catalogue, msgid));
    const result = fillTranslations(polish, {
        [id('Hello %s')]: 'Cześć %s',
        [id('General')]: 'Ogólny',
        [id('%d change')]: ['%d zmiana', '%d zmiany', '%d zmian'],
        [id('Hello %1$s,\n\nSay "yes".\n')]: 'Cześć %1$s,\n\nPowiedz „tak” albo "tak".\n',
        [id('Save')]: 'Zapisz',
    });
    assert.deepEqual(result.errors, []);
    assert.equal(result.filled, 4);
    assert.equal(result.unchanged, 1);
    assert.equal(result.untranslated, 0);
    const filled = parsePo(result.text);
    assert.equal(byMsgid(filled, 'General').msgstr[0], 'Ogólny');
    assert.deepEqual(byMsgid(filled, '%d change').msgstr, ['%d zmiana', '%d zmiany', '%d zmian']);
    assert.deepEqual(byMsgid(filled, '%d change').flags, ['js-format'], 'filling clears fuzzy');
    assert.equal(
        byMsgid(filled, 'Hello %1$s,\n\nSay "yes".\n').msgstr[0],
        'Cześć %1$s,\n\nPowiedz „tak” albo "tak".\n',
    );
    assert.deepEqual(byMsgid(filled, 'Hello %s').notes, ['translators: %s: a name.']);
    assert.equal(fillTranslations(result.text, {}).text, result.text);
});

test('nothing is filled from a value that would overwrite or break an entry', () => {
    const catalogue = parsePo(polish);
    const id = (msgid) => entryId(byMsgid(catalogue, msgid));
    const result = fillTranslations(polish, {
        [id('Save')]: 'Zachowaj',
        [id('Hello %s')]: 'Cześć',
        [id('%d change')]: ['%d zmiana', '%d zmiany'],
        '0000000000': 'Nieznany',
    });
    assert.equal(result.errors.length, 4);
    assert.match(result.errors.join('\n'), /already translated differently/);
    assert.match(result.errors.join('\n'), /not in this language file/);
});

const fixtureText = (path) =>
    readFileSync(new URL(`./fixtures/i18n-corrections/${path}`, import.meta.url), 'utf8');
const fixtureJson = (path) => JSON.parse(fixtureText(path));
const correctionsPo = fixtureText('catalogue/iarf-network-pl_PL.po');
const correctionsExpected = { product: 'iarf-network', locale: 'pl_PL' };
const nonMsgstrLines = (text, msgid) =>
    text
        .replace(/\n+$/, '')
        .split(/\n[ \t]*\n/)
        .find((block) => block.includes(`msgid "${msgid}"`))
        .split('\n')
        .filter((line) => !line.startsWith('msgstr'));

test('corrections change a singular and a plural entry, and nothing else in them', () => {
    const result = correctTranslations(
        correctionsPo,
        fixtureJson('valid/pl_PL.json'),
        correctionsExpected,
    );
    assert.deepEqual(result.errors, []);
    assert.deepEqual(result.warnings, []);
    assert.equal(result.corrected, 2);
    assert.equal(result.unchanged, 0);
    assert.equal(result.untranslated, 2, 'the empty and fuzzy fixture entries are left alone');
    const corrected = parsePo(result.text);
    assert.equal(byMsgid(corrected, 'Access until').msgstr[0], 'Dostęp ważny do');
    assert.deepEqual(byMsgid(corrected, '%d comment').msgstr, [
        '%d komentarz',
        '%d komentarze',
        '%d komentarzy w wątku',
    ]);
    assert.equal(byMsgid(corrected, 'Save').msgstr[0], 'Zapisz');
    for (const msgid of ['Access until', '%d comment'])
        assert.deepEqual(
            nonMsgstrLines(result.text, msgid),
            nonMsgstrLines(correctionsPo, msgid),
            `${msgid}: comments, references, context and flags are untouched`,
        );
    assert.deepEqual(
        result.text.split('\n').filter((line, index) => line !== correctionsPo.split('\n')[index]),
        ['msgstr "Dostęp ważny do"', 'msgstr[2] "%d komentarzy w wątku"'],
    );
});

test('a correction that replaces the expected text with itself is unchanged, not an error', () => {
    const file = fixtureJson('valid/pl_PL.json');
    for (const correction of file.corrections) correction.replace = correction.expect;
    const result = correctTranslations(correctionsPo, file, correctionsExpected);
    assert.deepEqual(result.errors, []);
    assert.equal(result.corrected, 0);
    assert.equal(result.unchanged, 2);
    assert.equal(result.text, correctionsPo);
});

test('each kind of faulty correction is refused with its own message', () => {
    const result = correctTranslations(
        correctionsPo,
        fixtureJson('invalid/entries/pl_PL.json'),
        correctionsExpected,
    );
    assert.equal(result.corrected, 0);
    assert.equal(result.errors.length, 9);
    const errors = result.errors.join('\n');
    assert.match(errors, /not in this language file/);
    assert.match(errors, /id "0000000000" does not match this entry/);
    assert.match(errors, /msgid_plural does not match this entry/);
    assert.match(
        errors,
        /expect differs from the current translation \(changed since the correction was made\)/,
    );
    assert.match(errors, /entry is fuzzy; .*use the normal merge for it/);
    assert.match(errors, /entry is empty; .*use the normal merge for it/);
    assert.match(errors, /expected a list of 3 plural forms/);
    assert.match(errors, /placeholders or markup differ from the English/);
    assert.match(errors, /leading or trailing space differs from the English/);
});

test('a corrections file that names the wrong format, product or locale is refused whole', () => {
    const cases = [
        ['format', /format must be "iarf-catalogue-corrections\/1"/],
        ['product', /product must be "iarf-network"/],
        ['locale', /locale must be "pl_PL" \(from the file name\)/],
    ];
    for (const [folder, pattern] of cases) {
        const result = correctTranslations(
            correctionsPo,
            fixtureJson(`invalid/${folder}/pl_PL.json`),
            correctionsExpected,
        );
        assert.equal(result.corrected, 0, folder);
        assert.equal(result.errors.length, 1, folder);
        assert.match(result.errors[0], pattern);
        assert.equal(result.text, correctionsPo, folder);
    }
});

test('corrections also refuse a missing context, a duplicate, a partly filled entry and a misshapen expect', () => {
    const missingContext = fixtureJson('valid/pl_PL.json');
    delete missingContext.corrections[0].msgctxt;
    assert.match(
        correctTranslations(correctionsPo, missingContext, correctionsExpected).errors.join('\n'),
        /msgctxt must be present \(null or a string\)/,
    );

    const duplicate = fixtureJson('valid/pl_PL.json');
    duplicate.corrections = [duplicate.corrections[0], duplicate.corrections[0]];
    assert.match(
        correctTranslations(correctionsPo, duplicate, correctionsExpected).errors.join('\n'),
        /duplicate correction for this entry/,
    );

    const partlyFilled = {
        format: 'iarf-catalogue-corrections/1',
        product: 'iarf-network',
        locale: 'pl_PL',
        corrections: [
            {
                msgctxt: null,
                msgid: '%d member',
                msgid_plural: '%d members',
                expect: ['%d członek', '', '%d członków'],
                replace: ['%d członek', '%d członkowie', '%d członków'],
            },
        ],
    };
    const partlyFilledPo = correctionsPo.replace('msgstr[1] "%d członkowie"', 'msgstr[1] ""');
    assert.match(
        correctTranslations(partlyFilledPo, partlyFilled, correctionsExpected).errors.join('\n'),
        /entry is partly filled; .*use the normal merge for it/,
    );

    const misshapen = fixtureJson('valid/pl_PL.json');
    misshapen.corrections = [{ ...misshapen.corrections[0], expect: ['Dostęp do'] }];
    assert.match(
        correctTranslations(correctionsPo, misshapen, correctionsExpected).errors.join('\n'),
        /expect differs from the current translation/,
    );
});

test('corrections require the expected product and locale, so the guard cannot be forgotten', () => {
    const file = fixtureJson('valid/pl_PL.json');
    assert.throws(
        () => correctTranslations(correctionsPo, file),
        /correctTranslations requires expected\.product/,
    );
    assert.throws(
        () => correctTranslations(correctionsPo, file, { product: 'iarf-network' }),
        /correctTranslations requires expected\.locale/,
    );
    assert.throws(
        () => correctTranslations(correctionsPo, file, { locale: 'pl_PL' }),
        /correctTranslations requires expected\.product/,
    );
});

test('a plural entry with fewer forms than the language needs is partly filled, not changed', () => {
    const fewerForms = correctionsPo
        .split('\n')
        .filter((line) => !line.startsWith('msgstr[2] "%d członków"'))
        .join('\n');
    const file = {
        format: 'iarf-catalogue-corrections/1',
        product: 'iarf-network',
        locale: 'pl_PL',
        corrections: [
            {
                msgctxt: null,
                msgid: '%d member',
                msgid_plural: '%d members',
                expect: ['%d członek', '%d członkowie'],
                replace: ['%d członek', '%d członkowie', '%d członków'],
            },
        ],
    };
    const result = correctTranslations(fewerForms, file, correctionsExpected);
    assert.equal(result.corrected, 0);
    assert.match(result.errors.join('\n'), /entry is partly filled; .*use the normal merge/);
    assert.doesNotMatch(result.errors.join('\n'), /changed since the correction was made/);
});

test('a correction warning stays a warning, as in a merge', () => {
    const file = fixtureJson('valid/pl_PL.json');
    file.corrections = [{ ...file.corrections[0], replace: 'Access until' }];
    const result = correctTranslations(correctionsPo, file, correctionsExpected);
    assert.deepEqual(result.errors, []);
    assert.equal(result.corrected, 1);
    assert.match(result.warnings.join('\n'), /same as the English/);
});
