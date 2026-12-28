import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs.readFileSync(
	new URL( '../src/js/modules/worship-occurrence-form.js', import.meta.url ),
	'utf8'
).replace( "import { __ } from './i18n';", 'const __ = ( text ) => text;' );
const { occurrenceEditorMode, occurrenceValues, occurrenceConstraints, occurrencePatch, occurrenceCancellationIdentity, occurrenceRestoreIdentity, managedSeriesDates, showOccurrenceEditor } =
	await import( 'data:text/javascript;base64,' + Buffer.from( source ).toString( 'base64' ) );

const event = {
	id: 42,
	title: 'Sunday worship',
	recurrence_id: 'rec-example',
	recurrence_type: 'structured',
	worship_series_locked: true,
	worship_occurrence_editable: true,
	start_date_local: '2027-01-03 10:30:00',
	end_date_local: '2027-01-03 11:30:00',
	event_timezone: 'Europe/Berlin',
};

test( 'only explicit server permission enables the occurrence editor', () => {
	assert.equal( occurrenceEditorMode( event ), 'occurrence' );
	assert.equal( occurrenceEditorMode( { ...event, worship_occurrence_editable: false } ), 'locked' );
	assert.equal( occurrenceEditorMode( { recurrence_id: 'rec-old', recurrence_type: 'weekly', worship_links: [ {} ] } ), 'locked' );
	assert.equal( occurrenceEditorMode( { recurrence_id: 'rec-old', recurrence_type: 'weekly', worship_links: [] } ), 'generic' );
	assert.equal( occurrenceEditorMode( { ...event, recurrence_id: '' } ), 'locked' );
	assert.equal( occurrenceEditorMode( { ...event, recurrence_type: '' } ), 'locked' );
	assert.equal( occurrenceEditorMode( { ...event, recurrence_id: '', worship_series_locked: false } ), 'generic' );
} );

test( 'opening and saving unchanged dates does not alter recurrence', () => {
	const initial = occurrenceValues( event );
	const browser = { ...initial, start_date: '2027-01-03T10:30', end_date: '2027-01-03T11:30' };
	assert.deepEqual( occurrencePatch( initial, browser ), { recurrence_scope: 'occurrence' } );
	assert.deepEqual( occurrencePatch( initial, { ...browser, title: 'Revised title' } ), { recurrence_scope: 'occurrence', title: 'Revised title' } );
	assert.equal( occurrenceValues( { ...event, start_date_local: '2027-01-03T10:30:00Z' } ).start_date, '' );
} );

test( 'time corrections send only explicit local endpoints and zone', () => {
	const initial = occurrenceValues( event );
	assert.deepEqual( occurrencePatch( initial, { ...initial, event_timezone: 'Europe/London', end_date: '2027-01-03T12:30' } ), {
		recurrence_scope: 'occurrence',
		start_date: '2027-01-03T10:30:00',
		end_date: '2027-01-03T12:30:00',
		event_timezone: 'Europe/London',
	} );
} );

function fakeDialog() {
	const fields = Object.fromEntries( [ 'title', 'start_date', 'end_date', 'event_timezone' ].map( name => [ name, { value: '' } ] ) );
	const button = { disabled: false };
	const status = { textContent: '' };
	const unavailable = {};
	const close = { style: {} };
	const cancel = {};
	const cancelConfirm = { checked: false, disabled: false };
	const cancelSubmit = { disabled: true };
	const cancelStatus = { textContent: '' };
	const cancellation = {
		querySelector: selector => ({
			'[data-occurrence-cancel-confirm]': cancelConfirm,
			'[data-occurrence-cancel-submit]': cancelSubmit,
			'[data-occurrence-cancel-status]': cancelStatus,
		})[selector],
	};
	const restoreConfirm = { checked: false, disabled: false };
	const restoreSubmit = { disabled: true };
	const restoreStatus = { textContent: '' };
	const restore = {
		querySelector: selector => ({
			'[data-occurrence-restore-confirm]': restoreConfirm,
			'[data-occurrence-restore-submit]': restoreSubmit,
			'[data-occurrence-restore-status]': restoreStatus,
		})[selector],
	};
	const form = {
		style: {},
		querySelector: () => button,
		elements: { namedItem: name => fields[ name ] },
		reportValidity: () => true,
	};
	const panel = {
		querySelector: selector => ({
			'#iarf-cal-worship-occurrence-form': form,
			'#iarf-cal-worship-occurrence-unavailable': unavailable,
			'#iarf-cal-worship-occurrence-close': close,
			'#iarf-cal-worship-occurrence-status': status,
			'#iarf-cal-worship-cancellation': cancellation,
			'#iarf-cal-worship-restore': restore,
		})[selector],
		querySelectorAll: () => [cancel],
	};
	return { modal: { querySelector: () => panel }, fields, button, status, form, unavailable, close, cancel, cancellation, cancelConfirm, cancelSubmit, cancelStatus, restore, restoreConfirm, restoreSubmit, restoreStatus };
}

