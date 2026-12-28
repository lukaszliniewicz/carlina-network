import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import './helpers/browser-modules.mjs';
import { eventFormMarkup } from './helpers/event-form-markup.mjs';

const calendarRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const api = await import( '../src/js/modules/api.js' );

function configure( settings ) {
	window.iarf_cal_data = settings;
}

function jsonResponse( body, status = 201 ) {
	return new Response( JSON.stringify( body ), {
		status,
		headers: { 'content-type': 'application/json' },
	} );
}

async function waitFor( check ) {
	for ( let attempt = 0; attempt < 200 && ! check(); attempt++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 5 ) );
	}
}

test( 'a picture goes to the event-picture route as multipart data with the REST nonce', async () => {
	configure( {
		rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
		rest_nonce: 'test-nonce',
		wp_locale: 'en',
		site_locale: 'en',
	} );
	const requests = [];
	globalThis.fetch = async ( url, options ) => {
		requests.push( { url, options } );
		return jsonResponse( {
			attachment_id: 701,
			width: 6,
			height: 4,
			mime_type: 'image/png',
		} );
	};

	const picture = new File( [ 'png bytes' ], 'retreat.png', {
		type: 'image/png',
	} );
	const result = await api.uploadEventPicture( picture );

	assert.equal( result.attachment_id, 701 );
	assert.equal( requests.length, 1 );
	const [ request ] = requests;
	assert.match(
		request.url,
		/^https:\/\/calendar\.test\/wp-json\/iarf-cal\/v1\/event-picture(\?|$)/
	);
	assert.equal( request.options.method, 'POST' );
	assert.equal( request.options.headers[ 'X-WP-Nonce' ], 'test-nonce' );
	assert.equal( request.options.headers[ 'Content-Type' ], undefined );
	assert.ok( request.options.body instanceof FormData );
	assert.equal( request.options.body.get( 'picture' ).name, 'retreat.png' );
} );

test( 'a refused upload reports the message the server gives', async () => {
	configure( {
		rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
		rest_nonce: 'test-nonce',
		wp_locale: 'en',
		site_locale: 'en',
	} );
	globalThis.fetch = async () =>
		jsonResponse(
			{
				code: 'iarf_cal_picture_type',
				message: 'Upload a JPEG, PNG, GIF or WebP picture.',
			},
			415
		);

	await assert.rejects(
		api.uploadEventPicture( new File( [ 'text' ], 'note.jpg' ) ),
		{ message: 'Upload a JPEG, PNG, GIF or WebP picture.' }
	);
} );

test( 'without the REST settings the upload is refused before any request', async () => {
	configure( {} );
	let requested = false;
	globalThis.fetch = async () => {
		requested = true;
		return jsonResponse( {} );
	};

	await assert.rejects(
		api.uploadEventPicture( new File( [ 'png' ], 'picture.png' ) ),
		/API data is not available/
	);
	assert.equal( requested, false );
} );

test( 'the picture picker offers the library only, and a new picture goes to the event-picture route', async () => {
	document.body.innerHTML = eventFormMarkup();
	const frame = {
		handlers: {},
		on( name, handler ) {
			this.handlers[ name ] = handler;
		},
		open() {},
	};
	const frameOptions = [];
	window.wp.media = ( options ) => {
		frameOptions.push( options );
		return frame;
	};
	globalThis.wp = window.wp;
	configure( {
		rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
		rest_nonce: 'test-nonce',
		wp_locale: 'en',
		site_locale: 'en',
	} );
	const requests = [];
	globalThis.fetch = async ( url, options ) => {
		requests.push( { url, options } );
		return jsonResponse( {
			attachment_id: 701,
			width: 6,
			height: 4,
			mime_type: 'image/png',
		} );
	};

	const eventForm = await import( '../src/js/modules/event-form.js' );
	eventForm.init();
	const form = document.querySelector( '#iarf-cal-event-form' );

	document.querySelector( '#iarf-cal-select-image' ).click();
	assert.equal( frameOptions.length, 1 );
	assert.equal( frameOptions[ 0 ].uploader, false, 'the frame has no window-wide uploader' );
	assert.deepEqual( frameOptions[ 0 ].library, { type: 'image' } );

	const removedTabs = [];
	frame.handlers[ 'router:render:browse' ]( {
		unset: ( id ) => removedTabs.push( id ),
	} );
	assert.deepEqual( removedTabs, [ 'upload' ], 'the upload tab is removed from the picker' );

	const input = document.querySelector( '#iarf-cal-image-file' );
	assert.equal( input.hasAttribute( 'name' ), false, 'the file input stays out of the form data' );
	const picture = new File( [ new Uint8Array( [ 137, 80, 78, 71 ] ) ], 'retreat.png', {
		type: 'image/png',
	} );
	Object.defineProperty( input, 'files', { configurable: true, value: [ picture ] } );
	input.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );

	await waitFor( () => document.querySelector( '#iarf-cal-image-id' ).value === '701' );
	assert.equal( requests.length, 1 );
	assert.match( requests[ 0 ].url, /\/iarf-cal\/v1\/event-picture(\?|$)/ );
	assert.equal( requests[ 0 ].options.method, 'POST' );
	assert.equal( requests[ 0 ].options.body.get( 'picture' ).name, 'retreat.png' );
	assert.equal( document.querySelector( '#iarf-cal-image-url' ).value, '' );
	assert.notEqual( document.querySelector( '#iarf-cal-image-preview img' ), null );

	const payload = new window.FormData( form );
	assert.equal( payload.get( 'image_id' ), '701', 'the save sends the attachment id' );
	assert.equal( payload.has( 'picture' ), false, 'the save never sends the file itself' );
} );
