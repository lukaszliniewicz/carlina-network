// "Edit Course" on a card or a list row is a link to the course plan. The calendar's own Edit
// button is the only control that opens the event form, so the link must keep its navigation.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import { guestEvent, renderView } from './helpers/calendar-views.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

const coursePlan = 'https://calendar.test/network/courses/5/manage/plan';
const courseEvent = guestEvent( {
	id: '21',
	title: 'Course session',
	source_edit_url: coursePlan,
	can_edit: false,
} );

globalThis.fetch = async () =>
	new Response( JSON.stringify( [ courseEvent ] ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1',
	rest_nonce: 'nonce',
};
document.body.innerHTML =
	'<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>';

const click = ( element ) => {
	const event = new dom.window.MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
		button: 0,
	} );
	element.dispatchEvent( event );
	return event;
};

const waitFor = async ( predicate ) => {
	for ( let attempt = 0; attempt < 100 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.ok( predicate(), 'the course link rendered' );
};

await import( '../src/js/main.js' );
await waitFor( () => document.querySelector( 'a.iarf-cal-edit-btn' ) );

test( 'Edit Course on a card follows the link to the course plan', () => {
	const link = document.querySelector( 'a.iarf-cal-edit-btn' );
	assert.equal( link.getAttribute( 'href' ), coursePlan );
	assert.equal(
		click( link ).defaultPrevented,
		false,
		'the navigation is not taken over by the event form'
	);
} );

test( 'Edit Course in the list follows the link to the course plan', async () => {
	await renderView( 'list', [ courseEvent ] );
	const link = document.querySelector( 'a.iarf-cal-edit-btn' );
	assert.ok( link, 'the list row rendered its course link' );
	assert.equal( link.getAttribute( 'href' ), coursePlan );
	assert.equal(
		click( link ).defaultPrevented,
		false,
		'the list link keeps its normal navigation'
	);
} );
