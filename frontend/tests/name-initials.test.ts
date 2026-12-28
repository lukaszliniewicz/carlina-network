import assert from 'node:assert/strict';
import test from 'node:test';
import { nameInitials } from '../src/shared/utils/nameInitials.ts';

// A portrait without a photo shows the person's initials (lessons plan, P1b).
test('initials are the first letters of the first and last words', () => {
    assert.equal(nameInitials('Jane Doe'), 'JD');
    assert.equal(nameInitials('Maria del Carmen López'), 'ML');
    assert.equal(nameInitials('  plato  '), 'P');
});

test('abbreviated titles and non-letters are left out', () => {
    assert.equal(nameInitials('Rev. Dr. Jane Doe'), 'JD');
    assert.equal(nameInitials('Prof. Ahmed'), 'A');
    assert.equal(nameInitials('(guest) Anna Nowak'), 'AN');
});

test('letters beyond ASCII and scripts without case are kept whole', () => {
    assert.equal(nameInitials('Łukasz Żółw'), 'ŁŻ');
    assert.equal(nameInitials('山田 太郎'), '山太');
    assert.equal(nameInitials('Dr.'), '');
    assert.equal(nameInitials(''), '');
});
