// Every calendar window is a named dialog. Escape asks before it closes a form with changes, focus goes
// back to the control that opened the window, and a click on the backdrop closes only a window without a form.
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
// jsdom has no layout: an element counts as shown unless it or an ancestor is hidden by display.
dom.window.Element.prototype.getClientRects = function getClientRects() {
	return this.closest( '[style*="display: none"]' ) ? [] : [ {} ];
};

globalThis.fetch = async () =>
	new Response( JSON.stringify( [] ), {
		status: 200,
		headers: { 'content-type': 'application/json' },
	} );
window.iarf_cal_data = {
	rest_url: 'https://calendar.test/wp-json/iarf/v1/',
	rest_nonce: 'nonce',
	is_logged_in: '1',
};

document.body.innerHTML = `
	<div class="iarf-cal-container"><div class="iarf-cal-content"></div></div>
	<button type="button" id="open-reminders">Set reminders</button>
	<button type="button" id="open-filter">Categories</button>
	<div class="iarf-cal-modal" id="iarf-cal-reminders-modal" style="display: none;">
		<div class="iarf-cal-modal-content">
			<span class="iarf-cal-modal-close">&times;</span>
			<h2>Reminders</h2>
			<form id="iarf-cal-reminders-form">
				<input type="email" id="iarf-cal-reminders-email" name="email">
				<button type="submit">Save</button>
			</form>
		</div>
	</div>
	<div class="iarf-cal-modal" id="iarf-cal-category-filter-modal" style="display: none;">
		<div class="iarf-cal-modal-content">
			<span class="iarf-cal-modal-close">&times;</span>
			<h2>Categories</h2>
			<button type="button" id="filter-choice">Retreats</button>
		</div>
	</div>
	<div class="iarf-cal-modal" id="iarf-cal-taxonomy-modal" style="display: none;">
		<div class="iarf-cal-modal-content">
			<span class="iarf-cal-modal-close">&times;</span>
			<h2>Categories</h2>
			<form id="iarf-cal-taxonomy-form">
				<input type="text" id="iarf-cal-taxonomy-name" name="name">
				<textarea id="iarf-cal-taxonomy-text" name="text"></textarea>
				<button type="submit">Save</button>
			</form>
		</div>
	</div>
	<div class="iarf-cal-modal" id="iarf-cal-search-modal" style="display: none;">
		<div class="iarf-cal-modal-content">
			<span class="iarf-cal-modal-close">&times;</span>
			<h2>Search</h2>
			<form id="iarf-cal-search-form">
				<input type="search" id="iarf-cal-search-text" name="search">
			</form>
		</div>
	</div>
	<div class="iarf-cal-modal" id="iarf-cal-lightbox-modal" style="display: none;">
		<div class="iarf-cal-modal-content"><img id="iarf-cal-lightbox-image" alt=""></div>
	</div>`;

const ui = await import( '../src/js/modules/ui.js' );
ui.confirmBeforeClose( '#iarf-cal-taxonomy-modal' );
await import( '../src/js/main.js' );

const keydown = ( target, key ) =>
	target.dispatchEvent(
		new dom.window.KeyboardEvent( 'keydown', {
			key,
			bubbles: true,
			cancelable: true,
		} )
	);
const press = ( target ) => {
	target.dispatchEvent(
		new dom.window.MouseEvent( 'mousedown', { bubbles: true } )
	);
	target.dispatchEvent(
		new dom.window.MouseEvent( 'click', { bubbles: true, cancelable: true } )
	);
};
const byId = ( id ) => document.getElementById( id );

test( 'a window is a named dialog, and focus moves into it', () => {
	byId( 'open-reminders' ).focus();
	ui.openModal( '#iarf-cal-reminders-modal' );

	const modal = byId( 'iarf-cal-reminders-modal' );
	const heading = modal.querySelector( 'h2' );
	assert.equal( modal.getAttribute( 'role' ), 'dialog' );
	assert.equal( modal.getAttribute( 'aria-modal' ), 'true' );
	assert.ok( heading.id, 'the heading has an id' );
	assert.equal( modal.getAttribute( 'aria-labelledby' ), heading.id );
	const close = modal.querySelector( '.iarf-cal-modal-close' );
	assert.equal( close.getAttribute( 'role' ), 'button' );
	assert.equal( close.tabIndex, 0 );
	assert.equal( close.getAttribute( 'aria-label' ), 'Close dialog' );
	assert.ok( modal.contains( document.activeElement ), 'focus is inside the window' );
} );

