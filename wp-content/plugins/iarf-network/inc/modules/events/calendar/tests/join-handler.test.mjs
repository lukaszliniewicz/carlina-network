import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { dom } from './helpers/browser-modules.mjs';
import {
	LINK,
	guestEvent,
	memberEvent,
	renderCarouselInto,
	renderView,
} from './helpers/calendar-views.mjs';

const { document } = dom.window;
const read = ( relative ) =>
	fs.readFileSync( new URL( `../${ relative }`, import.meta.url ), 'utf8' );

const loadJoin = () => import( '../src/js/modules/join.js' );

function joinButton( container ) {
	const button = container.querySelector( 'button.iarf-cal-zoom-btn' );
	assert.ok(
		button,
		'no join button is rendered for a viewer who must sign in'
	);
	return button;
}

test( 'a guest is sent to sign in and is never handed the meeting link', async () => {
	const join = await loadJoin();
	const opened = [];
	let signedIn = 0;
	const button = document.createElement( 'button' );
	button.className = 'iarf-cal-zoom-btn';
	button.dataset.onlineLink = '';
	button.dataset.requiresSignIn = 'true';

	join.runJoin( button, {
		open: ( url ) => opened.push( url ),
		signIn: () => {
			signedIn += 1;
		},
	} );

	assert.deepEqual( opened, [] );
	assert.equal( signedIn, 1 );
} );

test( 'a viewer who may join is given the link, and an event that needs no sign-in gives it too', async () => {
	const join = await loadJoin();
	const opened = [];
	const button = document.createElement( 'button' );
	button.dataset.onlineLink = LINK;
	button.dataset.requiresSignIn = 'false';

	join.runJoin( button, {
		open: ( url ) => opened.push( url ),
		signIn: () => {
			throw new Error( 'a viewer who may join was sent to sign in' );
		},
	} );

	assert.deepEqual( opened, [ LINK ] );
} );

test( 'a button with no link and no sign-in requirement does nothing', async () => {
	const join = await loadJoin();
	const button = document.createElement( 'button' );
	button.dataset.onlineLink = '';
	button.dataset.requiresSignIn = 'false';

	assert.deepEqual( join.joinAction( button.dataset ), { type: 'none' } );
} );

test( 'the card view gives a guest a join button that asks for sign-in, with no link in it', async () => {
	const container = await renderView( 'cards', [ guestEvent() ] );
	const button = joinButton( container );

	assert.equal( button.dataset.onlineLink, '' );
	assert.equal( button.dataset.requiresSignIn, 'true' );
	assert.equal( container.innerHTML.includes( 'zoom.example.test' ), false );
} );

test( 'the card view gives an approved member the link, as before', async () => {
	const container = await renderView( 'cards', [ memberEvent() ] );
	const button = joinButton( container );

	assert.equal( button.dataset.onlineLink, LINK );
	assert.equal( button.dataset.requiresSignIn, 'false' );
} );

test( 'the list view gives a guest a join button that asks for sign-in, with no link in it', async () => {
	const container = await renderView( 'list', [ guestEvent() ] );
	const button = joinButton( container );

	assert.equal( button.dataset.onlineLink, '' );
	assert.equal( button.dataset.requiresSignIn, 'true' );
	assert.equal( container.innerHTML.includes( 'zoom.example.test' ), false );
} );

test( 'the carousel view gives a guest a join button that asks for sign-in, with no link in it', async () => {
	const container = await renderCarouselInto( [ guestEvent() ] );
	const button = joinButton( container );

	assert.equal( button.dataset.onlineLink, '' );
	assert.equal( button.dataset.requiresSignIn, 'true' );
	assert.equal( container.innerHTML.includes( 'zoom.example.test' ), false );
} );

test( 'a click on a guest card button goes to sign-in, not to the meeting', async () => {
	const join = await loadJoin();
	const container = await renderView( 'cards', [ guestEvent() ] );
	const opened = [];
	let signedIn = 0;

	join.runJoin( joinButton( container ), {
		open: ( url ) => opened.push( url ),
		signIn: () => {
			signedIn += 1;
		},
	} );

	assert.deepEqual( opened, [] );
	assert.equal( signedIn, 1 );
} );

test( 'both entry points route joins through the shared function', () => {
	const main = read( 'src/js/main.js' );
	const entry = read( 'src/carousel.js' );

	assert.match(
		main,
		/runJoin\(/,
		'main.js does not use the shared join function'
	);
	assert.match(
		entry,
		/runJoin\(/,
		'the carousel entry does not use the shared join function'
	);
	assert.doesNotMatch(
		entry,
		/window\.open\(\s*onlineButton\.dataset\.onlineLink/,
		'the carousel entry still opens the link directly'
	);
} );
