import assert from 'node:assert/strict';
import { test } from 'node:test';

import { defaultOrganiserRows } from '../src/features/lms/pages/CourseWizard/organiserDefaults.ts';

test('without a preset organiser the list is empty and names no Library author', () => {
    assert.deepEqual(defaultOrganiserRows(null), []);
    assert.deepEqual(defaultOrganiserRows(undefined), []);
});

test('the preset organiser is the one the server offers, with its name', () => {
    assert.deepEqual(defaultOrganiserRows({ library_author_id: 61, name: 'Test Organiser' }), [
        {
            library_author_id: 61,
            role: 'organiser',
            name: 'Test Organiser',
            display_name: '',
            sort_order: 0,
            grant_access: false,
            receive_notifications: false,
        },
    ]);
});
