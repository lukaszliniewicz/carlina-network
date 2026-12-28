import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs
	.readFileSync( new URL( '../src/js/modules/worship-series-form.js', import.meta.url ), 'utf8' )
	.replace( "import { withRestLocale } from './api';", 'const withRestLocale = ( url ) => url;' )
	.replace( "import { __, sprintf } from './i18n';", "const __ = ( text ) => text;\nconst sprintf = ( format, ...args ) => { let next = 0; return format.replace( /%(\\d+\\$)?s/g, ( match, position ) => String( args[ position ? Number( position.slice( 0, -1 ) ) - 1 : next++ ] ) ); };" )
	.replace( "import { normalizeSafeUrl } from './utils';", "const normalizeSafeUrl = ( url ) => ( typeof url === 'string' ? url.trim() : '' );" );
const { buildWorshipRule, catalogueOfferingOptions, worshipSeriesPayload, revisionSeriesContext, worshipRevisionPayload, validRevisionPreview, confirmedRevisionReceipt, intervalMaxForFreq, weekdayOrdinalForDate, addCalendarDays, ruleMatchesDate, firstMatchingRuleDate, anchorRuleMismatch } =
	await import( 'data:text/javascript;base64,' + Buffer.from( source ).toString( 'base64' ) );

const draft = {
	title: 'Regular worship',
	description: 'See the linked offering for access information.',
	organiser_type: 'member',
	start_date: '2027-01-03T10:30',
	end_date: '2027-01-03T11:30',
	event_timezone: 'Europe/Berlin',
	freq: 'WEEKLY',
	interval: '1',
	byweekday: [],
	month_mode: 'date',
	bymonthday: '',
	byordinal: [],
	season_months: [],
	exclude_dates: '',
	end_mode: 'count',
	count: '12',
	until: '',
};

test( 'daily intervals and finite count remain typed numbers', () => {
	assert.deepEqual( buildWorshipRule( { ...draft, freq: 'DAILY', interval: '10' } ), { freq: 'DAILY', interval: 10, count: 12 } );
	assert.throws( () => buildWorshipRule( { ...draft, freq: 'DAILY', interval: '0' } ) );
	assert.throws( () => buildWorshipRule( { ...draft, count: '101' } ) );
	assert.throws( () => buildWorshipRule( { ...draft, interval: '1.5' } ) );
} );

test( 'weekly multi-day patterns, seasonal months, and exclusions are canonical', () => {
	assert.deepEqual( buildWorshipRule( { ...draft, interval: '2', byweekday: ['7', '3'], season_months: ['12','1'], exclude_dates: '2027-12-26\n2027-01-31', end_mode: 'until', until: '2027-12-31' } ), {
		freq: 'WEEKLY', interval: 2, byweekday: [3,7], season_months: [1,12], exclude_dates: ['2027-01-31','2027-12-26'], until: '2027-12-31',
	} );
	assert.throws( () => buildWorshipRule( { ...draft, byweekday: ['7','7'] } ) );
	assert.throws( () => buildWorshipRule( { ...draft, exclude_dates: '2027-1-3' } ) );
} );

test( 'monthly ordinal combinations are independent and mutually exclusive with month days', () => {
	assert.deepEqual( buildWorshipRule( { ...draft, freq: 'MONTHLY', month_mode: 'ordinal', bymonthday: '15', byordinal: [{ weekday: '7', ordinal: '3' }, { weekday: '4', ordinal: '-1' }, { weekday: '7', ordinal: '1' }] } ), {
		freq: 'MONTHLY', interval: 1, byordinal: [{ weekday: 4, ordinal: -1 }, { weekday: 7, ordinal: 1 }, { weekday: 7, ordinal: 3 }], count: 12,
	} );
	assert.deepEqual( buildWorshipRule( { ...draft, freq: 'MONTHLY', bymonthday: '31, 15' } ), { freq: 'MONTHLY', interval: 1, bymonthday: [15,31], count: 12 } );
	assert.throws( () => buildWorshipRule( { ...draft, freq: 'MONTHLY', month_mode: 'ordinal' } ) );
	assert.throws( () => buildWorshipRule( { ...draft, freq: 'MONTHLY', bymonthday: '32' } ) );
} );