test( 'Escape closes an unchanged window and gives focus back to the control that opened it', () => {
	const opener = byId( 'open-filter' );
	const asked = [];
	window.confirm = () => {
		asked.push( true );
		return false;
	};
	opener.focus();
	ui.openModal( '#iarf-cal-category-filter-modal' );
	const modal = byId( 'iarf-cal-category-filter-modal' );

	keydown( modal, 'Escape' );

	assert.equal( modal.style.display, 'none' );
	assert.equal( asked.length, 0, 'nothing was typed, so nothing is asked' );
	assert.equal( document.activeElement, opener );
} );

test( 'Escape asks before a window that saves something closes with changes, and a no keeps what was typed', () => {
	const opener = byId( 'open-reminders' );
	const questions = [];
	window.confirm = ( message ) => {
		questions.push( message );
		return false;
	};
	opener.focus();
	ui.openModal( '#iarf-cal-taxonomy-modal' );
	const modal = byId( 'iarf-cal-taxonomy-modal' );
	const field = byId( 'iarf-cal-taxonomy-name' );
	field.value = 'Retreats';

	keydown( modal, 'Escape' );

	assert.equal( questions.length, 1 );
	assert.match( questions[ 0 ], /Your changes will be lost/ );
	assert.equal( modal.style.display, 'flex' );
	assert.equal( field.value, 'Retreats' );

	window.confirm = () => true;
	keydown( modal, 'Escape' );

	assert.equal( modal.style.display, 'none' );
	assert.equal( document.activeElement, opener );
} );

test( 'a window whose values were saved again counts as unchanged', () => {
	window.confirm = () => false;
	ui.openModal( '#iarf-cal-taxonomy-modal' );
	const modal = byId( 'iarf-cal-taxonomy-modal' );
	byId( 'iarf-cal-taxonomy-name' ).value = 'Retreats';
	ui.markDialogClean( modal );

	keydown( modal, 'Escape' );

	assert.equal( modal.style.display, 'none' );
	window.confirm = () => true;
} );

test( 'text typed in the visual editor counts as a change before it reaches the form field', () => {
	const modal = document.getElementById( 'iarf-cal-taxonomy-modal' );
	let content = '<p>As it was</p>';
	window.tinymce = {
		get: ( id ) =>
			id === 'iarf-cal-taxonomy-text'
				? { initialized: true, isHidden: () => false, getContent: () => content }
				: null,
	};
	const questions = [];
	window.confirm = ( question ) => {
		questions.push( question );
		return true;
	};
	try {
		ui.openModal( modal );
		keydown( modal, 'Escape' );
		assert.equal( questions.length, 0, 'an unchanged text closes without a question' );
		ui.openModal( modal );
		content = '<p>As it was, and more</p>';
		keydown( modal, 'Escape' );
		assert.equal( questions.length, 1, 'a changed text is asked about' );
	} finally {
		delete window.tinymce;
	}
} );

test( 'a search window closes without a question, even with typed text', () => {
	const questions = [];
	window.confirm = () => {
		questions.push( true );
		return false;
	};
	ui.openModal( '#iarf-cal-search-modal' );
	const modal = byId( 'iarf-cal-search-modal' );
	byId( 'iarf-cal-search-text' ).value = 'retreat';

	keydown( modal, 'Escape' );

	assert.equal( questions.length, 0 );
	assert.equal( modal.style.display, 'none' );
} );

test( 'a click on the backdrop closes a window without a form', () => {
	ui.openModal( '#iarf-cal-category-filter-modal' );
	const modal = byId( 'iarf-cal-category-filter-modal' );

	press( modal );

	assert.equal( modal.style.display, 'none' );
} );

test( 'a click on the backdrop does not close a window with a form', () => {
	ui.openModal( '#iarf-cal-reminders-modal' );
	const modal = byId( 'iarf-cal-reminders-modal' );

	press( modal );

	assert.equal( modal.style.display, 'flex' );
	ui.closeModal( modal );
} );

test( 'a press that starts inside a window and ends on its backdrop does not close it', () => {
	ui.openModal( '#iarf-cal-category-filter-modal' );
	const modal = byId( 'iarf-cal-category-filter-modal' );

	modal.querySelector( 'h2' ).dispatchEvent(
		new dom.window.MouseEvent( 'mousedown', { bubbles: true } )
	);
	modal.dispatchEvent(
		new dom.window.MouseEvent( 'click', { bubbles: true, cancelable: true } )
	);

	assert.equal( modal.style.display, 'flex' );
	ui.closeModal( modal );
} );

test( 'a lightbox, which has no heading, is named as an image preview', () => {
	ui.openLightbox( 'https://calendar.test/photo.jpg', 'Choir' );
	const modal = byId( 'iarf-cal-lightbox-modal' );

	assert.equal( modal.getAttribute( 'role' ), 'dialog' );
	assert.equal( modal.getAttribute( 'aria-label' ), 'Image preview' );
	ui.closeModal( modal );
} );
