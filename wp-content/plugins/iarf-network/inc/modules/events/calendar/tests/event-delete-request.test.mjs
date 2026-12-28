import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

// api.js imports its sibling i18n.js without an extension, which Node's ESM
// loader does not resolve, so both are loaded from source as data URLs.
const moduleSource = ( name ) =>
	fs.readFileSync(
		new URL( `../src/js/modules/${ name }`, import.meta.url ),
		'utf8'
	);
const i18nUrl =
	'data:text/javascript;base64,' +
	Buffer.from( moduleSource( 'i18n.js' ) ).toString( 'base64' );
const apiSource = moduleSource( 'api.js' ).replace(
	"from './i18n';",
	`from '${ i18nUrl }';`
);

// The browser globals that api.js reads when it sends a request.
const sent = [];
globalThis.window = {
	location: { origin: 'https://example.test' },
	iarf_cal_admin_data: {
		rest_url: 'https://example.test/wp-json/iarf-cal/v1/',
		rest_nonce: 'test-nonce',
		wp_locale: 'en_GB',
	},
	wp: {
		i18n: {
			__: ( text ) => text,
			_n: ( single ) => single,
			_x: ( text ) => text,
			_nx: ( single ) => single,
			sprintf: ( format ) => format,
		},
	},
};
globalThis.fetch = async ( url, options = {} ) => {
	sent.push( { url: new URL( url ), method: options.method } );
	return {
		ok: true,
		headers: new Headers( { 'content-type': 'application/json' } ),
		json: async () => ( { deleted: true } ),
	};
};

const { deleteEvent } = await import(
	'data:text/javascript;base64,' +
		Buffer.from( apiSource ).toString( 'base64' )
);

async function deleteAndReadQuery( ...args ) {
	sent.length = 0;
	await deleteEvent( ...args );
	assert.equal( sent.length, 1, 'one request is sent' );
	const [ request ] = sent;
	assert.equal( request.method, 'DELETE' );
	assert.equal( request.url.pathname, '/wp-json/iarf-cal/v1/events/42' );
	return request.url.searchParams;
}

test( 'an unforced delete sends force=false, so the server moves the event to trash', async () => {
	const query = await deleteAndReadQuery( 42 );
	assert.equal( query.get( 'force' ), 'false' );
	assert.equal( query.has( 'delete_series' ), false );
} );

test( 'a permanent delete sends force=true', async () => {
	const query = await deleteAndReadQuery( 42, '', false, true );
	assert.equal( query.get( 'force' ), 'true' );
	assert.equal( query.has( 'delete_series' ), false );
} );

test( 'a whole-series delete sends force=true and delete_series=true', async () => {
	const query = await deleteAndReadQuery( 42, '', true, true );
	assert.equal( query.get( 'force' ), 'true' );
	assert.equal( query.get( 'delete_series' ), 'true' );
} );

test( 'a trash with a reason keeps the reason and sends force=false', async () => {
	const query = await deleteAndReadQuery( 42, 'Duplicate', false, false );
	assert.equal( query.get( 'force' ), 'false' );
	assert.equal( query.get( 'reason' ), 'Duplicate' );
} );
