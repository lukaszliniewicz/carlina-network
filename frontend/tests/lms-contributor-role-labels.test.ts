import assert from 'node:assert/strict';
import test from 'node:test';
import './support/wp-i18n-stub.ts';

const { publicRoleLabel } = await import('../src/features/lms/utils/contributorLabels.ts');

test('the Library credit roles the LMS now offers have their own reader-facing labels', () => {
    assert.equal(publicRoleLabel('translator'), 'Translator');
    assert.equal(publicRoleLabel('translation_editor'), 'Translation editor');
    assert.equal(publicRoleLabel('compiler'), 'Compiler');
    assert.equal(publicRoleLabel('contributor'), 'Contributor');
    assert.equal(publicRoleLabel('corporate_author'), 'Corporate author');
    assert.equal(publicRoleLabel('illustrator'), 'Illustrator');
});

test('the existing course roles keep their labels', () => {
    assert.equal(publicRoleLabel('instructor'), 'Instructor');
    assert.equal(publicRoleLabel('guest'), 'Guest');
});
