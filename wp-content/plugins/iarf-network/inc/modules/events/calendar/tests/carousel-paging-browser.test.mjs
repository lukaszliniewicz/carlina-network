// The carousel fetches the next page of events as its arrows bring the visitor near the end, one
// card at a time. With 25 events, every card must reach the list, not only the first ten.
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

const events = Array.from( { length: 25 }, ( _, index ) =>
	guestEvent( {
		id: String( index + 1 ),
		title: `Service ${ index + 1 }`,
		start_date: `2027-01-${ String( index + 1 ).padStart( 2, '0' ) } 18:00:00`,
		end_date: `2027-01-${ String( index + 1 ).padStart( 2, '0' ) } 19:00:00`,
	} )
);

const pagesRequested = [];
globalThis.fetch = async ( input ) => {
	const url = new URL( String( input ) );
	const body = url.pathname.endsWith( '/events' )
		? ( () => {
				const page = Number( url.searchParams.get( 'page' ) ?? 1 );
				const perPage = Number( url.searchParams.get( 'per_page' ) ?? 10 );
				pagesRequested.push( page );
				return events.slice( ( page - 1 ) * perPage, page * perPage );
		  } )()
		: [];
	return new Response( JSON.stringify( body ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
};

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
};

const state = ( await import( '../src/js/modules/state.js' ) ).default;
const container = document.createElement( 'div' );
container.innerHTML = '<div class="iarf-cal-content"></div>';
document.body.replaceChildren( container );
state.container = container;

const carousel = await import( '../src/js/modules/views/carousel.js' );
const slideList = () => container.querySelector( '.splide__list' );
const slideCount = () => slideList()?.children.length ?? 0;

const waitFor = async ( predicate, message ) => {
	for ( let attempt = 0; attempt < 200 && ! predicate(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	}
	assert.ok( predicate(), message );
};

const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 50 ) );

carousel.render();
await waitFor( () => slideCount() === 10, 'the first ten events are shown' );
const splide = globalThis.splideStubs.at( -1 );

test( 'moving with the arrows loads the next page, and every event is reached', async () => {
	// Six cards from the end of ten is the first position that loads.
	splide.index = 3;
	splide.emit( 'moved', 3, 2, 3 );
	await settle();
	assert.deepEqual( pagesRequested, [ 1 ], 'nothing is fetched while six cards remain' );

	splide.index = 4;
	splide.emit( 'moved', 4, 3, 4 );
	await waitFor( () => slideCount() === 20, 'the second page is added' );
	assert.deepEqual( pagesRequested, [ 1, 2 ] );

	splide.index = 14;
	splide.emit( 'moved', 14, 13, 14 );
	await waitFor( () => slideCount() === 25, 'the last five events are added' );
	assert.deepEqual( pagesRequested, [ 1, 2, 3 ] );
	assert.match( slideList().lastElementChild.textContent, /Service 25/ );

	splide.index = 24;
	splide.emit( 'moved', 24, 23, 24 );
	await settle();
	assert.deepEqual( pagesRequested, [ 1, 2, 3 ], 'no page is requested after the last one' );
	assert.equal( slideCount(), 25 );
} );