test( 'interval caps follow the chosen unit', () => {
	assert.equal( intervalMaxForFreq( 'DAILY' ), 366 );
	assert.equal( intervalMaxForFreq( 'WEEKLY' ), 52 );
	assert.equal( intervalMaxForFreq( 'MONTHLY' ), 24 );
	assert.equal( intervalMaxForFreq( 'YEARLY' ), 10 );
	assert.equal( intervalMaxForFreq( 'HOURLY' ), null );
	assert.throws( () => buildWorshipRule( { ...draft, freq: 'MONTHLY', interval: '25', bymonthday: '' } ) );
	assert.throws( () => buildWorshipRule( { ...draft, freq: 'YEARLY', interval: '11' } ) );
} );

test( 'weekday and ordinal come from the actual calendar date', () => {
	// 13 December 2026 is the second Sunday of its month.
	assert.deepEqual( weekdayOrdinalForDate( '2026-12-13' ), { weekday: 7, ordinal: 2 } );
	assert.deepEqual( weekdayOrdinalForDate( '2026-12-13T10:30' ), { weekday: 7, ordinal: 2 } );
	assert.deepEqual( weekdayOrdinalForDate( '2027-01-03' ), { weekday: 7, ordinal: 1 } );
	assert.deepEqual( weekdayOrdinalForDate( '2026-12-07' ), { weekday: 1, ordinal: 1 } );
	assert.equal( weekdayOrdinalForDate( '2027-02-30' ), null );
	assert.equal( weekdayOrdinalForDate( '' ), null );
	assert.equal( addCalendarDays( '2026-12-31', 1 ), '2027-01-01' );
	assert.equal( addCalendarDays( '2028-02-28', 1 ), '2028-02-29' );
	assert.equal( addCalendarDays( '2026-03-01', -1 ), '2026-02-28' );
} );

test( 'rule matching mirrors the server pattern defaults', () => {
	const weekly = buildWorshipRule( draft );
	assert.equal( ruleMatchesDate( weekly, '2026-12-13', '2026-12-13' ), true );
	assert.equal( ruleMatchesDate( weekly, '2026-12-13', '2026-12-14' ), false );
	const lastSunday = buildWorshipRule( { ...draft, freq: 'MONTHLY', month_mode: 'ordinal', byordinal: [ { weekday: '7', ordinal: '-1' } ] } );
	assert.equal( ruleMatchesDate( lastSunday, '2026-12-27', '2026-12-27' ), true );
	assert.equal( ruleMatchesDate( lastSunday, '2026-12-27', '2026-12-20' ), false );
	assert.equal( firstMatchingRuleDate( lastSunday, '2026-12-13' ), '2026-12-27' );
} );

test( 'anchor guidance names the first matching date for each mismatch', () => {
	const sunday = { ...draft, start_date: '2026-12-13T10:30', end_date: '2026-12-13T11:30' };
	// Weekly pattern without the anchor weekday.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, byweekday: [ '1' ] } ), { reason: 'weekday', anchor_date: '2026-12-13', first_match: '2026-12-14' } );
	// Ordinal set that misses the anchor's second Sunday.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, freq: 'MONTHLY', month_mode: 'ordinal', byordinal: [ { weekday: '7', ordinal: '1' } ] } ), { reason: 'ordinal', anchor_date: '2026-12-13', first_match: '2027-01-03' } );
	// Month-day list without the anchor day.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, freq: 'MONTHLY', bymonthday: '15' } ), { reason: 'monthday', anchor_date: '2026-12-13', first_match: '2026-12-15' } );
	// Season without the anchor month.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, season_months: [ '1' ] } ), { reason: 'season', anchor_date: '2026-12-13', first_match: '2027-01-03' } );
	// Anchor listed in the exclusions.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, exclude_dates: '2026-12-13' } ), { reason: 'excluded', anchor_date: '2026-12-13', first_match: '2026-12-20' } );
} );

