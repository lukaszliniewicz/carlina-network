import test from 'node:test';
import assert from 'node:assert/strict';
import './helpers/browser-modules.mjs';

// A time in a zone that is half an hour off UTC keeps its minutes. 15:00 UTC is 20:30 in New Delhi, which the
// Global Time Helper once showed as 8:00 PM.
const timezone = await import('../src/js/modules/timezone.js');

test('a time in a half-hour zone keeps its minutes', () => {
	const shown = timezone.formatDateTimeInTimezone('2027-03-10 15:00:00', 'event_local', 'Asia/Kolkata', {});
	assert.match(shown.time, /8:30/, `the time in New Delhi is shown with its minutes, got "${shown.time}"`);
});

test('a time on the hour in the same zone is not moved by the minutes', () => {
	const shown = timezone.formatDateTimeInTimezone('2027-03-10 14:00:00', 'event_local', 'Asia/Kolkata', {});
	assert.match(shown.time, /7:30/, `14:00 UTC is 19:30 in New Delhi, got "${shown.time}"`);
});
