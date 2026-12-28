// A visitor who is not signed in cannot set reminders or subscribe. Where a member sees a reminder
// button, the visitor sees "Sign in to get reminders" as a link back to this page instead, and no
// reminder control asks for an email address.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';
import {
	guestEvent,
	renderCarouselInto,
	renderView,
} from './helpers/calendar-views.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

const loginUrl = 'https://calendar.test/wp-login.php';
const calendarData = ( isLoggedIn ) => ( {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
	is_logged_in: isLoggedIn,
	login_url: loginUrl,
} );
const signInTarget = ( link ) => new URL( link.getAttribute( 'href' ) );

globalThis.fetch = async () =>
	new Response( JSON.stringify( [] ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );

const event = guestEvent( { id: '11', title: 'Evening prayer' } );

// The page as a visitor gets it: the calendar and the widget row with its two buttons.
document.body.innerHTML = `
	<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>
	<div class="iarf-cal-widget-row">
		<button type="button" class="iarf-cal-action-btn" id="iarf-cal-subscribe-btn-widget">Subscribe</button>
		<button type="button" class="iarf-cal-action-btn" id="iarf-cal-reminders-btn-widget">Reminders</button>
	</div>`;
window.iarf_cal_data = calendarData( false );
await import( '../src/js/main.js' );

test( 'one sign-in link that comes back to this page takes the place of the reminder and subscribe buttons', () => {
	assert.equal( document.querySelector( '#iarf-cal-reminders-btn-widget' ), null );
	assert.equal( document.querySelector( '#iarf-cal-subscribe-btn-widget' ), null );

	const links = document.querySelectorAll(
		'.iarf-cal-widget-row a.iarf-cal-signin-reminders'
	);
	assert.equal( links.length, 1, 'the same link does not stand twice in a row' );
	for ( const link of links ) {
		const target = signInTarget( link );
		assert.match( link.textContent, /Sign in to get reminders/ );
		assert.equal( target.origin + target.pathname, loginUrl );
		assert.equal( target.searchParams.get( 'redirect_to' ), window.location.href );
		assert.ok(
			link.classList.contains( 'iarf-cal-action-btn' ),
			'the link keeps the button styling'
		);
	}
} );

test( 'the sign-in link is left to the browser, not taken by the calendar', () => {
	const link = document.querySelector(
		'.iarf-cal-widget-row a.iarf-cal-signin-reminders'
	);
	const click = new dom.window.MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
	} );
	link.dispatchEvent( click );

	assert.equal( click.defaultPrevented, false );
} );

test( 'a card for a visitor who is not signed in links to sign-in, not to a reminder form', async () => {
	window.iarf_cal_data = calendarData( false );
	const container = await renderView( 'cards', [ event ] );

	assert.equal( container.querySelector( 'button.iarf-cal-notification-btn' ), null );
	assert.equal( container.querySelector( 'input[type="email"]' ), null );
	const link = container.querySelector( 'a.iarf-cal-signin-reminders' );
	assert.ok( link, 'the card has the sign-in link' );
	// It has the short words of the member's button, so the row of buttons keeps its shape.
	assert.equal( link.textContent.trim(), 'Notify' );
	assert.equal( link.title, 'Sign in to get reminders' );
	assert.equal( signInTarget( link ).searchParams.get( 'redirect_to' ), window.location.href );
} );

test( 'a row in the list view links to sign-in in the same way', async () => {
	window.iarf_cal_data = calendarData( false );
	const container = await renderView( 'list', [ event ] );

	assert.equal( container.querySelector( 'button.iarf-cal-notification-btn' ), null );
	const link = container.querySelector( 'a.iarf-cal-signin-reminders' );
	assert.ok( link );
	// The buttons of a row are icons of 32 pixels, so words would run over their neighbours.
	assert.equal( link.textContent.trim(), '' );
	assert.equal( link.getAttribute( 'aria-label' ), 'Sign in to get reminders' );
	assert.equal( link.title, 'Sign in to get reminders' );
} );

test( 'the carousel shows the same sign-in link to a visitor who is not signed in', async () => {
	const container = await renderCarouselInto( [ event ], calendarData( false ) );

	assert.equal( container.querySelector( 'button.iarf-cal-notification-btn' ), null );
	assert.ok(
		container.querySelector( 'a.iarf-cal-signin-reminders' ),
		'the carousel card links to sign-in'
	);
} );

test( 'a card for a signed-in member keeps the reminder button', async () => {
	window.iarf_cal_data = calendarData( true );
	const container = await renderView( 'cards', [ event ] );

	assert.ok( container.querySelector( 'button.iarf-cal-notification-btn' ) );
	assert.equal( container.querySelector( 'a.iarf-cal-signin-reminders' ), null );
} );
