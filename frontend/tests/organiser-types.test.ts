import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    defaultOrganiserType,
    organiserTypeChoices,
    type OrganiserTypeChoice,
} from '../src/features/groups/utils/organiserTypes.ts';

const calendarTypes: OrganiserTypeChoice[] = [
    { slug: 'chapter', name: 'Chapter' },
    { slug: 'member_group', name: 'Member Group' },
    { slug: 'example_body', name: 'Example Body' },
];

test('the form offers the types the calendar gives, in its order', () => {
    assert.deepEqual(organiserTypeChoices(calendarTypes, undefined), calendarTypes);
    assert.deepEqual(organiserTypeChoices(calendarTypes, 'member_group'), calendarTypes);
});

test('an event keeps its type when the calendar no longer offers it', () => {
    assert.deepEqual(organiserTypeChoices(calendarTypes, 'retired_type'), [
        ...calendarTypes,
        { slug: 'retired_type', name: 'retired_type' },
    ]);
});

test('no calendar types yet leaves only the stored type, or nothing', () => {
    assert.deepEqual(organiserTypeChoices(undefined, undefined), []);
    assert.deepEqual(organiserTypeChoices([], ''), []);
    assert.deepEqual(organiserTypeChoices([], 'member_group'), [
        { slug: 'member_group', name: 'member_group' },
    ]);
});

test('a new event starts with the member group type when the calendar has it', () => {
    assert.equal(defaultOrganiserType(calendarTypes), 'member_group');
});

test('a calendar without the member group type starts with its first type', () => {
    assert.equal(
        defaultOrganiserType([{ slug: 'example_body', name: 'Example Body' }]),
        'example_body',
    );
});

test('a calendar with no types gives a new event no type', () => {
    assert.equal(defaultOrganiserType([]), '');
});
