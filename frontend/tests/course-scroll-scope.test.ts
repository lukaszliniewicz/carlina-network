import assert from 'node:assert/strict';
import test from 'node:test';
import { courseScrollScope } from '../src/shared/navigation/courseScrollScope.ts';

test('sections and sessions retain the same course scroll scope', () => {
    for (const path of [
        '/network/courses/buddhism/',
        '/network/courses/buddhism/discussion/',
        '/network/courses/buddhism/content/',
        '/network/courses/buddhism/content/session-one/',
        '/network/courses/buddhism/work/',
    ])
        assert.equal(courseScrollScope(path, '/network'), 'buddhism');
    assert.notEqual(courseScrollScope('/network/courses/another/', '/network'), 'buddhism');
});

test('catalogue, editors and unrelated routes do not retain a course position', () => {
    for (const path of [
        '/network/courses/',
        '/network/courses/create',
        '/network/groups/buddhism',
        '/network/courses/buddhism/edit',
        '/network/courses/buddhism/manage/content',
        '/network/courses/buddhism/work/123',
        '/network/courses/buddhism/unknown',
    ])
        assert.equal(courseScrollScope(path, '/network'), undefined);
});

test('the configured app root is respected', () => {
    assert.equal(courseScrollScope('/community/courses/34/notifications/', '/community'), '34');
    assert.equal(courseScrollScope('/network/courses/34/', '/community'), undefined);
});
