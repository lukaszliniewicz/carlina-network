// A signed-in member keeps the reminder and subscribe buttons, and the reminder button opens its form.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';

const { document } = dom.window;
globalThis.sessionStorage = dom.window.sessionStorage;
globalThis.localStorage = dom.window.localStorage;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

globalThis.fetch = async () =>
	new Response( JSON.stringify( [] ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );

document.body.innerHTML = `
	<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>
	<div class="iarf-cal-widget-row">
		<button type="button" class="iarf-cal-action-btn" id="iarf-cal-subscribe-btn-widget">Subscribe</button>
		<button type="button" class="iarf-cal-action-btn" id="iarf-cal-reminders-btn-widget">Reminders</button>
	</div>
	<div class="iarf-cal-modal" id="iarf-cal-reminders-modal" style="display: none;">
		<div class="iarf-cal-modal-content">
			<form id="iarf-cal-reminders-form"><button type="submit">Save</button></form>
		</div>
	</div>`;
window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	is_logged_in: '1',
	login_url: 'https://calendar.test/wp-login.php',
};
await import( '../src/js/main.js' );

test( 'a signed-in member keeps the reminder and subscribe buttons, and the reminder button opens its form', () => {
	assert.equal( document.querySelector( 'a.iarf-cal-signin-reminders' ), null );
	assert.ok( document.querySelector( '#iarf-cal-subscribe-btn-widget' ) );

	document.querySelector( '#iarf-cal-reminders-btn-widget' ).click();

	const modal = document.querySelector( '#iarf-cal-reminders-modal' );
	assert.equal( modal.style.display, 'flex' );
	assert.equal( modal.querySelector( 'a.iarf-cal-signin-reminders' ), null );
} );
