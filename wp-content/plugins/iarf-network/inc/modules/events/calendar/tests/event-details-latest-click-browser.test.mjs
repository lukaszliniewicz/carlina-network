// The details dialog shows the event clicked last. A dialog the visitor closed while its details were
// loading stays closed when the details arrive.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import { guestEvent } from './helpers/calendar-views.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
};
document.body.innerHTML =
	'<div id="iarf-cal-event-modal" class="iarf-cal-modal" style="display: none;"><div class="iarf-cal-modal-body"></div></div>';
const modal = document.querySelector( '#iarf-cal-event-modal' );

const details = await import( '../src/js/modules/event-details.js' );
const ui = await import( '../src/js/modules/ui.js' );

// Each event request waits until the test answers it, so the test decides the order.
const waiting = new Map();
globalThis.fetch = ( input ) => {
	const id = new URL( String( input ) ).pathname.split( '/' ).at( -1 );
	return new Promise( ( resolve ) => {
		waiting.set( id, () =>
			resolve(
				new Response(
					JSON.stringify( guestEvent( { id, title: `Event ${ id }` } ) ),
					{ status: 200, headers: { 'content-type': 'application/json' } }
				)
			)
		);
	} );
};

const waitFor = async ( predicate ) => {
	for ( let attempt = 0; attempt < 200 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.ok( predicate(), 'the request was sent' );
};
const answer = ( id ) => {
	waiting.get( id )();
	waiting.delete( id );
};
const shownEventId = () =>
	modal.querySelector( '.iarf-cal-event-details' )?.dataset.eventId;

test( 'a dialog closed while its event loads does not open again', async () => {
	const shown = details.show( '1' );
	await waitFor( () => waiting.has( '1' ) );
	ui.closeModal( modal );

	answer( '1' );
	await shown;

	assert.equal( modal.style.display, 'none' );
	assert.equal( shownEventId(), undefined );
} );

test( 'of two clicks the later event is shown, even when the earlier one answers last', async () => {
	const earlier = details.show( '2' );
	await waitFor( () => waiting.has( '2' ) );
	const later = details.show( '3' );
	await waitFor( () => waiting.has( '3' ) );

	answer( '3' );
	await later;
	assert.equal( shownEventId(), '3' );

	answer( '2' );
	await earlier;
	assert.equal( shownEventId(), '3', 'the earlier click does not replace the later one' );
} );
