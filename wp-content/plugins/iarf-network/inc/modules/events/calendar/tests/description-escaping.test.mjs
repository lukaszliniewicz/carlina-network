import test from 'node:test';
import assert from 'node:assert/strict';
import { dom } from './helpers/browser-modules.mjs';
import {
	guestEvent,
	renderCarouselInto,
	renderView,
} from './helpers/calendar-views.mjs';

const { document } = dom.window;

// Stored descriptions carry markup that must not become markup on the page. The event handlers
// below would set window.__pwned if they ran, and the tests also watch what is written to the page.
const ENTITY_ENCODED =
	'Welcome &lt;img src=x onerror="window.__pwned=1"&gt; back.';
const REAL_MARKUP =
	'Join <img src=x onerror="window.__pwned=2"> us <svg onload="window.__pwned=3"></svg> tonight.';
const LINKS =
	'<a href="javascript:window.__pwned=4">read</a> &amp; <b onmouseover="window.__pwned=5">bold</b>';

const HOSTILE_WRITE =
	/<img[^>]*onerror|<svg[^>]*onload|<a[^>]*href\s*=\s*["']?javascript:|<b[^>]*onmouseover/i;

const loadUtils = () => import( '../src/js/modules/utils.js' );

// Runs a function and returns what it wrote to any element's innerHTML.
async function recordPageWrites( run ) {
	const proto = dom.window.Element.prototype;
	const original = Object.getOwnPropertyDescriptor( proto, 'innerHTML' );
	const writes = [];
	Object.defineProperty( proto, 'innerHTML', {
		configurable: true,
		get: original.get,
		set( value ) {
			writes.push( String( value ) );
			return original.set.call( this, value );
		},
	} );
	try {
		const result = await run();
		return { result, writes };
	} finally {
		Object.defineProperty( proto, 'innerHTML', original );
	}
}

function assertNoHostileWrite( writes ) {
	for ( const write of writes ) {
		assert.doesNotMatch(
			write,
			HOSTILE_WRITE,
			'hostile markup was parsed into the page'
		);
	}
}

function assertNoEventAttributes( host ) {
	for ( const el of host.querySelectorAll( '*' ) ) {
		for ( const attribute of el.attributes ) {
			assert.ok(
				! attribute.name.toLowerCase().startsWith( 'on' ),
				`an event attribute (${ attribute.name }) reached the page`
			);
		}
	}
}

function assertNoScriptLinks( host ) {
	for ( const link of host.querySelectorAll( 'a[href]' ) ) {
		assert.doesNotMatch(
			link.getAttribute( 'href' ),
			/^\s*javascript:/i,
			'a javascript: link reached the page'
		);
	}
}

// Text in a description must be no markup at all.
function assertNoActiveMarkup( host ) {
	assert.equal(
		host.querySelector( 'img, svg, script, iframe, object, embed' ),
		null,
		'the description became an element'
	);
	assertNoEventAttributes( host );
	assertNoScriptLinks( host );
}

function descriptionOf( container ) {
	const description = container.querySelector( '.iarf-cal-card-description' );
	assert.ok( description, 'the card has no description element' );
	return description;
}

test( 'shortening a hostile description writes no markup into the page', async () => {
	const { truncateText } = await loadUtils();
	for ( const hostile of [ ENTITY_ENCODED, REAL_MARKUP, LINKS ] ) {
		const { result, writes } = await recordPageWrites( () =>
			truncateText( hostile, 500 )
		);
		assertNoHostileWrite( writes );

		const host = document.createElement( 'div' );
		host.innerHTML = result;
		assert.equal(
			host.querySelectorAll( '*' ).length,
			0,
			`the shortened text of "${ hostile }" became markup`
		);
	}
} );

test( 'an entity-encoded description is shown as the text it spells out', async () => {
	const { truncateText } = await loadUtils();
	const host = document.createElement( 'div' );
	host.innerHTML = truncateText( ENTITY_ENCODED, 500 );
	assert.equal(
		host.textContent,
		'Welcome <img src=x onerror="window.__pwned=1"> back.'
	);
} );

test( 'a description that is not shortened keeps its words and drops its tags', async () => {
	const { truncateText } = await loadUtils();
	const host = document.createElement( 'div' );
	host.innerHTML = truncateText(
		'<p>Hello <strong>world</strong> &amp; friends</p>',
		200
	);
	assert.equal( host.textContent, 'Hello world & friends' );
} );

test( 'a long description is shortened at a word and marked with an ellipsis', async () => {
	const { truncateText } = await loadUtils();
	const host = document.createElement( 'div' );
	host.innerHTML = truncateText( 'word '.repeat( 60 ).trim(), 20 );
	assert.ok( host.textContent.endsWith( '...' ), 'no ellipsis' );
	assert.ok( host.textContent.length <= 23, 'the text was not shortened' );
} );

test( 'a card shows entity-encoded markup in its description as text', async () => {
	const { result: container, writes } = await recordPageWrites( () =>
		renderView( 'cards', [ guestEvent( { description: ENTITY_ENCODED } ) ] )
	);
	const description = descriptionOf( container );

	assertNoHostileWrite( writes );
	assertNoActiveMarkup( description );
	assert.match(
		description.textContent,
		/<img src=x onerror="window\.__pwned=1">/
	);
} );

test( 'a card shows real markup in its description as text, not as elements', async () => {
	const { result: container, writes } = await recordPageWrites( () =>
		renderView( 'cards', [ guestEvent( { description: REAL_MARKUP } ) ] )
	);
	const description = descriptionOf( container );

	assertNoHostileWrite( writes );
	assertNoActiveMarkup( description );
	assert.match( description.textContent, /Join/ );
	assert.match( description.textContent, /tonight\./ );
} );

test( 'a card shows description links and bold text as plain text', async () => {
	const { result: container, writes } = await recordPageWrites( () =>
		renderView( 'cards', [ guestEvent( { description: LINKS } ) ] )
	);
	const description = descriptionOf( container );

	assertNoHostileWrite( writes );
	assertNoActiveMarkup( description );
	assert.equal( description.textContent, 'read & bold' );
} );

test( 'a carousel slide shows real markup in its description as text, not as elements', async () => {
	const { result: container, writes } = await recordPageWrites( () =>
		renderCarouselInto( [ guestEvent( { description: REAL_MARKUP } ) ] )
	);
	const description = descriptionOf( container );

	assertNoHostileWrite( writes );
	assertNoActiveMarkup( description );
	assert.match( description.textContent, /Join/ );
	assert.match( description.textContent, /tonight\./ );
} );

test( 'the event page keeps safe formatting and removes active markup from a description', async () => {
	const utils = await loadUtils();
	const host = document.createElement( 'div' );
	host.innerHTML = utils.sanitizeHtml( `${ REAL_MARKUP } ${ LINKS }` );

	// The sanitiser keeps the images and links it has checked, so only the active parts are refused here.
	assert.equal(
		host.querySelector( 'svg, script, iframe, object, embed' ),
		null
	);
	assertNoEventAttributes( host );
	assertNoScriptLinks( host );
	assert.match( host.textContent, /read/ );
	assert.match( host.textContent, /bold/ );
} );

test( 'a plain entity in a card description reads as its character', async () => {
	const container = await renderView( 'cards', [
		guestEvent( { description: 'Plain &amp; simple.' } ),
	] );
	assert.equal( descriptionOf( container ).textContent, 'Plain & simple.' );
} );
