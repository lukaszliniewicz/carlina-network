// The categories list: the words on each row for a reader of the page, and the sentence shown when the
// list cannot load. Both come from the calendar's translation helper, so the test runs the real render.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';

const { document } = dom.window;
dom.window._virtualConsole.removeAllListeners( 'jsdomError' );
dom.window._virtualConsole.on( 'jsdomError', ( error ) => {
	if ( ! String( error.message ).includes( 'Not implemented: navigation' ) ) {
		throw error;
	}
} );

window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	wp_locale: 'en',
	site_locale: 'en',
};

document.body.innerHTML = `
<div class="iarf-cal-modal" id="iarf-cal-taxonomy-modal" style="display: none;">
	<div class="iarf-cal-modal-content">
		<div class="iarf-cal-tab-bar">
			<button type="button" class="iarf-cal-tab" data-tab="categories">Categories</button>
			<button type="button" class="iarf-cal-tab" data-tab="organisers">Organisers</button>
		</div>
		<div class="iarf-cal-tab-content" id="iarf-cal-categories-tab">
			<div id="iarf-cal-categories-list"></div>
		</div>
		<div class="iarf-cal-tab-content" id="iarf-cal-organisers-tab">
			<div id="iarf-cal-organisers-list"></div>
		</div>
	</div>
</div>`;

const taxonomy = await import( '../src/js/modules/taxonomy.js' );
taxonomy.init();

const jsonResponse = ( body, status ) =>
	new Response( JSON.stringify( body ), {
		status,
		headers: { 'Content-Type': 'application/json' },
	} );

const settle = async () => {
	for ( let i = 0; i < 5; i++ ) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};

test( 'each category row names its edit, delete and drag controls in the page words', async () => {
	globalThis.fetch = async () =>
		jsonResponse( [ { id: 7, category_name: 'Retreats' } ], 200 );

	document.querySelector( '[data-tab="categories"]' ).click();
	await settle();

	const row = document.querySelector(
		'#iarf-cal-categories-list .iarf-cal-taxonomy-item'
	);
	assert.ok( row, 'the category row is rendered' );
	assert.equal(
		row.querySelector( '.iarf-cal-taxonomy-name' ).textContent,
		'Retreats'
	);
	assert.equal(
		row.querySelector( '.iarf-cal-taxonomy-edit' ).getAttribute( 'aria-label' ),
		'Edit Retreats'
	);
	assert.equal(
		row.querySelector( '.iarf-cal-taxonomy-delete' ).getAttribute( 'aria-label' ),
		'Delete Retreats'
	);
	assert.equal(
		row.querySelector( '.iarf-cal-taxonomy-drag' ).getAttribute( 'title' ),
		'Drag to reorder'
	);
} );

test( 'a category list that cannot load says so in the list and names what failed', async () => {
	globalThis.fetch = async () => jsonResponse( { message: 'Unavailable.' }, 503 );

	document.querySelector( '[data-tab="categories"]' ).click();
	await settle();

	assert.equal(
		document.querySelector( '#iarf-cal-categories-list .iarf-cal-error' ).textContent,
		'Could not load items.'
	);
	assert.match(
		document.getElementById( 'iarf-cal-toast-container' ).textContent,
		/Error loading categories: /
	);
} );
