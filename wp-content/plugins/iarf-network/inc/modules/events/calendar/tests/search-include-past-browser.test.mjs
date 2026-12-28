// Ticking "Include past events" widens the search to every event, so the request must leave the
// upcoming flag out. Only "Load past events" asks the server for past events alone.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import { guestEvent } from './helpers/calendar-views.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

const eventRequests = [];
globalThis.fetch = async ( input ) => {
	const url = new URL( String( input ) );
	if ( ! url.pathname.endsWith( '/events' ) ) {
		return new Response( JSON.stringify( [] ), {
			status: 200,
			headers: { 'content-type': 'application/json' },
		} );
	}
	eventRequests.push( url );
	return new Response(
		JSON.stringify( [ guestEvent( { id: '11', title: 'Evening prayer' } ) ] ),
		{ status: 200, headers: { 'content-type': 'application/json' } }
	);
};

const waitFor = async ( predicate ) => {
	for ( let attempt = 0; attempt < 200 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.ok( predicate(), 'the expected request was sent' );
};

const lastRequest = () => eventRequests[ eventRequests.length - 1 ];

document.body.innerHTML = `
	<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>
	<div class="iarf-cal-modal" id="iarf-cal-search-modal">
		<div class="iarf-cal-modal-content">
			<form id="iarf-cal-search-form">
				<input type="text" id="iarf-cal-search-input">
				<input type="checkbox" id="iarf-cal-search-include-past" name="search_include_past" value="1">
				<button type="submit" class="iarf-cal-submit-btn" id="iarf-cal-apply-search">Search</button>
			</form>
		</div>
	</div>`;
window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
};

await import( '../src/js/main.js' );
await waitFor( () => eventRequests.length > 0 );

const searchInput = document.querySelector( '#iarf-cal-search-input' );
const includePast = document.querySelector( '#iarf-cal-search-include-past' );
const applySearch = document.querySelector( '#iarf-cal-apply-search' );

test( 'a search with past events included asks for every event, not for past events only', async () => {
	searchInput.value = 'prayer';
	includePast.checked = true;
	const before = eventRequests.length;
	applySearch.click();
	await waitFor( () => eventRequests.length > before );

	assert.equal( lastRequest().searchParams.get( 'search' ), 'prayer' );
	assert.equal(
		lastRequest().searchParams.has( 'upcoming' ),
		false,
		'the upcoming flag is left out, so past and upcoming events both match'
	);
} );

test( 'a search without past events keeps the upcoming list', async () => {
	includePast.checked = false;
	const before = eventRequests.length;
	applySearch.click();
	await waitFor( () => eventRequests.length > before );

	assert.equal( lastRequest().searchParams.get( 'upcoming' ), 'true' );
} );

test( 'Load Past Events still asks for past events alone', async () => {
	const loadPast = document.querySelector( '.iarf-cal-load-past-btn' );
	assert.ok( loadPast, 'the past-events control is rendered for the upcoming list' );
	const before = eventRequests.length;
	loadPast.click();
	await waitFor( () => eventRequests.length > before );

	assert.equal( lastRequest().searchParams.get( 'upcoming' ), 'false' );
} );
