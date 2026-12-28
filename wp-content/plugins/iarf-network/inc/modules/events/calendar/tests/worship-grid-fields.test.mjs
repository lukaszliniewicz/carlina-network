import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const read = ( relative ) =>
	fs.readFileSync( path.join( root, relative ), 'utf8' );

async function loadWorshipQuery() {
	const source = read( 'src/js/modules/worship-query.js' ).replace(
		/^import[^\n]*from '\.\/i18n';\n/gm,
		''
	);
	const stub = [
		'const __ = ( text ) => text;',
		'const _n = ( single, plural, count ) => ( Number( count ) === 1 ? single : plural );',
		'const _nx = ( single, plural, count ) => _n( single, plural, count );',
		'const _x = ( text ) => text;',
		'const sprintf = ( format, ...args ) => {',
		'	let next = 0;',
		'	return String( format ).replace( /%(\\d+\\$)?([sd])/g, ( match, position, type ) => {',
		'		const value = position ? args[ Number.parseInt( position, 10 ) - 1 ] : args[ next++ ];',
		"		return type === 'd' ? String( Number.parseInt( value, 10 ) ) : String( value );",
		'	} );',
		'};',
	].join( '\n' );
	const encoded = Buffer.from( `${ stub }\n${ source }`, 'utf8' ).toString(
		'base64'
	);
	return import( `data:text/javascript;base64,${ encoded }` );
}

const EXPECTED_GRID_FIELDS = [
	'id',
	'title',
	'event_type',
	'event_url',
	'use_override_link',
	'override_link',
	'start_date',
	'end_date',
	'all_day',
	'event_timezone',
	'sessions',
];

test( 'the worship grid field list is exactly the drawn fields', async () => {
	const mod = await loadWorshipQuery();
	assert.deepEqual( [ ...mod.WORSHIP_GRID_FIELDS ], EXPECTED_GRID_FIELDS );
} );

test( 'only the embedded worship grid asks for the grid fields', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	assert.match( calendar, /WORSHIP_GRID_FIELDS,\n/ );
	const assignment = calendar.indexOf(
		'filters._fields = WORSHIP_GRID_FIELDS.join'
	);
	assert.notEqual( assignment, -1 );
	// The assignment sits inside the embedded-worship guard, before the
	// paginated fetch, and the general calendar path never sets _fields.
	assert.match(
		calendar.slice( 0, assignment ),
		/if \( isEmbeddedWorship \) \{\s*\n\s*\/\/ The grid draws only these fields/
	);
	assert.ok(
		assignment < calendar.indexOf( 'paginateEvents(' ),
		'_fields must be added before paginateEvents runs'
	);
	assert.equal( calendar.match( /filters\._fields =/g ).length, 1 );
} );

test( 'only the lean worship grid asks for 500 a page', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	// The server allows per_page 500 only for the lean grid request
	// (preset worship with only grid _fields); the general calendar
	// keeps 100, and pagination concurrency is unchanged.
	assert.match(
		calendar,
		/perPage: isEmbeddedWorship \? 500 : 100,\s*\n\s*maximumPerPage: isEmbeddedWorship \? 500 : 100,/
	);
	assert.match( calendar, /maxPages: 50,/ );
	assert.doesNotMatch( calendar, /perPage: 500,/ );
} );

test( 'paginateEvents passes a 500 page size through', async () => {
	const mod = await loadWorshipQuery();
	const sizes = [ 500, 500, 5 ];
	const requested = [];
	const result = await mod.paginateEvents(
		async ( query ) => {
			requested.push( [ query.page, query.per_page ] );
			return Array.from(
				{ length: sizes[ query.page - 1 ] ?? 0 },
				() => ( {} )
			);
		},
		{ preset: 'worship' },
		{ perPage: 500, maximumPerPage: 500, maxPages: 10 }
	);
	assert.equal( result.events.length, 1005 );
	assert.equal( result.truncated, false );
	assert.equal( result.pages, 3 );
	assert.deepEqual( requested[ 0 ], [ 1, 500 ] );
	assert.ok(
		requested.every( ( [ , perPage ] ) => perPage === 500 ),
		'every page asks for 500'
	);

	// Without the explicit allowance a caller stays at the usual cap.
	const clamped = [];
	await mod.paginateEvents(
		async ( query ) => {
			clamped.push( query.per_page );
			return [];
		},
		{},
		{ perPage: 500, maxPages: 10 }
	);
	assert.deepEqual( clamped, [ 100 ] );
} );

test( 'lean grid items are marked and never rendered as complete events', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	assert.match( calendar, /state\.events = events;/ );
	assert.match( calendar, /gridEvent\._iarfCalGridLean = true;/ );

	const details = read( 'src/js/modules/event-details.js' );
	assert.match(
		details,
		/if \( event\?\._iarfCalGridLean \) \{\s*\n\s*event = null;/
	);
	assert.match( details, /event = await api\.getEvent\( eventId \);/ );
	// The fetched full event replaces the lean cache entry so the share and
	// notification readers of state.events see complete data.
	assert.match( details, /state\.events\[ cachedIndex \] = event;/ );
	assert.match( details, /event = await fetchFullEvent\( eventId \);/ );
} );

test( 'the share and notification modals fetch a lean grid item in full', () => {
	// The grid can make a fetched event lean again when it re-renders (a
	// time-zone change from the open details modal does), so the modals check.
	const main = read( 'src/js/main.js' );
	assert.match(
		main,
		/async eventForModal\( eventId \) \{[\s\S]*?if \( ! event\?\._iarfCalGridLean \) \{\s*\n\s*return event;[\s\S]*?return await fetchFullEvent\( eventId \);/
	);
	for ( const modal of [ 'openNotificationModal', 'openShareModal' ] ) {
		assert.match(
			main,
			new RegExp(
				`async ${ modal }\\( eventId \\) \\{\\s*\\n\\s*const event = await this\\.eventForModal\\( eventId \\);`
			),
			`${ modal } must go through eventForModal`
		);
	}
} );

test( 'the grid mapper reads only the fields the grid asks for', async () => {
	// A lean item has only the grid fields: a mapper that read another one
	// (event.status, say) would get undefined on the worship grid and pass
	// every other test.
	const { WORSHIP_GRID_FIELDS } = await loadWorshipQuery();
	const mapper = read( 'src/js/modules/views/calendar-occurrences.js' );
	assert.doesNotMatch(
		mapper,
		/\} = (event|occurrence)\b|\b(event|occurrence)\[/,
		'read fields with dots so this test sees them'
	);
	const reads = new Set(
		[ ...mapper.matchAll( /\b(?:event|occurrence)\.([a-z_]+)/g ) ].map(
			( match ) => match[ 1 ]
		)
	);
	assert.ok( reads.size >= 8, 'the mapper reads were found' );
	for ( const field of reads ) {
		assert.ok(
			WORSHIP_GRID_FIELDS.includes( field ),
			`the mapper reads ${ field }, which the worship grid does not ask for`
		);
	}
} );

test( 'a dense day opens the list without FullCalendar moving month', () => {
	// A view name makes FullCalendar zoom to the clicked day's month first, so
	// a padding day would fetch the next or previous month for nothing.
	const calendar = read( 'src/js/modules/views/calendar.js' );
	const handler = calendar.slice(
		calendar.indexOf( 'moreLinkClick( info ) {' )
	);
	assert.match( handler, /^[\s\S]*?\}, 0 \);\s*\n\s*return true;/ );
	assert.doesNotMatch(
		handler.slice( 0, handler.indexOf( 'return true;' ) ),
		/return info\.view\.type/
	);
} );
