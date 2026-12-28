// The event form's five steps are tabs: each is a button with the tab role, its panel is labelled by it,
// the arrow, Home and End keys move between steps with focus, and the form window asks before it loses changes.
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
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );
// jsdom has no layout: an element counts as shown unless it or an ancestor is hidden by display.
dom.window.Element.prototype.getClientRects = function getClientRects() {
	return this.closest( '[style*="display: none"]' ) ? [] : [ {} ];
};

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
	organiser_types: [ { slug: 'member', name: 'Member' } ],
};
globalThis.fetch = async () =>
	new Response( JSON.stringify( [] ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );

const state = ( await import( '../src/js/modules/state.js' ) ).default;
state.allCategories = [ { id: 3, category_name: 'Retreats' } ];
state.detectedTimezone = 'Europe/Warsaw';

document.body.innerHTML = eventFormPage();
const eventForm = await import( '../src/js/modules/event-form.js' );
eventForm.init();

const tabs = () =>
	Array.from( document.querySelectorAll( '.iarf-cal-form-nav [role="tab"]' ) );
const keydown = ( target, key ) =>
	target.dispatchEvent(
		new dom.window.KeyboardEvent( 'keydown', {
			key,
			bubbles: true,
			cancelable: true,
		} )
	);

test( 'the five steps are tab buttons, and each names the panel it shows', () => {
	assert.ok( document.querySelector( '.iarf-cal-form-nav [role="tablist"]' ) );
	const all = tabs();
	assert.equal( all.length, 5 );
	for ( const tab of all ) {
		assert.equal( tab.tagName, 'BUTTON' );
		const panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
		assert.equal( panel.getAttribute( 'role' ), 'tabpanel' );
		assert.equal( panel.getAttribute( 'aria-labelledby' ), tab.id );
	}
	assert.equal( all[ 0 ].getAttribute( 'aria-selected' ), 'true' );
	assert.equal( all[ 0 ].tabIndex, 0 );
	assert.equal( all[ 1 ].tabIndex, -1 );
} );

test( 'a click selects a step and shows its panel', () => {
	const all = tabs();

	all[ 2 ].click();

	assert.equal( all[ 2 ].getAttribute( 'aria-selected' ), 'true' );
	assert.equal( all[ 0 ].getAttribute( 'aria-selected' ), 'false' );
	assert.ok( document.getElementById( 'tab-location' ).classList.contains( 'active' ) );
	assert.equal( document.getElementById( 'tab-general' ).classList.contains( 'active' ), false );
	assert.equal( all[ 2 ].parentElement.classList.contains( 'active' ), true );
} );

test( 'the arrow, Home and End keys move between steps, and focus follows them', () => {
	const all = tabs();
	all[ 0 ].click();
	all[ 0 ].focus();

	keydown( all[ 0 ], 'ArrowRight' );
	assert.equal( document.activeElement, all[ 1 ] );
	assert.equal( all[ 1 ].getAttribute( 'aria-selected' ), 'true' );

	keydown( all[ 1 ], 'ArrowDown' );
	assert.equal( document.activeElement, all[ 2 ] );

	keydown( all[ 2 ], 'End' );
	assert.equal( document.activeElement, all[ 4 ] );

	keydown( all[ 4 ], 'ArrowRight' );
	assert.equal( document.activeElement, all[ 0 ], 'the last step wraps to the first' );

	keydown( all[ 0 ], 'ArrowUp' );
	assert.equal( document.activeElement, all[ 4 ], 'the first step wraps to the last' );

	keydown( all[ 4 ], 'Home' );
	assert.equal( document.activeElement, all[ 0 ] );
	assert.equal( all[ 0 ].getAttribute( 'aria-selected' ), 'true' );
} );

test( 'saving with a required field empty opens its step and marks it', () => {
	const all = tabs();
	all[ 3 ].click();

	document
		.getElementById( 'iarf-cal-event-form' )
		.dispatchEvent( new dom.window.Event( 'submit', { bubbles: true, cancelable: true } ) );

	const general = all[ 0 ];
	assert.equal( general.getAttribute( 'aria-selected' ), 'true' );
	assert.ok( general.parentElement.classList.contains( 'has-error' ) );
	assert.equal( general.querySelector( '.iarf-cal-tab-error-text' ).hidden, false, 'the step says it needs attention' );
} );

test( 'the form window is a named dialog, and Escape asks before it loses typed text', async () => {
	const questions = [];
	window.confirm = ( message ) => {
		questions.push( message );
		return false;
	};
	eventForm.open();
	const modal = document.getElementById( 'iarf-cal-form-modal' );
	assert.equal( tabs()[ 0 ].querySelector( '.iarf-cal-tab-error-text' ).hidden, true, 'a fresh form has no step that needs attention' );
	assert.equal( modal.getAttribute( 'role' ), 'dialog' );
	assert.equal( modal.getAttribute( 'aria-modal' ), 'true' );
	assert.ok(
		modal.getAttribute( 'aria-labelledby' ) || modal.getAttribute( 'aria-label' ),
		'the window has a name'
	);

	// The organiser names are restored shortly after the form opens, so typing waits for that.
	await new Promise( ( resolve ) => setTimeout( resolve, 200 ) );
	document.getElementById( 'iarf-cal-title' ).value = 'Evening prayer';

	keydown( modal, 'Escape' );

	assert.equal( questions.length, 1 );
	assert.equal( modal.style.display, 'flex' );
	assert.equal( document.getElementById( 'iarf-cal-title' ).value, 'Evening prayer' );
	window.confirm = () => true;
	keydown( modal, 'Escape' );
	assert.equal( modal.style.display, 'none' );
} );