test( 'the correction form sends the selected event ID and only its changed fields', async () => {
	const dialog = fakeDialog();
	const sent = [];
	let saved = 0;
	showOccurrenceEditor( dialog.modal, event, 'occurrence', {
		decodeTitle: value => value,
		close() {},
		async save( id, body ) { sent.push( [id,body] ); return { id }; },
		saved() { saved++; },
	} );
	assert.equal( dialog.form.hidden, false );
	await dialog.form.onsubmit( { preventDefault() {} } );
	assert.equal( sent.length, 0 );
	dialog.fields.title.value = 'Corrected service';
	await dialog.form.onsubmit( { preventDefault() {} } );
	assert.deepEqual( sent, [[42, { recurrence_scope: 'occurrence', title: 'Corrected service' }]] );
	assert.equal( saved, 1 );
	showOccurrenceEditor( dialog.modal, event, 'locked', {
		decodeTitle: value => value,
		close() {},
		async save() { throw new Error( 'Locked form must not write' ); },
		saved() { throw new Error( 'Locked form must not report success' ); },
	} );
	assert.equal( dialog.form.hidden, true );
	assert.equal( dialog.unavailable.hidden, false );
	await dialog.form.onsubmit( { preventDefault() {} } );
} );

test( 'managed corrections retain the original date and zone, and registered occurrences lock times', () => {
	assert.deepEqual( occurrenceConstraints( { ...event, worship_series_managed: true } ), { managed: true, registered: false, date: '2027-01-03' } );
	assert.equal( occurrenceConstraints( { ...event, requires_registration: '1', registration_deadline: '2027-01-02 18:00:00' } ).registered, true );
	assert.equal( occurrenceConstraints( { ...event, requires_registration: false, registration_deadline: '2027-01-02 18:00:00' } ).registered, false );
} );

test( 'only a managed occurrence with a current revision exposes cancellation', () => {
	const managed = { ...event, worship_series_managed: true, worship_series: { revision: 3 } };
	assert.deepEqual( occurrenceCancellationIdentity( managed ), { id: 42, revision: 3 } );
	assert.equal( occurrenceCancellationIdentity( { ...managed, worship_series: null } ), null );
	assert.equal( occurrenceCancellationIdentity( { ...managed, status: 'trash' } ), null );
	assert.equal( occurrenceCancellationIdentity( { ...managed, worship_series_managed: false } ), null );
	assert.equal( occurrenceCancellationIdentity( { ...managed, worship_series: { revision: 0 } } ), null );
} );

test( 'cancellation requires explicit confirmation, uses the revision, and reports only a confirmed receipt', async () => {
	const managed = { ...event, worship_series_managed: true, worship_series: { revision: 3 } };
	const dialog = fakeDialog();
	const requests = [];
	const receipts = [];
	const services = {
		decodeTitle: value => value,
		close() {},
		async save() { throw new Error( 'Cancellation must not save the correction form' ); },
		saved() {},
		async cancel( id, revision ) { requests.push( [id, revision] ); return { id, cancelled: true }; },
		cancelled( receipt ) { receipts.push( receipt ); },
	};
	showOccurrenceEditor( dialog.modal, managed, 'occurrence', services );
	assert.equal( dialog.cancellation.hidden, false );
	assert.equal( dialog.cancelSubmit.disabled, true );
	await dialog.cancelSubmit.onclick();
	assert.equal( requests.length, 0 );
	dialog.cancelConfirm.checked = true;
	dialog.cancelConfirm.onchange();
	assert.equal( dialog.cancelSubmit.disabled, false );
	await dialog.cancelSubmit.onclick();
	assert.deepEqual( requests, [[42,3]] );
	assert.deepEqual( receipts, [{ id: 42, cancelled: true }] );
	showOccurrenceEditor( dialog.modal, managed, 'locked', {
		...services,
		async cancel() { throw new Error( 'Revision conflict' ); },
	} );
	dialog.cancelConfirm.checked = true;
	dialog.cancelConfirm.onchange();
	await dialog.cancelSubmit.onclick();
	assert.match( dialog.cancelStatus.textContent, /Close and reopen/ );
	assert.equal( dialog.cancelConfirm.disabled, true );
	assert.equal( dialog.cancelSubmit.disabled, true );
	assert.equal( receipts.length, 1 );
	showOccurrenceEditor( dialog.modal, event, 'occurrence', services );
	assert.equal( dialog.cancellation.hidden, true );
} );

