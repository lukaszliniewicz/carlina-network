import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    mentionedPeople,
    newGuestMentions,
    personKeys,
} from '../src/features/activity/utils/guestMentions.ts';

test('a post lists each mentioned person once, with the name written for them', () => {
    const html = [
        '<p>Hi <span class="mention" data-type="mention" data-id="jdoe" data-label="Jane Doe">@Jane Doe</span>',
        'and <span class="mention" data-type="mention" data-id="jdoe" data-label="Jane Doe">@Jane Doe</span>',
        '<span data-type="mention" data-id="amy&amp;b" data-label="Amy">@Amy</span>',
        '<span class="tag">#budget</span> <span class="mention">@plain</span></p>',
    ].join(' ');
    assert.deepEqual(mentionedPeople(html), [
        { key: 'jdoe', label: 'Jane Doe' },
        { key: 'amy&b', label: 'Amy' },
    ]);
});

test('a person is matched by id, mention name or slug, whichever a list gives', () => {
    const keys = personKeys([
        { id: 7, mention_name: 'jdoe', slug: 'jane-doe' },
        { id: 8, mention_name: '', slug: undefined },
    ]);
    assert.deepEqual([...keys].sort(), ['7', '8', 'jane-doe', 'jdoe']);
});

test('only people who are neither members nor current guests need the question', () => {
    const mentioned = [
        { key: 'jdoe', label: 'Jane Doe' },
        { key: 'guest-name', label: 'Guest' },
        { key: '9', label: 'Numbered guest' },
        { key: 'outsider', label: 'Outsider' },
    ];
    const members = personKeys([{ id: 1, mention_name: 'jdoe' }]);
    const guests = personKeys([{ id: 9, mention_name: 'guest-name' }]);
    assert.deepEqual(newGuestMentions(mentioned, members, guests), [
        { key: 'outsider', label: 'Outsider' },
    ]);
});

test('nobody is new when every mentioned person is a member or a guest already', () => {
    const mentioned = [{ key: 'jdoe', label: 'Jane Doe' }];
    assert.deepEqual(
        newGuestMentions(mentioned, personKeys([{ id: 1, mention_name: 'jdoe' }]), new Set()),
        [],
    );
});
