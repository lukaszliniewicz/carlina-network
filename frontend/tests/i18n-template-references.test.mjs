import assert from 'node:assert/strict';
import test from 'node:test';

import { fileReferences } from '../../scripts/i18n.mjs';

const template = (...references) =>
    ['msgid ""', 'msgstr ""', '', ...references, 'msgid "Save"', 'msgstr ""', ''].join('\n');

test('a string that only moves within its file leaves the template unchanged', () => {
    const before = template('#: inc/a.php:10 inc/a.php:40', '#: src/b.tsx:7');
    const after = template('#: inc/a.php:12', '#: inc/a.php:95 src/b.tsx:300');
    assert.equal(fileReferences(before), fileReferences(after));
    assert.equal(fileReferences(before), template('#: inc/a.php', '#: src/b.tsx'));
});

test('a string that reaches another file changes the template', () => {
    const before = template('#: inc/a.php:10');
    const after = template('#: inc/a.php:10 src/b.tsx:7');
    assert.notEqual(fileReferences(before), fileReferences(after));
});

test('each entry keeps its own references', () => {
    const two = [
        '#: inc/a.php:1',
        'msgid "One"',
        'msgstr ""',
        '',
        '#: inc/a.php:2',
        'msgid "Two"',
        'msgstr ""',
        '',
    ].join('\n');
    assert.equal(fileReferences(two).match(/^#: inc\/a\.php$/gm).length, 2);
});