test( 'anchor guidance stays silent for generating rules and hopeless searches', () => {
	const sunday = { ...draft, start_date: '2026-12-13T10:30', end_date: '2026-12-13T11:30' };
	assert.equal( anchorRuleMismatch( sunday ), null );
	assert.equal( anchorRuleMismatch( { ...sunday, freq: 'MONTHLY', month_mode: 'ordinal', byordinal: [ { weekday: '7', ordinal: '2' } ] } ), null );
	assert.equal( anchorRuleMismatch( { ...sunday, freq: 'MONTHLY', bymonthday: '13' } ), null );
	// A yearly pattern blocked by the season has no match within a year.
	assert.deepEqual( anchorRuleMismatch( { ...sunday, freq: 'YEARLY', season_months: [ '2' ] } ), { reason: 'season', anchor_date: '2026-12-13', first_match: null } );
	// An unbuildable draft (no ordinal rows yet) shows no guidance.
	assert.equal( anchorRuleMismatch( { ...sunday, freq: 'MONTHLY', month_mode: 'ordinal', byordinal: [] } ), null );
} );

test( 'catalogue selection uses exact offering and community identities, not access URLs', () => {
	const rows = catalogueOfferingOptions( { groups: [{ communities: [{ id: '42', name: 'Congregation', entries: [{ id: 'regular', type: 'live_meeting', title: 'Sunday worship', schedule: 'Sundays', timezone: 'Europe/Berlin', url: 'https://example.test/secret?pwd=dummy', instructions: '<script>bad</script>' }, { id: 'archive', type: 'recording', title: 'Recording' }, { id: 'bad ID', type: 'live_meeting' }] }] }] }, 'live_meeting' );
	assert.deepEqual( rows, [{ key: '42:regular', entity_id: 42, offering_id: 'regular', community: 'Congregation', title: 'Sunday worship', schedule: 'Sundays', timezone: 'Europe/Berlin' }] );
} );

test( 'publishing is quiet, requires verified local endpoints and does not invent an access URL', () => {
	const selected = [{ entity_id: 42, offering_id: 'regular' }, { entity_id: 2, offering_id: 'shared' }];
	const result = worshipSeriesPayload( draft, selected, 5 );
	assert.equal( result.start_date, '2027-01-03 10:30:00' );
	assert.equal( result.end_date, '2027-01-03 11:30:00' );
	assert.deepEqual( result.worship_links, [selected[1], selected[0]] );
	assert.deepEqual( result.notification_policy, { announcements: 'suppress', reminders: 'suppress' } );
	assert.equal( result.is_recurring, true );
	assert.equal( result.login_not_required, false );
	assert.equal( result.online_link, undefined );
	assert.equal( result.idempotency_key, undefined );
	assert.equal( result.recurrence_type, undefined );
	assert.throws( () => worshipSeriesPayload( { ...draft, end_date: '' }, selected, 5 ) );
	assert.throws( () => worshipSeriesPayload( { ...draft, start_date: '2027-01-03T10:30Z' }, selected, 5 ) );
	assert.throws( () => worshipSeriesPayload( draft, [], 5 ) );
} );


const managedEvent = {
	recurrence_id: 'rec-example',
	worship_series_managed: true,
	worship_series_locked: true,
	worship_series: {
		recurrence_id: 'rec-example',
		revision: 2,
		zone: 'Europe/Berlin',
		first_start_local: '2027-01-03 10:30:00',
		first_end_local: '2027-01-03 11:30:00',
		rule: { freq: 'WEEKLY', interval: 1, count: 12 },
		slots: [
			{ local_date: '2027-01-03', event_id: 20, cancelled: false },
			{ local_date: '2027-01-10', event_id: 21, cancelled: true },
		],
		latest_revision: {
			effective_from: '2027-01-03', zone: 'Europe/Berlin',
			first_start_local: '2027-01-03 11:30:00', first_end_local: '2027-01-03 12:30:00',
			rule: { freq: 'WEEKLY', interval: 2, count: 6 },
		},
	},
};
const revisionContext = revisionSeriesContext( managedEvent );
const revisionDraft = { ...draft, effective_from: '2027-01-03', count: '2', start_date: '2027-01-03T11:30', end_date: '2027-01-03T12:30' };

