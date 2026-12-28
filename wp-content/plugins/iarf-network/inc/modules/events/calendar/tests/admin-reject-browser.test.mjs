// Rejecting a member's proposed event in wp-admin asks for an optional reason, sends it with the
// request, and moves the event to Trash, so the proposer can read the reason and resubmit.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

window.iarf_cal_admin_data = {
	rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en_GB',
};

const requests = [];
globalThis.fetch = async ( input, options = {} ) => {
	requests.push( {
		method: options.method ?? 'GET',
		url: new URL( String( input ) ),
	} );
	return new Response( JSON.stringify( { deleted: true, previous: {} } ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
};

// The answers a staff member gives to the two questions the screen asks.
let reasonAnswer = '';
globalThis.confirm = () => true;
globalThis.prompt = () => reasonAnswer;
window.confirm = globalThis.confirm;
window.prompt = globalThis.prompt;

function pendingRow() {
	document.querySelector( '.wrap' ).innerHTML = `
		<table><tbody><tr>
			<td><button class="button button-icon reject-event" data-event-id="7" title="Reject">Reject</button></td>
		</tr></tbody></table>`;
	return document.querySelector( '.reject-event' );
}

document.body.innerHTML = '<div class="wrap"></div>';
pendingRow();
await import( '../src/admin.js' );

const waitFor = async ( predicate ) => {
	for ( let attempt = 0; attempt < 200 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
};
const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 50 ) );

test( 'rejecting sends the staff reason and moves the event to Trash', async () => {
	reasonAnswer = 'Please add the venue and a contact.';
	pendingRow().click();
	await waitFor( () => requests.length === 1 );

	assert.equal( requests.length, 1 );
	assert.equal( requests[ 0 ].method, 'DELETE' );
	assert.match( requests[ 0 ].url.pathname, /\/events\/7$/ );
	assert.equal( requests[ 0 ].url.searchParams.get( 'force' ), 'false', 'the event is not hard-deleted' );
	assert.equal(
		requests[ 0 ].url.searchParams.get( 'reason' ),
		'Please add the venue and a contact.'
	);
} );

test( 'rejecting with no reason still moves the event to Trash', async () => {
	requests.length = 0;
	reasonAnswer = '';
	pendingRow().click();
	await waitFor( () => requests.length === 1 );

	assert.equal( requests[ 0 ].url.searchParams.get( 'force' ), 'false' );
	assert.equal( requests[ 0 ].url.searchParams.has( 'reason' ), false );
} );

test( 'cancelling the reject question changes nothing', async () => {
	requests.length = 0;
	globalThis.prompt = () => null;
	window.prompt = globalThis.prompt;
	pendingRow().click();
	await settle();

	assert.equal( requests.length, 0 );
} );
