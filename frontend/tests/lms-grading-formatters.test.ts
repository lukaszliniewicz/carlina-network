import test from 'node:test';
import assert from 'node:assert/strict';
import {
    responseText,
    statusLabel,
} from '../src/features/lms/pages/CourseManagementWorkspace/modules/gradingFormatters.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

const item = {
    options: [
        { option_uuid: '63b7efa7-0001', option_text: 'Hak, Muhammad and Ali', is_correct: true },
        { option_uuid: '63b7efa7-0002', option_text: 'The four seasons', is_correct: false },
    ],
};

test('a chosen option is shown by its text, not its id', () => {
    assert.equal(
        responseText({ selected_option_uuid: '63b7efa7-0001' }, item),
        'Hak, Muhammad and Ali',
    );
    assert.equal(
        responseText({ selected_option_uuids: ['63b7efa7-0002', '63b7efa7-0001'] }, item),
        'The four seasons, Hak, Muhammad and Ali',
    );
});

test('an option the snapshot no longer carries falls back to its id', () => {
    assert.equal(responseText({ selected_option_uuid: 'gone' }, item), 'gone');
    assert.equal(responseText({ selected_option_uuid: '63b7efa7-0001' }), '63b7efa7-0001');
});

test('the graded badge uses the filter word Finalised, other statuses read as before', () => {
    assert.equal(statusLabel('graded'), 'Finalised');
    assert.equal(statusLabel('needs_grading'), 'needs grading');
    assert.equal(statusLabel('auto_graded'), 'auto graded');
    assert.equal(statusLabel('returned'), 'returned');
});

test('written answers and empty responses read as before', () => {
    assert.equal(responseText({ text: 'An answer' }, item), 'An answer');
    assert.equal(responseText(null, item), 'No response');
    for (const empty of [[], { selected_option_uuid: '' }, { selected_option_uuids: [] }])
        assert.equal(responseText(empty, item), 'No response');
});
