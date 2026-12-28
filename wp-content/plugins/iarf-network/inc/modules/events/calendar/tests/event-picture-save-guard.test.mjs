import test from 'node:test';
import assert from 'node:assert/strict';
import './helpers/browser-modules.mjs';
import { eventFormMarkup } from './helpers/event-form-markup.mjs';

// Uploads wait in a queue until the test answers them, so the test decides their order.
const uploads = [];
globalThis.fetch = ( url, options ) =>
	new Promise( ( resolve ) => uploads.push( { url, options, resolve } ) );

function stored( attachmentId ) {
	return new Response(
		JSON.stringify( { attachment_id: attachmentId, width: 6, height: 4, mime_type: 'image/png' } ),
		{ status: 201, headers: { 'content-type': 'application/json' } }
	);
}

function refused() {
	return new Response(
		JSON.stringify( {
			code: 'iarf_cal_picture_type',
			message: 'Upload a JPEG, PNG, GIF or WebP picture.',
		} ),
		{ status: 415, headers: { 'content-type': 'application/json' } }
	);
}

function chooseFile( name ) {
	const input = document.querySelector( '#iarf-cal-image-file' );
	const picture = new File( [ new Uint8Array( [ 137, 80, 78, 71 ] ) ], name, {
		type: 'image/png',
	} );
	Object.defineProperty( input, 'files', { configurable: true, value: [ picture ] } );
	input.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
}

async function settle() {
	for ( let turn = 0; turn < 10; turn++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
}

function saveButton() {
	return document.querySelector( '.iarf-cal-submit-btn' );
}

function pictureStatus() {
	return document.querySelector( '#iarf-cal-picture-status' );
}

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
	rest_nonce: 'test-nonce',
	wp_locale: 'en',
	site_locale: 'en',
};
document.body.innerHTML = eventFormMarkup();
const eventForm = await import( '../src/js/modules/event-form.js' );
eventForm.init();

test( 'Save is held and says so while a picture uploads, and comes back once it is stored', async () => {
	chooseFile( 'retreat.png' );
	await settle();

	assert.equal( saveButton().disabled, true );
	assert.equal( pictureStatus().hidden, false );

	uploads.shift().resolve( stored( 701 ) );
	await settle();

	assert.equal( saveButton().disabled, false );
	assert.equal( pictureStatus().hidden, true );
	assert.equal( document.querySelector( '#iarf-cal-image-id' ).value, '701' );
} );

test( 'Save comes back after a refused upload, and the refusal is shown', async () => {
	chooseFile( 'note.png' );
	await settle();
	assert.equal( saveButton().disabled, true );

	uploads.shift().resolve( refused() );
	await settle();

	assert.equal( saveButton().disabled, false );
	assert.equal( pictureStatus().hidden, true );
	assert.equal( document.querySelector( '#iarf-cal-image-id' ).value, '701' );
	assert.match( document.body.textContent, /Upload a JPEG, PNG, GIF or WebP picture\./ );
} );

test( 'of two quick choices the last one wins, even when the earlier upload answers last', async () => {
	chooseFile( 'first.png' );
	chooseFile( 'second.png' );
	await settle();
	assert.equal( uploads.length, 2 );

	uploads[ 1 ].resolve( stored( 702 ) );
	await settle();
	assert.equal( document.querySelector( '#iarf-cal-image-id' ).value, '702' );

	uploads[ 0 ].resolve( stored( 703 ) );
	await settle();
	assert.equal( document.querySelector( '#iarf-cal-image-id' ).value, '702' );
	assert.equal( saveButton().disabled, false );
	assert.equal( pictureStatus().hidden, true );
} );
