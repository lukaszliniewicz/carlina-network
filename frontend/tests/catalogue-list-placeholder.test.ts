import assert from 'node:assert/strict';
import test from 'node:test';
import { keepListWithinSection } from '../src/features/lms/pages/CourseCatalog/catalogueListPlaceholder.ts';

// The catalogue's list is keyed ['lms-courses', scope, language, available language, admin panel].
// While another list loads, the previous one stays only if it is for the same section.

const previous = [{ id: 1, title: 'Spring course' }];
const key = (scope: string, language = 'en', admin = false) => [
    'lms-courses',
    scope,
    language,
    '',
    admin,
];

test('a language change keeps the list in view while the new one loads', () => {
    const keep = keepListWithinSection('mine', false);
    assert.equal(keep(previous, { queryKey: key('mine', 'pl') }), previous);
});

test('a change of section shows no earlier list under the new section', () => {
    const keep = keepListWithinSection('mine', false);
    assert.equal(keep(previous, { queryKey: key('all') }), undefined);
});

test('the admin panel does not keep the list of the courses', () => {
    const keep = keepListWithinSection('mine', true);
    assert.equal(keep(previous, { queryKey: key('mine', 'en', false) }), undefined);
});

test('the first load has nothing to keep', () => {
    assert.equal(keepListWithinSection('mine', false)(undefined, undefined), undefined);
});
