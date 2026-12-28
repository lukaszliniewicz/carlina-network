import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    getSelectedProfileApps,
    isProfileAppName,
} from '../src/features/directory/components/profileContactApps.ts';

// A member's chosen apps are shown whatever the site offers: the four with a brand mark keep their order,
// and any other choice is kept by its name. A choice is never turned into a destination.
const field = (value: string | string[], raw_value: string | null = null) =>
    ({ value, raw_value }) as Parameters<typeof getSelectedProfileApps>[0];

test('the four known apps come first, in their own order, whatever the stored order', () => {
    assert.deepEqual(getSelectedProfileApps(field('Telegram, WhatsApp')), ['WhatsApp', 'Telegram']);
});

test('a choice the list does not know is kept by its name, after the known apps', () => {
    assert.deepEqual(getSelectedProfileApps(field(['Viber', 'Signal', ' LINE '])), [
        'Signal',
        'Viber',
        'LINE',
    ]);
});

test('choices from the raw value are kept too, once each', () => {
    assert.deepEqual(getSelectedProfileApps(field('Viber', 'Viber,WeChat')), ['Viber', 'WeChat']);
});

test('an empty answer chooses nothing', () => {
    assert.deepEqual(getSelectedProfileApps(field('')), []);
    assert.deepEqual(getSelectedProfileApps(field(' , ')), []);
});

test('only the four apps with a brand mark are recognised as such', () => {
    assert.equal(isProfileAppName('Messenger'), true);
    assert.equal(isProfileAppName('Viber'), false);
});
