// What the event form sends when a member saves: a new single event, one event of a series, a whole
// series and an event with several sessions. These tests record the requests as they are, so a change
// to the form has to show what it changes on the wire.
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

window.iarf_cal_data = {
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

// Saved events as the edit endpoint returns them to staff.
const savedEvents = {
	12: {
		id: 12,
		title: 'Evening prayer',
		category_id: 3,
		event_type: 'single',
		is_recurring: false,
		recurrence_id: 'rec-9',
		event_timezone: 'Europe/Warsaw',
		start_date_local: '2027-02-06 18:00:00',
		end_date_local: '2027-02-06 19:00:00',
		location_type: 'online',
		online_link: 'https://zoom.example.test/j/123456789',
		organiser_type: 'member',
		organisers: [ 'Anna' ],
		tags: [],
		sessions: [],
	},
	20: {
		id: 20,
		title: 'Weekly study',
		category_id: 3,
		event_type: 'single',
		is_recurring: true,
		recurrence_type: 'biweekly',
		recurrence_end_type: 'after_occurrences',
		recurrence_occurrences: 6,
		event_timezone: 'Europe/Warsaw',
		start_date_local: '2027-02-06 18:00:00',
		end_date_local: '2027-02-06 19:00:00',
		location_type: 'online',
		online_link: 'https://zoom.example.test/j/123456789',
		organiser_type: 'member',
		organisers: [ 'Anna' ],
		tags: [],
		sessions: [],
	},
	30: {
		id: 30,
		title: 'Spring conference',
		category_id: 3,
		event_type: 'parent',
		is_recurring: false,
		event_timezone: 'Europe/Warsaw',
		start_date_local: '2027-03-01 09:00:00',
		end_date_local: '2027-03-02 17:00:00',
		location_type: 'online',
		online_link: 'https://zoom.example.test/j/123456789',
		organiser_type: 'member',
		organisers: [ 'Anna' ],
		tags: [],
		sessions: [
			{ id: 301, title: 'Opening', start_date_local: '2027-03-01 09:00:00', end_date_local: '2027-03-01 10:30:00' },
			{ id: 302, title: 'Closing', start_date_local: '2027-03-02 16:00:00', end_date_local: '2027-03-02 17:00:00' },
		],
	},
};

const sent = [];
const json = ( body ) =>
	new Response( JSON.stringify( body ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
globalThis.fetch = async ( input, options = {} ) => {
	const url = new URL( String( input ) );
	const method = options.method ?? 'GET';
	if ( method === 'GET' && url.pathname.endsWith( '/events/templates' ) ) {
		return json( {
			items: Object.values( savedEvents ).map( ( event ) => ( {
				id: event.id,
				title: event.title,
				when: 'Mar 2027',
			} ) ),
		} );
	}
	if ( method === 'GET' ) {
		const id = url.pathname.match( /\/events\/(\d+)$/ )?.[ 1 ];
		return json( id && savedEvents[ id ] ? savedEvents[ id ] : [] );
	}
	sent.push( {
		method,
		path: url.pathname,
		body: JSON.parse( options.body ),
	} );
	return json( { id: 7 } );
};

const eventForm = await import( '../src/js/modules/event-form.js' );
eventForm.init();

const waitForRequest = async () => {
	for ( let attempt = 0; attempt < 100 && sent.length === 0; attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.equal( sent.length, 1, 'one request was sent' );
	return sent.pop();
};

const form = () => document.querySelector( '#iarf-cal-event-form' );
const submit = () =>
	form().dispatchEvent( new window.Event( 'submit', { cancelable: true, bubbles: true } ) );

// populateForm restores the organiser names after a short timer, as the form does for a member.
async function openEvent( id ) {
	await eventForm.open( id );
	await new Promise( ( resolve ) => setTimeout( resolve, 120 ) );
}

// A new event needs its required fields; the organiser type is chosen as a member would choose it.
function fillNewEvent( title ) {
	const f = form();
	f.querySelector( '#iarf-cal-title' ).value = title;
	f.querySelector( '#iarf-cal-category' ).value = '3';
	f.querySelector( '#iarf-cal-start-date' ).value = '2027-02-06T18:00';
	f.querySelector( 'input[name="location_type"][value="online"]' ).checked = true;
	f.querySelector( '#iarf-cal-online-link-input' ).value = 'https://zoom.example.test/j/123456789';
	const type = f.querySelector( '#iarf-cal-organiser-type' );
	type.value = 'member';
	type.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	f.querySelector( '#iarf-cal-organiser-input' ).value = 'Anna';
}

test( 'a new single event is one POST with no sessions and no series rule', async () => {
	await openEvent( 0 );
	fillNewEvent( 'Retreat' );
	submit();
	const request = await waitForRequest();

	assert.equal( request.method, 'POST' );
	assert.equal( request.path, '/wp-json/iarf/v1/events' );
	assert.equal( request.body.title, 'Retreat' );
	assert.equal( request.body.event_format, 'single' );
	assert.equal( request.body.is_recurring, false );
	assert.equal( request.body.has_sessions, false );
	assert.equal( Object.hasOwn( request.body, 'sessions' ), false );
	assert.equal( request.body.event_id, '' );
	assert.deepEqual( request.body.organisers, [ 'Anna' ] );
} );

const askGroup = () => form().querySelector( '#iarf-cal-ask-attendance-group' );
const chooseFormat = ( format ) => {
	const radio = form().querySelector( `input[name="event_format"][value="${ format }"]` );
	radio.checked = true;
	radio.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
};

test( 'asking who is coming is off until the organiser chooses it, and is sent when they do', async () => {
	await openEvent( 0 );
	fillNewEvent( 'Retreat' );
	assert.equal( askGroup().hidden, false );
	submit();
	assert.equal( ( await waitForRequest() ).body.ask_attendance, false );

	await openEvent( 0 );
	fillNewEvent( 'Retreat' );
	form().querySelector( '#iarf-cal-ask-attendance' ).checked = true;
	submit();
	assert.equal( ( await waitForRequest() ).body.ask_attendance, true );
} );

test( 'a series asks nobody, even when the choice was made before the event became one', async () => {
	await openEvent( 0 );
	fillNewEvent( 'Weekly prayer' );
	form().querySelector( '#iarf-cal-ask-attendance' ).checked = true;
	chooseFormat( 'recurring' );
	assert.equal( askGroup().hidden, true );
	form().querySelector( '#iarf-cal-recurrence-occurrences' ).value = '3';
	form().querySelector( '#iarf-cal-recurrence-end-date' ).value = '2027-04-01';
	submit();
	assert.equal( ( await waitForRequest() ).body.ask_attendance, false );
} );

test( 'one date of a series does not offer the choice, and a new event after it does', async () => {
	await openEvent( 12 );
	assert.equal( askGroup().hidden, true );
	await openEvent( 0 );
	assert.equal( askGroup().hidden, false );
} );

test( 'one event of a series saved as a single event keeps the series rule: no recurrence fields are sent', async () => {
	await openEvent( 12 );
	submit();
	const request = await waitForRequest();

	assert.equal( request.method, 'PUT' );
	assert.equal( request.path, '/wp-json/iarf/v1/events/12' );
	assert.equal( request.body.event_id, '12' );
	assert.equal( request.body.is_recurring, false );
	for ( const key of [ 'recurrence_type', 'recurrence_end_type', 'recurrence_end_date', 'recurrence_occurrences' ] ) {
		assert.equal( Object.hasOwn( request.body, key ), false, `${ key } is not sent` );
	}
} );

test( 'a whole series is saved with its recurrence rule and its end', async () => {
	await openEvent( 20 );
	submit();
	const request = await waitForRequest();

	assert.equal( request.method, 'PUT' );
	assert.equal( request.path, '/wp-json/iarf/v1/events/20' );
	assert.equal( request.body.event_format, 'recurring' );
	assert.equal( request.body.is_recurring, true );
	assert.equal( request.body.recurrence_type, 'biweekly' );
	assert.equal( request.body.recurrence_end_type, 'after_occurrences' );
	assert.equal( request.body.recurrence_occurrences, '6' );
} );

test( 'an event with several sessions sends each session with its id and its own dates', async () => {
	await openEvent( 30 );
	submit();
	const request = await waitForRequest();

	assert.equal( request.method, 'PUT' );
	assert.equal( request.path, '/wp-json/iarf/v1/events/30' );
	assert.equal( request.body.has_sessions, true );
	assert.equal( request.body.is_recurring, false );
	assert.deepEqual( request.body.sessions, [
		{ id: '301', title: 'Opening', start_date: '2027-03-01T09:00', end_date: '2027-03-01T10:30' },
		{ id: '302', title: 'Closing', start_date: '2027-03-02T16:00', end_date: '2027-03-02T17:00' },
	] );
} );

// The Load button and its select sit above the form element, in the template loader. The select lists the events the
// template list answers with, so the template is chosen from that list.
async function loadSpringConference() {
	await openEvent( 0 );
	const select = document.querySelector( "#iarf-cal-template-select" );
	select.value = "30";
	document.querySelector( "#iarf-cal-load-template-btn" ).click();
	await new Promise( ( resolve ) => setTimeout( resolve, 120 ) );
}

const sessionItems = () => [ ...document.querySelectorAll( ".iarf-cal-session-item" ) ];

test( "loading a template fills the form with the template event", async () => {
	await loadSpringConference();

	assert.equal( document.querySelector( "#iarf-cal-title" ).value, "Spring conference" );
	assert.deepEqual(
		sessionItems().map( ( item ) => item.querySelector( "[name=\"session_title\"]" ).value ),
		[ "Opening", "Closing" ],
		"the session titles come with the template"
	);
} );

test( "a template of a multi-session event brings no old session ids or dates", async () => {
	await loadSpringConference();

	assert.deepEqual(
		sessionItems().map( ( item ) => item.querySelector( "[name=\"session_id\"]" ).value ),
		[ "", "" ],
		"no session keeps the id of the template event"
	);
	assert.deepEqual(
		sessionItems().map( ( item ) => item.querySelector( "[name=\"session_start_date\"]" ).value ),
		[ "", "" ],
		"no session keeps the dates of the template event"
	);

	fillNewEvent( "Autumn conference" );
	for ( const [ item, start, end ] of [
		[ sessionItems()[ 0 ], "2027-09-01T09:00", "2027-09-01T10:30" ],
		[ sessionItems()[ 1 ], "2027-09-02T16:00", "2027-09-02T17:00" ],
	] ) {
		item.querySelector( "[name=\"session_start_date\"]" ).value = start;
		item.querySelector( "[name=\"session_end_date\"]" ).value = end;
	}
	submit();
	const request = await waitForRequest();

	assert.equal( request.method, "POST" );
	assert.deepEqual( request.body.sessions.map( ( session ) => session.id ), [ "", "" ] );
} );
