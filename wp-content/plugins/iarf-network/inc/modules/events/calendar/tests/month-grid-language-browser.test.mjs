// The month grid speaks the language of the page: its names of months and days, and its own button.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { dom } from './helpers/browser-modules.mjs';

const calendarRoot = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const { document } = dom.window;
for ( const name of [
	'getComputedStyle',
	'requestAnimationFrame',
	'cancelAnimationFrame',
	'CustomEvent',
	'MouseEvent',
] ) {
	// The simulated browser's own: Node has some of the same names, which its elements refuse.
	globalThis[ name ] = dom.window[ name ];
}
globalThis.ResizeObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
};
globalThis.fetch = async () =>
	new Response( '[]', {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
};
const state = ( await import( '../src/js/modules/state.js' ) ).default;
const view = await import( '../src/js/modules/views/calendar.js' );

async function monthGrid( locale ) {
	document.body.innerHTML =
		'<div id="calendar"><div class="iarf-cal-content"></div></div>';
	state.container = document.querySelector( '#calendar' );
	state.currentView = 'calendar';
	state.currentMonthAnchor = '2027-01-01';
	state.displayTimezone = 'UTC';
	state.locale = locale;
	await view.render();
	const text = state.container.textContent;
	view.destroy();
	return text;
}

test( 'a Polish page has Polish names of months and days, and a Polish button', async () => {
	const text = await monthGrid( 'pl_PL' );
	assert.match( text, /styczeń 2027/i );
	assert.match( text, /Dziś/ );
	assert.doesNotMatch( text, /January|Today/ );
} );

test( 'a page in a language without a file of its own still has its names of months', async () => {
	assert.match( await monthGrid( 'fr_FR' ), /janvier 2027/i );
} );

test( 'an English page stays English', async () => {
	assert.match( await monthGrid( 'en_GB' ), /January 2027/ );
} );

test( 'the built calendar has a file for each language the plugin is translated into', () => {
	const languages = fs
		.readdirSync( path.join( calendarRoot, '../../../../languages' ) )
		.map( ( name ) => name.match( /^iarf-network-([a-z]+).*\.po$/ )?.[ 1 ] )
		.filter( Boolean );
	const built = fs.readdirSync( path.join( calendarRoot, 'build' ) );
	assert.ok( languages.length > 0 );
	for ( const language of languages ) {
		assert.ok(
			built.some( ( name ) =>
				name.startsWith( `calendar-locale-${ language }.` )
			),
			`the build has the words for ${ language }`
		);
	}
} );
