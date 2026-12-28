import assert from 'node:assert/strict';
import test from 'node:test';
import { oneClickEmailSwitch } from '../src/features/directory/components/member-tabs/oneClickEmailSwitch.ts';

test('without a projection the poll email switch follows the preference', () => {
    assert.deepEqual(oneClickEmailSwitch(true, undefined), {
        checked: true,
        disabled: false,
        reason: '',
    });
    assert.deepEqual(oneClickEmailSwitch(false, undefined), {
        checked: false,
        disabled: false,
        reason: '',
    });
});

test('an unsubscribe in force shows the poll switch off, and the member can switch it on', () => {
    const projection = { enabled: false, configurable: true, reason: 'unsubscribe' };
    assert.deepEqual(oneClickEmailSwitch(true, projection), {
        checked: false,
        disabled: false,
        reason: 'unsubscribe',
    });
});

test('a block the member cannot lift keeps the poll switch off and disabled', () => {
    const projection = { enabled: false, configurable: false, reason: 'complaint' };
    assert.deepEqual(oneClickEmailSwitch(true, projection), {
        checked: false,
        disabled: true,
        reason: 'complaint',
    });
});

test('a poll email switched on and not refused shows as on', () => {
    const projection = { enabled: true, configurable: true, reason: '' };
    assert.deepEqual(oneClickEmailSwitch(true, projection), {
        checked: true,
        disabled: false,
        reason: '',
    });
});
