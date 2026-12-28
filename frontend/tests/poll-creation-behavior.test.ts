import assert from 'node:assert/strict';
import test from 'node:test';
import {
    MAX_OPINION_POLL_OPTIONS,
    MAX_OPINION_POLL_TEXT_LENGTH,
    prepareOpinionPoll,
} from '../src/features/polls/opinionPoll.ts';
import {
    buildSchedulingPollOptions,
    createSchedulingPollDraft,
    parseSchedulingPollTimes,
    setSchedulingDateSelected,
    type SchedulingPollDraft,
} from '../src/features/polls/schedulingPollOptions.ts';

test('opinion polls preserve the valid legacy-sized option set', () => {
    const rawOptions = Array.from({ length: 29 }, (_, index) => `  Option ${index + 1}  `);
    const prepared = prepareOpinionPoll('  Choose priorities  ', rawOptions);

    assert.equal(MAX_OPINION_POLL_OPTIONS, 100);
    assert.equal(MAX_OPINION_POLL_TEXT_LENGTH, 500);
    assert.equal(prepared.question, 'Choose priorities');
    assert.equal(prepared.options.length, 29);
    assert.deepEqual(prepared.duplicateOptions, []);
});

test('opinion poll preparation exposes duplicates and oversized choices', () => {
    const oversized = 'x'.repeat(MAX_OPINION_POLL_TEXT_LENGTH + 1);
    const prepared = prepareOpinionPoll('Question', ['One', ' One ', oversized]);

    assert.deepEqual(prepared.duplicateOptions, ['One']);
    assert.deepEqual(prepared.oversizedOptions, [oversized]);
});

test('scheduling time parsing normalizes, deduplicates, and reports invalid tokens', () => {
    assert.deepEqual(parseSchedulingPollTimes('9:05, 14:30 09:05 nope 24:00'), {
        valid: ['09:05', '14:30'],
        invalid: ['nope', '24:00'],
    });
});

test('scheduling poll hydration detects shared and different per-day times', () => {
    const shared = createSchedulingPollDraft(['2026-08-10 09:00', '2026-08-11 09:00']);
    assert.equal(shared.timeMode, 'global');
    assert.equal(shared.globalTimes, '09:00');

    const perDay = createSchedulingPollDraft(['2026-08-10 09:00', '2026-08-11 14:30']);
    assert.equal(perDay.timeMode, 'per-day');
    assert.deepEqual(perDay.perDayTimes, {
        '2026-08-10': '09:00',
        '2026-08-11': '14:30',
    });
});

test('meeting scheduling polls build distinct times for each selected day', () => {
    const draft: SchedulingPollDraft = {
        selectedDates: ['2026-08-10', '2026-08-11'],
        timeMode: 'per-day',
        globalTimes: '',
        perDayTimes: {
            '2026-08-10': '09:00, 10:30',
            '2026-08-11': '14:15',
        },
    };

    assert.deepEqual(buildSchedulingPollOptions(draft, { requireTimes: true }), {
        options: ['2026-08-10 09:00', '2026-08-10 10:30', '2026-08-11 14:15'],
        invalidTimeTokens: {},
        missingTimeDates: [],
    });
});

test('paint selection adds and erases dates without retaining stale per-day times', () => {
    const initial: SchedulingPollDraft = {
        selectedDates: ['2026-08-10'],
        timeMode: 'per-day',
        globalTimes: '',
        perDayTimes: { '2026-08-10': '09:00' },
    };
    const added = setSchedulingDateSelected(initial, '2026-08-11', true);
    assert.deepEqual(added.selectedDates, ['2026-08-10', '2026-08-11']);

    const erased = setSchedulingDateSelected(added, '2026-08-10', false);
    assert.deepEqual(erased.selectedDates, ['2026-08-11']);
    assert.equal(erased.perDayTimes['2026-08-10'], undefined);
});
