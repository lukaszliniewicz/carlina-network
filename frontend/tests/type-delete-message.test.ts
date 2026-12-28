import assert from 'node:assert/strict';
import { test } from 'node:test';
import { typeDeleteMessage } from '../src/features/directory/pages/typeDeleteMessage.ts';

test('the delete question says how many members or groups carry a type and that they lose it', () => {
    assert.equal(
        typeDeleteMessage('Mentors', 0, 'member'),
        'Delete "Mentors"? No members carry it. This cannot be undone.',
    );
    assert.equal(
        typeDeleteMessage('Mentors', 1, 'member'),
        'Delete "Mentors"? 1 member carries it and loses it. This cannot be undone.',
    );
    assert.equal(
        typeDeleteMessage('Circle', 3, 'group'),
        'Delete "Circle"? 3 groups carry it and lose it. This cannot be undone.',
    );
});
