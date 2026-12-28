import assert from 'node:assert/strict';
import test from 'node:test';
import './support/wp-i18n-stub.ts';

const { importRefusalSentence } = await import('../src/features/lms/utils/importRefusal.ts');

const refusal = (code: string, data?: unknown) =>
    Object.assign(new Error('English server text'), {
        isAxiosError: true,
        response: { status: 422, data: { code, message: 'English server text.', data } },
    });

test('a course the author cannot edit in the Library is refused by its code', () => {
    assert.equal(
        importRefusalSentence(refusal('course_import_not_allowed', { status: 403 })),
        'you cannot import this course, because you cannot edit it in the Library.',
    );
});

test('a course in a language that is not enabled names the languages from its params', () => {
    assert.equal(
        importRefusalSentence(
            refusal('course_import_language_not_enabled', {
                status: 422,
                params: { languages: ['fr', 'pt-BR'] },
            }),
        ),
        'the course uses a language that is not enabled on this site (fr, pt-BR).',
    );
});

test('a language refusal without its languages is not given a sentence with an empty list', () => {
    assert.equal(
        importRefusalSentence(refusal('course_import_language_not_enabled', { status: 422 })),
        undefined,
    );
});

test('a course that changed in the Library during the import asks for a refresh', () => {
    assert.equal(
        importRefusalSentence(refusal('course_import_reference_changed', { status: 409 })),
        'the course changed in the Library during the import. Refresh the list and try again.',
    );
});

test('a refusal with a code this screen does not know, or a message alone, has no sentence of its own', () => {
    assert.equal(
        importRefusalSentence(refusal('course_import_write_failed', { status: 500 })),
        undefined,
    );
    assert.equal(importRefusalSentence(new Error('network down')), undefined);
});
