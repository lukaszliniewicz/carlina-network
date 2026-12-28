// The template list of the Add Event window. It is asked for once, when the window first opens. A search
// goes to the server 300 ms after the last keystroke. While a list loads the select says Loading…; a failed
// list says so and offers Try again; an answer to an older search never replaces a newer one. The rest of the
// form stays usable throughout.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import { eventFormPage } from './helpers/event-form-page.mjs';

const { document } = dom.window;

globalThis.FormData = dom.window.FormData;
globalThis.Event = dom.window.Event;
globalThis.CustomEvent = dom.window.CustomEvent;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.virtualConsole.removeAllListeners( 'jsdomError' );
dom.virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

dom.window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
	organiser_types: [ { slug: 'member', name: 'Member' } ],
};
document.body.innerHTML = eventFormPage();

const state = ( await import( '../src/js/modules/state.js' ) ).default;
state.allCategories = [ { id: 3, category_name: 'Retreats' } ];
state.detectedTimezone = 'Europe/Warsaw';

const templateEvents = [
	{ id: 12, title: 'Evening prayer', when: 'Feb 2027' },
	{ id: 30, title: 'Spring conference', when: 'Mar 2027' },
];

const json = ( body, status = 200 ) =>
	new Response( JSON.stringify( body ), {
		status,
		headers: { 'content-type': 'application/json' },
	} );

// What the list request answers. A test can make the next requests fail, or hand over its own answer.
const templateRequests = [];
const unexpectedRequests = [];
let failuresLeft = 0;
let answerTemplates = null;

globalThis.fetch = async ( input, options = {} ) => {
	const url = new URL( String( input ) );
	if ( ( options.method ?? 'GET' ) !== 'GET' || ! url.pathname.endsWith( '/events/templates' ) ) {
		unexpectedRequests.push( url.pathname );
		return json( { message: 'Not expected here' }, 404 );
	}
	const search = url.searchParams.get( 'search' ) ?? '';
	templateRequests.push( search );
	if ( failuresLeft > 0 ) {
		failuresLeft -= 1;
		return json( { message: 'Unavailable' }, 500 );
	}
	if ( answerTemplates ) {
		const answer = await answerTemplates( search );
		if ( answer ) {
			return answer;
		}
	}
	return json( {
		items: templateEvents.filter( ( event ) =>
			event.title.toLowerCase().includes( search.toLowerCase() )
		),
	} );
};

const eventForm = await import( '../src/js/modules/event-form.js' );
eventForm.init();

const wait = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );
const deferred = () => {
	let resolve;
	const promise = new Promise( ( done ) => {
		resolve = done;
	} );
	return { promise, resolve };
};

const select = () => document.querySelector( '#iarf-cal-template-select' );
const search = () => document.querySelector( '#iarf-cal-template-search' );
const statusBox = () => document.querySelector( '#iarf-cal-template-status' );
const statusText = () => document.querySelector( '#iarf-cal-template-status-text' );
const retryButton = () => document.querySelector( '#iarf-cal-template-retry' );
const optionTexts = () => [ ...select().options ].map( ( option ) => option.textContent );

// Types the text as a person would: the field takes the value and fires its input event.
const typeSearch = ( text ) => {
	search().value = text;
	search().dispatchEvent( new dom.window.Event( 'input', { bubbles: true } ) );
};

test( 'the list is asked for once, when the window first opens', async () => {
	await eventForm.open( 0 );
	await wait( 50 );
	await eventForm.open( 0 );
	await wait( 50 );
	assert.deepEqual( templateRequests, [ '' ], 'one list request, for the first open only' );
	assert.deepEqual( optionTexts(), [
		'Select an event...',
		'Evening prayer (Feb 2027)',
		'Spring conference (Mar 2027)',
	] );
	assert.equal( select().disabled, false, 'the list can be picked from once it has loaded' );
} );

test( 'while a search loads, the select says Loading… and cannot be picked', async () => {
	const answer = deferred();
	answerTemplates = () => answer.promise;
	typeSearch( 'spring' );
	await wait( 350 );
	assert.equal( select().options[ 0 ].textContent, 'Loading…' );
	assert.equal( select().disabled, true );
	answer.resolve( json( { items: [ templateEvents[ 1 ] ] } ) );
	await wait( 50 );
	assert.deepEqual( optionTexts(), [ 'Select an event...', 'Spring conference (Mar 2027)' ] );
	assert.equal( select().disabled, false );
	answerTemplates = null;
} );

test( 'typing searches the server once, 300 ms after the last keystroke', async () => {
	templateRequests.length = 0;
	typeSearch( 'w' );
	await wait( 100 );
	typeSearch( 'we' );
	await wait( 100 );
	typeSearch( 'week' );
	await wait( 150 );
	assert.deepEqual( templateRequests, [], 'nothing is sent while the person is still typing' );
	await wait( 250 );
	assert.deepEqual( templateRequests, [ 'week' ], 'one search, with the text as it stands' );
	await wait( 50 );
	typeSearch( '' );
	await wait( 350 );
	assert.deepEqual( templateRequests, [ 'week', '' ], 'clearing the field shows the first list again' );
} );

test( 'a search with no match says so', async () => {
	typeSearch( 'zzz' );
	await wait( 350 );
	assert.equal( statusText().textContent, 'No events to show.' );
	assert.equal( statusBox().hidden, false );
	assert.equal( retryButton().hidden, true );
	typeSearch( '' );
	await wait( 350 );
	assert.equal( statusBox().hidden, true );
} );

test( 'a failed list says so, Try again asks again, and the rest of the form stays usable', async () => {
	templateRequests.length = 0;
	failuresLeft = 1;
	typeSearch( 'prayer' );
	await wait( 350 );
	assert.equal( statusText().textContent, 'The events could not be loaded.' );
	assert.equal( statusBox().hidden, false );
	assert.equal( retryButton().hidden, false );
	assert.equal( select().disabled, true );

	const title = document.querySelector( '#iarf-cal-title' );
	title.value = 'Still typing';
	assert.equal( title.value, 'Still typing' );
	assert.equal( document.querySelector( '#iarf-cal-load-template-btn' ).disabled, false );

	retryButton().click();
	await wait( 50 );
	assert.deepEqual( templateRequests, [ 'prayer', 'prayer' ], 'Try again asks for the same search' );
	assert.deepEqual( optionTexts(), [ 'Select an event...', 'Evening prayer (Feb 2027)' ] );
	assert.equal( statusBox().hidden, true );
	assert.equal( retryButton().hidden, true );
	typeSearch( '' );
	await wait( 350 );
} );

test( 'an answer to an older search does not replace the list of a newer one', async () => {
	const slow = deferred();
	answerTemplates = ( query ) => ( query === 'e' ? slow.promise : undefined );
	typeSearch( 'e' );
	await wait( 350 );
	typeSearch( 'ev' );
	await wait( 350 );
	assert.deepEqual( optionTexts(), [ 'Select an event...', 'Evening prayer (Feb 2027)' ] );
	slow.resolve( json( { items: [ templateEvents[ 1 ] ] } ) );
	await wait( 50 );
	assert.deepEqual(
		optionTexts(),
		[ 'Select an event...', 'Evening prayer (Feb 2027)' ],
		'the late answer for the older search is ignored'
	);
	answerTemplates = null;
} );

test( 'the form makes no other request while the list is used', async () => {
	assert.deepEqual( unexpectedRequests, [] );
} );
