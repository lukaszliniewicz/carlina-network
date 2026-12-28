import assert from 'node:assert/strict';
import { test } from 'node:test';
import { csvCell, csvFile } from '../src/shared/utils/csvCell.ts';

test('text that a spreadsheet would run as a formula is kept as text', () => {
    assert.equal(
        csvCell('=HYPERLINK("https://example.test","open")'),
        `"'=HYPERLINK(""https://example.test"",""open"")"`,
    );
    assert.equal(csvCell('+44 20 7946 0000'), `"'+44 20 7946 0000"`);
    assert.equal(csvCell('-cmd'), `"'-cmd"`);
    assert.equal(csvCell('@SUM(A1:A2)'), `"'@SUM(A1:A2)"`);
    assert.equal(csvCell('\tcmd'), `"'\tcmd"`);
    assert.equal(csvCell('\rcmd'), `"'\rcmd"`);
});

test('ordinary text is quoted, with its quotation marks doubled', () => {
    assert.equal(csvCell('Alex Morgan'), `"Alex Morgan"`);
    assert.equal(csvCell('Ann "A" Lee'), `"Ann ""A"" Lee"`);
    assert.equal(csvCell('1+1'), `"1+1"`);
});

test('numbers stay numbers, negative ones included', () => {
    assert.equal(csvCell(37.5), '37.5');
    assert.equal(csvCell(-3), '-3');
    assert.equal(csvCell(0), '0');
});

test('an empty value is an empty cell', () => {
    assert.equal(csvCell(null), '""');
    assert.equal(csvCell(undefined), '""');
});

test('a CSV file starts with a UTF-8 byte order mark and joins its lines with CRLF', () => {
    const file = csvFile([csvCell('Zoë Ñúñez'), csvCell(37.5)]);
    assert.equal(file, '\uFEFF"Zoë Ñúñez"\r\n37.5');
    assert.equal(file.charCodeAt(0), 0xfeff);
});
