import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import './helpers/browser-modules.mjs';
import { eventFormMarkup } from './helpers/event-form-markup.mjs';

// The contact person can be taken off an event. Changing the name or emptying the box clears the person
// saved with it, and the Remove button clears both, so the editor never sees an empty box beside a saved person.
const calendarRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

/** The contact person block as the template prints it, with its PHP tags removed. */
function contactBlock() {
	const template = fs.readFileSync( path.join( calendarRoot, 'includes/templates/event-form.php' ), 'utf8' );
	const start = template.indexOf( '<div class="iarf-cal-user-search-container">' );
	const suggestions = '<div class="iarf-cal-user-suggestions"></div>';
	const suggestionsAt = template.indexOf( suggestions, start );
	assert.ok( start > 0 && suggestionsAt > start, 'the template has the contact person search' );
	const stop = template.indexOf( '</div>', suggestionsAt + suggestions.length ) + '</div>'.length;
	return template.slice( start, stop ).replace( /<\?php[\s\S]*?\?>/g, '' );
}

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf-cal/v1/',
	rest_nonce: 'test-nonce',
	wp_locale: 'en',
	site_locale: 'en',
};
document.body.innerHTML = eventFormMarkup();
document.querySelector( '#iarf-cal-event-form' ).insertAdjacentHTML( 'afterbegin', `<div class="iarf-cal-form-group">${ contactBlock() }</div>` );
const eventForm = await import( '../src/js/modules/event-form.js' );
eventForm.init();

const field = () => document.querySelector( '#iarf-cal-contact-search' );
const chosen = () => document.querySelector( '#iarf-cal-contact-user-id' );

function choose( id, name ) {
	chosen().value = id;
	field().value = name;
}

test( 'changing the contact name clears the saved person until one is chosen again', () => {
	choose( '7', 'Ann Example' );
	field().value = 'A';
	field().dispatchEvent( new window.Event( 'input', { bubbles: true } ) );

	assert.equal( chosen().value, '' );
	assert.equal( field().value, 'A' );
} );

test( 'the Remove button takes the contact person off, and the name with it', () => {
	choose( '7', 'Ann Example' );
	const button = document.querySelector( '#iarf-cal-contact-clear' );
	assert.ok( button, 'the contact person block has a Remove button' );
	assert.equal( button.type, 'button', 'Remove does not submit the form' );

	button.click();

	assert.equal( chosen().value, '' );
	assert.equal( field().value, '' );
} );

test( 'choosing a suggestion sets the contact person', () => {
	const suggestions = document.querySelector( '.iarf-cal-user-suggestions' );
	suggestions.innerHTML = '<div class="iarf-cal-user-suggestion" data-user-id="9" data-user-name="Ben Example">Ben Example</div>';

	suggestions.querySelector( '.iarf-cal-user-suggestion' ).click();

	assert.equal( chosen().value, '9' );
	assert.equal( field().value, 'Ben Example' );
} );
