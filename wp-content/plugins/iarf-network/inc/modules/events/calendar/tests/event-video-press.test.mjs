// The video of an event is asked for only after a press. Both the details window and the event's own page
// draw the same field; without the script it is a link to the video on YouTube.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';

const { document } = dom.window;
const { videoField, startVideo } =
	await import( '../src/js/modules/video-start.js' );
document.addEventListener( 'click', startVideo );

const click = ( element, options = {} ) => {
	const event = new dom.window.MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
		...options,
	} );
	element.dispatchEvent( event );
	return event;
};

test( 'the field asks YouTube for nothing, and a press puts the player in its place', () => {
	document.body.innerHTML = `<div class="iarf-cal-detail-video">${ videoField( 'https://youtu.be/abcdefghijk?t=3' ) }</div>`;
	const field = document.querySelector( 'a.iarf-cal-video-start' );
	assert.equal( document.querySelector( 'iframe' ), null );
	assert.equal( field.href, 'https://www.youtube.com/watch?v=abcdefghijk' );
	assert.match(
		field.textContent,
		/Play video.*Loads from YouTube when you press/s
	);

	assert.equal( click( field, { ctrlKey: true } ).defaultPrevented, false );
	assert.equal( document.querySelector( 'iframe' ), null );

	assert.equal(
		click( field.querySelector( '.iarf-cal-video-mark' ) ).defaultPrevented,
		true
	);
	const frame = document.querySelector( '.iarf-cal-detail-video > iframe' );
	assert.match(
		frame.src,
		/^https:\/\/www\.youtube-nocookie\.com\/embed\/abcdefghijk\?autoplay=1/
	);
	assert.equal( document.querySelector( 'a.iarf-cal-video-start' ), null );
} );

test( 'an address without a video draws nothing', () => {
	assert.equal( videoField( 'https://example.test/clip' ), '' );
	assert.equal( videoField( null ), '' );
} );

test( 'the page the server draws has the same field and no player', () => {
	const page = readFileSync(
		new URL(
			'../includes/traits/trait-iarf-cal-rendering.php',
			import.meta.url
		),
		'utf8'
	);
	assert.match( page, /class="iarf-cal-video-start".*data-iarf-cal-video=/ );
	assert.doesNotMatch( page, /<iframe/ );
} );
