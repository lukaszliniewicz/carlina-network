import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildTimezoneOptions,
    filterTimezoneOptions,
    formatTimezoneLabel,
    formatTimezoneOffset,
    getTimezoneOptions,
    isValidTimezone,
    normalizeTimezoneSearch,
} from '../src/shared/utils/timezone.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

test('timezone options pin UTC, the detected zone, and a valid persisted alias without duplicates', () => {
    const options = buildTimezoneOptions(
        ['Europe/London', 'America/New_York', 'UTC', 'Invalid/Zone'],
        'Europe/Warsaw',
        'US/Eastern',
    );

    assert.deepEqual(
        options.slice(0, 3).map((option) => option.value),
        ['UTC', 'Europe/Warsaw', 'US/Eastern'],
    );
    assert.equal(options.filter((option) => option.value === 'UTC').length, 1);
    assert.equal(
        options.some((option) => option.value === 'Invalid/Zone'),
        false,
    );
    assert.equal(options.find((option) => option.value === 'Europe/Warsaw')?.isDetected, true);
});

test('timezone labels and search accept friendly, raw-IANA, and reordered token input', () => {
    const summer = new Date('2026-07-01T12:00:00Z');
    const options = buildTimezoneOptions(
        ['America/New_York', 'America/North_Dakota/New_Salem', 'Europe/London'],
        'UTC',
        '',
        summer,
    );

    assert.equal(
        formatTimezoneLabel('America/North_Dakota/New_Salem', summer),
        'New Salem (UTC-5)',
    );
    assert.equal(formatTimezoneOffset('Asia/Kolkata', summer), 'UTC+5:30');
    assert.equal(formatTimezoneLabel('UTC', summer), 'UTC');
    assert.equal(normalizeTimezoneSearch(' America/New_York '), 'america new york');
    assert.deepEqual(
        filterTimezoneOptions(options, 'new york').map((option) => option.value),
        ['America/New_York'],
    );
    assert.deepEqual(
        filterTimezoneOptions(options, 'salem america').map((option) => option.value),
        ['America/North_Dakota/New_Salem'],
    );
    assert.deepEqual(
        filterTimezoneOptions(options, 'UTC').map((option) => option.value),
        ['UTC'],
    );
});

test('runtime options are memoized and always expose UTC', () => {
    const first = getTimezoneOptions('Europe/Warsaw');
    const second = getTimezoneOptions('Europe/Warsaw');

    assert.strictEqual(first, second);
    assert.equal(first[0]?.value, 'UTC');
    assert.equal(
        first.some((option) => option.value === 'Europe/Warsaw'),
        true,
    );
});

test('timezone validation rejects arbitrary text and fixed offsets', () => {
    assert.equal(isValidTimezone('Europe/Warsaw'), true);
    assert.equal(isValidTimezone('not a timezone'), false);
    assert.equal(isValidTimezone('+02:00'), false);
});

test('an invalid persisted value is not promoted into the strict option set', () => {
    const options = buildTimezoneOptions(['Europe/London'], 'UTC', 'Made/Up');
    assert.equal(
        options.some((option) => option.value === 'Made/Up'),
        false,
    );
    assert.equal(buildTimezoneOptions([], 'UTC', ' Europe/Warsaw ').length, 1);
});

test('changing the selected timezone reuses common labels and preserves a runtime-omitted alias', () => {
    const base = getTimezoneOptions();
    const original = Intl.DateTimeFormat;
    let offsetFormats = 0;
    Intl.DateTimeFormat = new Proxy(original, {
        construct(target, args, newTarget) {
            if (args[1]?.timeZoneName === 'shortOffset') offsetFormats++;
            return Reflect.construct(target, args, newTarget);
        },
    });
    try {
        const selected = getTimezoneOptions('Pacific/Auckland');
        assert.equal(
            offsetFormats,
            0,
            'Selecting a listed timezone must not format the entire list again',
        );
        assert.strictEqual(
            selected.find((option) => option.value === 'Pacific/Auckland'),
            base.find((option) => option.value === 'Pacific/Auckland'),
        );
        assert.equal(new Set(selected.map((option) => option.value)).size, selected.length);
        const alias = getTimezoneOptions('US/Eastern');
        assert.ok(alias.some((option) => option.value === 'US/Eastern'));
        assert.ok(offsetFormats <= 2, 'Only the alias and detected zone may require a new offset');
        assert.strictEqual(getTimezoneOptions('US/Eastern'), alias);
    } finally {
        Intl.DateTimeFormat = original;
    }
});