test( 'revision editor requires staff-managed identity and uses the latest reviewed schedule', () => {
	assert.equal( revisionContext.revision, 2 );
	assert.equal( revisionContext.schedule.rule.interval, 2 );
	assert.equal( revisionSeriesContext( { ...managedEvent, worship_series_managed: false } ), null );
	assert.equal( revisionSeriesContext( { ...managedEvent, recurrence_id: 'rec-other' } ), null );
	assert.equal( revisionSeriesContext( { ...managedEvent, worship_series: { ...managedEvent.worship_series, revision: 0 } } ), null );
} );

test( 'revision payload is closed, keeps original zone and requires explicit addition details', () => {
	const payload = worshipRevisionPayload( revisionDraft, [], revisionContext );
	assert.deepEqual( payload, {
		expected_revision: 2, effective_from: '2027-01-03',
		replacement: { rule: { freq: 'WEEKLY', interval: 1, count: 2 }, first_start_local: '2027-01-03 11:30:00', first_end_local: '2027-01-03 12:30:00' },
	} );
	assert.throws( () => worshipRevisionPayload( { ...revisionDraft, event_timezone: 'UTC' }, [], revisionContext ) );
	assert.throws( () => worshipRevisionPayload( { ...revisionDraft, effective_from: '2027-01-04' }, [], revisionContext ) );
	assert.throws( () => worshipRevisionPayload( { ...revisionDraft, include_additions: 'on' }, [], revisionContext ) );
	const withTemplate = worshipRevisionPayload( {
		...revisionDraft, include_additions: 'on', content_language: 'de', organiser_detail: 'Local Group',
	}, [{ entity_id: 10, offering_id: 'live' }], revisionContext );
	assert.deepEqual( withTemplate.new_slot_template, {
		title: draft.title, description: draft.description, organiser_type: draft.organiser_type,
		organiser_detail: 'Local Group', content_language: 'de',
		worship_links: [{ entity_id: 10, offering_id: 'live' }],
	} );
} );

test( 'revision preview and receipt must describe the reviewed series, dates and exact fingerprint', () => {
	const payload = worshipRevisionPayload( revisionDraft, [], revisionContext );
	const preview = {
		recurrence_id: 'rec-example', revision: 2, zone: 'Europe/Berlin', effective_from: '2027-01-03',
		preview_fingerprint: 'sha256:' + 'a'.repeat(64), checked: { complete: true },
		can_apply: true, blocker: null, blockers: [], addition_template: null,
		counts: { keep: 0, update_time: 1, preserve_exception: 0, cancel: 0, add: 0, keep_cancelled: 1, total: 2, resulting_slots: 2 },
		actions: [
			{ action: 'update_time', local_date: '2027-01-03', event_id: 20,
				before_start_utc: '2027-01-03 09:30:00', before_end_utc: '2027-01-03 10:30:00',
				after_start_utc: '2027-01-03 10:30:00', after_end_utc: '2027-01-03 11:30:00' },
			{ action: 'keep_cancelled', local_date: '2027-01-10', event_id: 21 },
		],
	};
	assert.equal( validRevisionPreview( preview, revisionContext, payload ), true );
	assert.equal( validRevisionPreview( { ...preview, revision: 1 }, revisionContext, payload ), false );
	assert.equal( validRevisionPreview( { ...preview, actions: [...preview.actions].reverse() }, revisionContext, payload ), false );
	assert.equal( validRevisionPreview( { ...preview, blockers: [{ code: 'blocked' }] }, revisionContext, payload ), false );
	const receipt = { applied: true, recurrence_id: 'rec-example', previous_revision: 2, revision: 3,
		preview_fingerprint: preview.preview_fingerprint, notifications_sent: false, event_ids: [20, 21] };
	assert.equal( confirmedRevisionReceipt( receipt, revisionContext, preview ), true );
	assert.equal( confirmedRevisionReceipt( { ...receipt, preview_fingerprint: 'sha256:' + 'b'.repeat(64) }, revisionContext, preview ), false );
	assert.equal( confirmedRevisionReceipt( { ...receipt, event_ids: [20, 20] }, revisionContext, preview ), false );
} );
