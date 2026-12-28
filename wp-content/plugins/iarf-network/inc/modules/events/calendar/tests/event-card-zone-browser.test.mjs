// The calendar's page names its time zone once, in the banner. A card in the calendar shows the
// time alone; the carousel has no banner, so its card keeps a short zone, in one set of brackets.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import { guestEvent, renderCarouselInto, renderView } from './helpers/calendar-views.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

const state = ( await import( '../src/js/modules/state.js' ) ).default;
state.displayTimezone = 'browser_detected';
state.detectedTimezone = 'Europe/Warsaw';

const eventInUtc = guestEvent( {
	id: '31',
	title: 'Evening worship',
	start_date: '2027-01-05 16:00:00',
	end_date: '2027-01-05 17:00:00',
	event_timezone: 'UTC',
} );

const timeText = ( container ) =>
	container.querySelector( '.iarf-cal-meta-item.time' )?.textContent.trim();

test( 'a card in the calendar shows the time without repeating the zone the banner names', async () => {
	const container = await renderView( 'cards', [ eventInUtc ] );
	const text = timeText( container );
	assert.ok( text, 'the card shows a time' );
	assert.match( text, /^5:00/ );
	assert.doesNotMatch( text, /[()]/, 'the zone is not repeated on the card' );
	assert.doesNotMatch( container.textContent, /Europe\/Warsaw/ );
} );

test( 'a carousel card, which has no banner, keeps a short zone in one set of brackets', async () => {
	const container = await renderCarouselInto( [ eventInUtc ] );
	const text = timeText( container );
	assert.ok( text, 'the carousel card shows a time' );
	assert.match( text, /^5:00 PM \([^()]+\)$/, `a zone in one set of brackets, got "${ text }"` );
	assert.doesNotMatch( text, /Detected|Europe\/Warsaw/, 'the zone is short, not the identifier' );
	assert.equal( document.querySelectorAll( '.iarf-cal-meta-item.time' ).length, 1 );
} );

test( 'a zone is named by its place and its offset on the day, not by its identifier', async () => {
	const { formatDateTimeInTimezone, formatTimezoneName } = await import( '../src/js/modules/timezone.js' );
	const winter = new Date( '2027-01-05T16:00:00Z' );
	const summer = new Date( '2027-07-05T16:00:00Z' );
	state.timezones = [ 'UTC', 'Europe/Warsaw', 'America/New_York' ];
	assert.equal( formatTimezoneName( 'Europe/Warsaw', winter ), 'Warsaw, UTC+1' );
	assert.equal( formatTimezoneName( 'Europe/Warsaw', summer ), 'Warsaw, UTC+2' );
	assert.equal( formatTimezoneName( 'America/New_York', winter ), 'New York, UTC-5' );
	assert.equal( formatTimezoneName( 'browser_detected', winter ), 'Warsaw, UTC+1 (Detected)' );
	assert.equal( formatTimezoneName( 'UTC', winter ), 'UTC' );
	assert.equal(
		formatDateTimeInTimezone( '2027-01-05 16:00:00', 'browser_detected', 'UTC' ).timezone,
		'Warsaw, UTC+1',
		'beside a time the zone is only named'
	);
	const shown = formatDateTimeInTimezone( '2027-07-05 16:00:00', 'Europe/Warsaw', 'event_local' );
	assert.equal( shown.timezone, 'Warsaw, UTC+2', 'the offset is that of the event, not of today' );
} );
