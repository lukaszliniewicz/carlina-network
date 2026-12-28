import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

// TR-69: the calendar's own REST requests carry `_locale=user` and, on a page whose language
// differs from the site's, `_iarf_locale=<page locale>`, exactly as the Network app does and
// Site Platform reads (rest-page-locale-spec.md).
const source = fs
	.readFileSync( new URL( '../src/js/modules/api.js', import.meta.url ), 'utf8' )
	.replace( "import { __ } from './i18n';", 'const __ = ( text ) => text;' );

globalThis.window = { location: { origin: 'https://iarf.test' } };
const api = await import( 'data:text/javascript;base64,' + Buffer.from( source ).toString( 'base64' ) );

const REST = 'https://iarf.test/wp-json/iarf/v1/';
const POLISH = { wp_locale: 'pl_PL', site_locale: 'en_GB' };
const ENGLISH = { wp_locale: 'en_GB', site_locale: 'en_GB' };

test( 'a /pl/ page adds _iarf_locale=pl_PL beside _locale=user and keeps the query', () => {
	assert.equal(
		api.withRestLocale( `${ REST }events?start=2027-01-01&per_page=500`, POLISH ),
		`${ REST }events?start=2027-01-01&per_page=500&_locale=user&_iarf_locale=pl_PL`
	);
	assert.equal(
		api.withRestLocale( `${ REST }events`, { wp_locale: 'de_DE_formal', site_locale: 'en_GB' } ),
		`${ REST }events?_locale=user&_iarf_locale=de_DE_formal`
	);
} );

test( 'an English page, or missing settings, sends only _locale=user', () => {
	assert.equal( api.withRestLocale( `${ REST }events`, ENGLISH ), `${ REST }events?_locale=user` );
	assert.equal( api.withRestLocale( `${ REST }events`, {} ), `${ REST }events?_locale=user` );
	assert.equal(
		api.withRestLocale( `${ REST }events`, { wp_locale: 'pl_PL;', site_locale: 'en_GB' } ),
		`${ REST }events?_locale=user`,
		'only locale characters'
	);
} );

test( 'every calendar fetch goes through the flags', async () => {
	const seen = [];
	globalThis.fetch = async ( url ) => {
		seen.push( String( url ) );
		return { ok: true, headers: { get: () => 'application/json' }, json: async () => ( {} ) };
	};
	globalThis.window.iarf_cal_data = {
		rest_url: REST,
		rest_nonce: 'nonce',
		saved_event_url: `${ REST }members/me/calendar/saved/`,
		...POLISH,
	};
	const fetches = source.match( /\bfetch\(/g ) || [];
	const wrapped = source.match( /\bfetch\(\s*withRestLocale\(/g ) || [];
	assert.equal( wrapped.length, fetches.length, 'no fetch in api.js bypasses withRestLocale' );

	// The worship series form previews and applies revisions with its own fetch.
	const seriesForm = fs.readFileSync( new URL( '../src/js/modules/worship-series-form.js', import.meta.url ), 'utf8' );
	const seriesFetches = seriesForm.match( /\bfetch\(/g ) || [];
	const seriesWrapped = seriesForm.match( /\bfetch\(\s*withRestLocale\(/g ) || [];
	assert.ok( seriesFetches.length > 0 );
	assert.equal( seriesWrapped.length, seriesFetches.length, 'no series form fetch bypasses withRestLocale' );
	await api.setEventSaved( 7, false );
	assert.equal( seen.at( -1 ), `${ REST }members/me/calendar/saved/7?_locale=user&_iarf_locale=pl_PL` );
} );
