// A refused revision keeps the staff form open with what was typed. Only a stale or uncertain answer asks
// staff to reopen the series. A blocked revision names each clash with its local time, and links to the
// event when the server gives its page.
import assert from 'node:assert/strict';
import test from 'node:test';
import { dom } from './helpers/browser-modules.mjs';

const { document } = dom.window;
const { appendClashes, revisionFailure } = await import( '../src/js/modules/worship-series-form.js' );

const failure = ( status, code, details ) =>
	revisionFailure( Object.assign( new Error( 'The server said no.' ), { status, code, details } ) );

test( 'only a stale or uncertain answer asks staff to reopen the series', () => {
	assert.equal( failure( 409, 'iarf_cal_worship_series_revision_conflict' ), 'stale' );
	assert.equal( failure( 409, 'iarf_cal_worship_series_revision_preview_stale' ), 'stale' );
	assert.equal( failure( 409, 'iarf_cal_worship_series_reconciliation_stale_fingerprint' ), 'stale' );
	assert.equal( failure( 409, '', { committed: true } ), 'stale' );

	assert.equal( failure( 409, 'iarf_cal_worship_series_reconciliation_cap_slots' ), 'refused' );
	assert.equal( failure( 409, 'iarf_cal_worship_lock_timeout' ), 'refused' );
	assert.equal( failure( 409, '', { committed: false } ), 'refused' );
	assert.equal( failure( 400, 'rest_invalid_param' ), 'refused' );

	assert.equal( failure( 500, 'iarf_cal_server_error' ), 'uncertain' );
	assert.equal( failure( undefined, undefined ), 'uncertain' );
} );

test( 'a clash names the existing event, gives its local time, and links to its page', () => {
	const list = document.createElement( 'div' );
	appendClashes(
		list,
		[
			{
				conflicts: [
					{
						event_id: 41,
						event_title: 'Evening prayer',
						event_url: 'https://calendar.test/events/evening-prayer/',
						event_start_utc: '2027-02-07 17:00:00',
						preview_start_utc: '2027-02-07 17:30:00',
					},
				],
			},
		],
		'Europe/Warsaw'
	);

	const line = list.querySelector( 'p' );
	assert.equal( line.querySelector( 'a' ).getAttribute( 'href' ), 'https://calendar.test/events/evening-prayer/' );
	assert.equal( line.querySelector( 'a' ).textContent, 'Evening prayer' );
	assert.match( line.textContent, /existing .*(6:00|18:00)/ );
	assert.match( line.textContent, /proposed .*(6:30|18:30)/ );
} );

test( 'a clash without a title or a safe page is named by its id and is not linked', () => {
	const list = document.createElement( 'div' );
	appendClashes(
		list,
		[
			{
				conflicts: [
					{
						event_id: 42,
						event_url: 'javascript:alert(1)',
						event_start_utc: '2027-02-07 17:00:00',
						preview_start_utc: '2027-02-07 17:00:00',
					},
				],
			},
		],
		'Europe/Warsaw'
	);

	const line = list.querySelector( 'p' );
	assert.equal( line.querySelector( 'a' ), null );
	assert.match( line.textContent, /^Event #42 /u );
} );

test( 'two dates of one series that overlap are named by their dates, with local times', () => {
	const list = document.createElement( 'div' );
	appendClashes(
		list,
		[
			{
				conflicts: [
					{
						left: 'Sun 7 Feb 2027',
						right: 'Sun 14 Feb 2027',
						left_utc: [ '2027-02-07 17:00:00', '2027-02-07 18:00:00' ],
						right_utc: [ '2027-02-14 17:00:00', '2027-02-14 18:00:00' ],
					},
				],
			},
		],
		'Europe/Warsaw'
	);

	const line = list.querySelector( 'p' );
	assert.match( line.textContent, /^Sun 7 Feb 2027 and Sun 14 Feb 2027 overlap: /u );
	assert.match( line.textContent, /6:00|18:00/u );
} );
