import assert from 'node:assert/strict';
import test from 'node:test';
import { fullCalendarLocaleOptions } from '../src/shared/calendar/fullCalendarLocale.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';

installWpI18nStub();

type Hint = (text: string, unit: string) => string;
type CountText = (count: number) => string;

test('FullCalendar gets the display locale, week start and whole-string hints', () => {
    const navigatorDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    Object.defineProperty(globalThis, 'navigator', {
        value: { language: 'en-US', languages: ['en-US'] },
        configurable: true,
    });
    try {
        const options = fullCalendarLocaleOptions();
        assert.equal(options.locale, 'en-US');
        assert.equal(options.firstDay, 0);
        assert.equal(options.todayText, 'Today');
        assert.equal((options.prevHint as Hint)('month', 'month'), 'Previous month');
        assert.equal((options.nextHint as Hint)('week', 'week'), 'Next week');
        assert.equal((options.todayHint as Hint)('week', 'week'), 'This week');
        assert.equal((options.prevHint as Hint)('decade', 'decade'), 'Previous month');
        assert.equal((options.viewHint as Hint)('List', 'listMonth'), 'List view');
        assert.equal((options.viewHint as Hint)('Agenda', 'custom'), 'Agenda');
        assert.equal((options.moreLinkText as CountText)(1), '+1 more');
        assert.equal((options.moreLinkHint as CountText)(1), 'Show 1 more event');
        assert.equal((options.moreLinkHint as CountText)(3), 'Show 3 more events');
    } finally {
        if (navigatorDescriptor)
            Object.defineProperty(globalThis, 'navigator', navigatorDescriptor);
    }
});

test('FullCalendar lays out in the page text direction, left to right when no page is present', () => {
    assert.equal(fullCalendarLocaleOptions().direction, 'ltr');
});