test( 'cancelled occurrences cannot open the editable correction form and restore needs authoritative permission', () => {
	const cancelled = { ...event, status: 'trash', worship_series_managed: true, worship_occurrence_restorable: true, worship_series: { revision: 3 } };
	assert.equal( occurrenceEditorMode( cancelled ), 'locked' );
	assert.deepEqual( occurrenceRestoreIdentity( cancelled ), { id: 42, revision: 3 } );
	assert.equal( occurrenceRestoreIdentity( { ...cancelled, status: 'approved' } ), null );
	assert.equal( occurrenceRestoreIdentity( { ...cancelled, worship_occurrence_restorable: false } ), null );
	assert.equal( occurrenceRestoreIdentity( { ...cancelled, worship_series: { revision: -1 } } ), null );
} );

test( 'restore is separately confirmed and checks the exact receipt; a stale attempt needs a fresh read', async () => {
	const cancelled = { ...event, status: 'trash', worship_series_managed: true, worship_occurrence_restorable: true, worship_series: { revision: 3 } };
	const dialog = fakeDialog();
	const requests = [];
	const receipts = [];
	const services = {
		decodeTitle: value => value,
		close() {},
		async save() { throw new Error( 'Cancelled date must not be edited' ); },
		saved() {},
		async restore( id, revision ) { requests.push( [id, revision] ); return { id, restored: true }; },
		restored( receipt ) { receipts.push( receipt ); },
	};
	showOccurrenceEditor( dialog.modal, cancelled, 'locked', services );
	assert.equal( dialog.form.hidden, true );
	assert.equal( dialog.cancellation.hidden, true );
	assert.equal( dialog.restore.hidden, false );
	await dialog.restoreSubmit.onclick();
	assert.equal( requests.length, 0 );
	dialog.restoreConfirm.checked = true;
	dialog.restoreConfirm.onchange();
	await dialog.restoreSubmit.onclick();
	assert.deepEqual( requests, [[42,3]] );
	assert.deepEqual( receipts, [{ id: 42, restored: true }] );
	showOccurrenceEditor( dialog.modal, cancelled, 'locked', {
		...services,
		async restore() { throw new Error( 'Revision conflict' ); },
	} );
	dialog.restoreConfirm.checked = true;
	dialog.restoreConfirm.onchange();
	await dialog.restoreSubmit.onclick();
	assert.match( dialog.restoreStatus.textContent, /Reopen this occurrence/ );
	assert.equal( dialog.restoreConfirm.disabled, true );
	assert.equal( dialog.restoreSubmit.disabled, true );
	assert.equal( receipts.length, 1 );
	showOccurrenceEditor( dialog.modal, { ...cancelled, worship_occurrence_restorable: false }, 'locked', services );
	assert.equal( dialog.restore.hidden, true );
} );

test( 'series date navigation accepts only bounded, ordered server slot identities', () => {
	const slots = [{ local_date: '2027-01-03', event_id: 42, cancelled: false }, { local_date: '2027-01-10', event_id: 43, cancelled: true }];
	const managed = { ...event, worship_series_managed: true, worship_series: { revision: 3, slots } };
	assert.deepEqual( managedSeriesDates( managed ), slots );
	for ( const bad of [ [null], [...slots].reverse(), [ slots[0], { ...slots[1], event_id: 42 } ], [ { ...slots[0], cancelled: 'true' } ], [ { ...slots[0], local_date: '<bad>' } ], [ { ...slots[0], event_id: '42' } ] ] ) {
		assert.deepEqual( managedSeriesDates( { ...managed, worship_series: { slots: bad } } ), [] );
	}
	assert.deepEqual( managedSeriesDates( event ), [] );
} );
