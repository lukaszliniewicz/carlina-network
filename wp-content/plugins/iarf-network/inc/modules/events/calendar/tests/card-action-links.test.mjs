// Clicking a Register / Go to Course link on an event card must follow the link, while clicking
// the image around it still opens the event details.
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

const registrationEvent = guestEvent( {
	requires_registration: '1',
	registration_link: 'https://example.test/register/',
} );

const courseEvent = guestEvent( {
	requires_registration: '1',
	registration_link: 'https://example.test/register/',
	is_enrolled: true,
	course_link: 'https://example.test/course/',
} );

const click = ( element, init = {} ) => {
	const event = new dom.window.MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
		button: 0,
		...init,
	} );
	element.dispatchEvent( event );
	return event;
};

const waitFor = async ( predicate ) => {
	for ( let attempt = 0; attempt < 100 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.ok( predicate(), 'the card rendered' );
};

test( 'the calendar card view lets Register and Go to Course links open', async () => {
	window.iarf_cal_data = {
		rest_url: 'https://calendar.test/wp-json/iarf/v1',
		rest_nonce: 'nonce',
	};
	globalThis.fetch = async () =>
		new Response( JSON.stringify( [ registrationEvent, courseEvent ] ), {
			status: 200,
			headers: { 'content-type': 'application/json' },
		} );
	document.body.innerHTML =
		'<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>';
	await import( '../src/js/main.js' );
	await waitFor( () => document.querySelector( 'a.iarf-cal-zoom-btn' ) );

	for ( const expected of [
		{ label: 'Register', href: 'https://example.test/register/' },
		{ label: 'Go to Course', href: 'https://example.test/course/' },
	] ) {
		const link = Array.from(
			document.querySelectorAll( 'a.iarf-cal-zoom-btn' )
		).find( ( item ) => item.textContent.includes( expected.label ) );
		assert.ok( link, `${ expected.label } link is rendered` );
		assert.equal( link.getAttribute( 'href' ), expected.href );
		assert.equal(
			click( link ).defaultPrevented,
			false,
			`${ expected.label } keeps its normal link behaviour`,
		);
		assert.equal(
			click( link, { ctrlKey: true } ).defaultPrevented,
			false,
			'a modified click on the link is not intercepted',
		);
	}

	const image = document.querySelector( '.iarf-cal-clickable-image' );
	assert.ok( image, 'the clickable card image is rendered' );
	assert.equal(
		click( image ).defaultPrevented,
		true,
		'clicking the image still opens the event details',
	);
} );

test( 'the home page carousel lets Register and Go to Course links open', async () => {
	window.iarf_cal_data = {
		rest_url: 'https://calendar.test/wp-json/iarf/v1',
		rest_nonce: 'nonce',
	};
	globalThis.fetch = async () =>
		new Response( JSON.stringify( [ registrationEvent, courseEvent ] ), {
			status: 200,
			headers: { 'content-type': 'application/json' },
		} );
	document.body.innerHTML =
		'<div class="iarf-cal-container" data-iarf-cal-embed="carousel"><div class="iarf-cal-content"></div></div>';
	const container = document.querySelector( '.iarf-cal-container' );
	await import( '../src/carousel.js' );
	await waitFor( () => container.querySelector( 'a.iarf-cal-zoom-btn' ) );
	// Keep the main calendar's document-level listener out of this isolated carousel test.
	container.addEventListener( 'click', ( event ) => event.stopPropagation() );

	for ( const expected of [
		{ label: 'Register', href: 'https://example.test/register/' },
		{ label: 'Go to Course', href: 'https://example.test/course/' },
	] ) {
		const link = Array.from(
			container.querySelectorAll( 'a.iarf-cal-zoom-btn' )
		).find( ( item ) => item.textContent.includes( expected.label ) );
		assert.ok( link, `${ expected.label } link is rendered in the carousel` );
		assert.equal( link.getAttribute( 'href' ), expected.href );
		assert.equal(
			click( link ).defaultPrevented,
			false,
			`${ expected.label } keeps its normal link behaviour in the carousel`,
		);
		assert.equal(
			click( link, { metaKey: true } ).defaultPrevented,
			false,
			'a modified click on the carousel link is not intercepted',
		);
	}

	const image = container.querySelector( '.iarf-cal-clickable-image' );
	assert.ok( image, 'the clickable carousel image is rendered' );
	assert.equal(
		click( image ).defaultPrevented,
		true,
		'clicking the carousel image still opens the event page',
	);
} );
