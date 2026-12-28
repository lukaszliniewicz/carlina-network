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
	// WordPress's untranslated catalogue returns the source text.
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

/**
 * The App slice that applies an embed payload's runtime config, with only the
 * host window and the shared calendar state injected.
 *
 * @param {Object} window Host window stand-in.
 * @param {Object} state  Calendar state stand-in.
 * @return {Object} App with applyRuntimeConfig().
 */
function loadRuntimeConfigApp( window, state ) {
	const source = read( 'src/js/main.js' );
	const slice = source.slice(
		source.indexOf( 'const getOrganiserTypeLabel' ),
		source.indexOf( 'function resolveCalendarContainer' )
	);
	// The App literal binds a few helpers eagerly; only the config path runs.
	const utils = new Proxy( {}, { get: () => () => {} } );
	return new Function(
		'window',
		'state',
		'utils',
		`${ slice }\nreturn App;`
	)( window, state, utils );
}

test( 'worship queries preserve the immutable preset and map shared filters', async () => {
	const mod = await loadWorshipQuery();
	const query = mod.buildEventQuery( {
		preset: 'worship',
		worship: {
			filters: {
				search: ' evening ',
				type: 'recording',
				region: 'europe',
				country: 'gb',
				language: 'EN',
				organisation: '12',
				community: '34',
				offering: 'sunday-service',
			},
		},
		native: {
			search: 'native search',
			categories: [ 5 ],
			organisers: [ 'Service' ],
		},
		extra: { per_page: 100, page: 2, upcoming: true },
	} );

	assert.equal( query.preset, 'worship' );
	assert.equal( query.worship_search, 'evening' );
	assert.equal( query.worship_type, 'recording' );
	assert.equal( query.worship_region, 'europe' );
	assert.equal( query.worship_country, 'GB' );
	assert.equal( query.worship_language, 'en' );
	assert.equal( query.worship_organisation, '12' );
	assert.equal( query.worship_community, '34' );
	assert.equal( query.worship_offering, 'sunday-service' );
	assert.equal( query.per_page, 100 );
	assert.equal( query.page, 2 );
	assert.equal( query.upcoming, true );
	assert.equal( 'categories' in query, false );
	assert.equal( 'organisers' in query, false );
	assert.equal( 'search' in query, false );
} );

test( 'shared filter sanitization cannot supply a preset or native scope', async () => {
	const mod = await loadWorshipQuery();
	const filters = mod.sanitizeWorshipFilters( {
		preset: '',
		categories: [ 5 ],
		organisers: [ 'Service' ],
		search: '  quiet  ',
		country: 'gb',
		language: 'EN',
		community: '0',
		offering: 'service',
		type: 'not-a-type',
	} );

	assert.deepEqual( filters, {
		search: 'quiet',
		type: '',
		region: '',
		country: 'GB',
		language: 'en',
		organisation: '',
		community: '',
		offering: '',
	} );
	assert.equal( 'preset' in filters, false );
} );

test( 'worship state rejects invalid dates, modes and timezones', async () => {
	const mod = await loadWorshipQuery();
	assert.deepEqual(
		mod.mergeWorshipState(
			{ date: '', mode: 'calendar', timezone: 'browser_detected' },
			{ date: '2026-02-30', mode: 'cards', timezone: 'Nope/Zone' },
			[ 'Europe/London' ]
		),
		{ date: '', mode: 'calendar', timezone: 'browser_detected' }
	);

	assert.deepEqual(
		mod.mergeWorshipState(
			{ date: '', mode: 'calendar', timezone: 'browser_detected' },
			{ date: '2026-11-29', mode: 'list', timezone: 'Europe/London' },
			[ 'Europe/London' ]
		),
		{ date: '2026-11-29', mode: 'list', timezone: 'Europe/London' }
	);
} );

test( 'date windows use the inclusive REST boundary and complete window', async () => {
	const mod = await loadWorshipQuery();
	assert.equal( mod.inclusiveEndDate( '2026-12-01' ), '2026-11-30' );
	assert.equal( mod.inclusiveEndDate( 'not-a-date' ), '' );

	const filters = mod.dateWindowFilters( {
		startStr: '2026-11-29T00:00:00',
		endStr: '2027-01-03T00:00:00',
	} );
	assert.equal( filters.start_date_after, '2026-11-29' );
	assert.equal( filters.start_date_before, '2027-01-02' );
	assert.equal( filters.per_page, 100 );
	assert.equal( filters.upcoming, null );
} );

test( 'grid date bounds preserve events across east, west and DST offsets', async () => {
	const mod = await loadWorshipQuery();
	const cases = [
		[
			'2026-11-01T00:00:00+14:00',
			'2026-12-01T00:00:00+14:00',
			'2026-10-31',
			'2026-11-30',
		],
		[
			'2026-11-01T00:00:00-12:00',
			'2026-12-01T00:00:00-12:00',
			'2026-11-01',
			'2026-12-01',
		],
		[
			'2026-10-25T00:00:00+02:00',
			'2026-11-01T00:00:00+01:00',
			'2026-10-24',
			'2026-10-31',
		],
		[
			'2026-11-01T00:00:00Z',
			'2026-12-01T00:00:00Z',
			'2026-11-01',
			'2026-11-30',
		],
	];
	for ( const [ startStr, endStr, after, before ] of cases ) {
		const filters = mod.dateWindowFilters( { startStr, endStr } );
		assert.equal( filters.start_date_after, after );
		assert.equal( filters.start_date_before, before );
		// The first and final visible instants remain inside the queried UTC days.
		assert.ok(
			Date.parse( after + 'T00:00:00Z' ) <= Date.parse( startStr )
		);
		assert.ok(
			Date.parse( before + 'T23:59:59.999Z' ) >= Date.parse( endStr ) - 1
		);
	}
} );

test( 'original-time and all-day grids cover host dates in opposite timezones', async () => {
	const mod = await loadWorshipQuery();
	for ( const options of [ { eventLocal: true }, { includeAllDay: true } ] ) {
		const filters = mod.dateWindowFilters(
			{
				startStr: '2026-11-01T00:00:00-12:00',
				endStr: '2026-12-01T00:00:00-12:00',
			},
			options
		);
		assert.equal( filters.start_date_after, '2026-10-31' );
		assert.equal( filters.start_date_before, '2026-12-01' );
		// 00:00 on Nov 1 in UTC+14 belongs to Oct 31 in storage.
		assert.ok(
			'2026-10-31T10:00:00Z' >= filters.start_date_after + 'T00:00:00Z'
		);
		// 23:30 on Nov 30 in UTC-12 belongs to Dec 1 in storage.
		assert.ok(
			'2026-12-01T11:30:00Z' <= filters.start_date_before + 'T23:59:59Z'
		);
	}
	assert.deepEqual(
		mod.dateWindowFilters( {
			startStr: '2026-02-30T00:00:00Z',
			endStr: 'not-a-date',
		} ),
		{ per_page: 100, upcoming: null }
	);
} );

test( 'pagination collects every full page and reports a bounded cap', async () => {
	const mod = await loadWorshipQuery();
	const pages = [ 100, 100, 5 ];
	let calls = 0;
	const result = await mod.paginateEvents(
		async () => Array.from( { length: pages[ calls++ ] }, () => ( {} ) ),
		{ preset: 'worship' },
		{ perPage: 100, maxPages: 10 }
	);
	assert.equal( result.events.length, 205 );
	assert.equal( result.truncated, false );
	assert.equal( result.pages, 3 );
	// Page 1 alone, then pages 2 to 5 together; 4 and 5 come back empty.
	assert.equal( calls, 5 );

	let boundedCalls = 0;
	const bounded = await mod.paginateEvents(
		async () => {
			boundedCalls++;
			return Array.from( { length: 100 }, () => ( {} ) );
		},
		{},
		{ perPage: 100, maxPages: 3 }
	);
	assert.equal( bounded.events.length, 300 );
	assert.equal( bounded.truncated, true );
	assert.equal( bounded.pages, 3 );
	assert.equal( boundedCalls, 3 );
} );

test( 'pagination fetches later pages together and keeps their order', async () => {
	const mod = await loadWorshipQuery();
	const sizes = [ ...Array( 14 ).fill( 100 ), 37 ];
	let inFlight = 0;
	let maxInFlight = 0;
	const requested = [];
	const result = await mod.paginateEvents(
		async ( query ) => {
			requested.push( query.page );
			inFlight++;
			maxInFlight = Math.max( maxInFlight, inFlight );
			// Later pages answer first, so order must come from the page number.
			await new Promise( ( resolve ) =>
				setTimeout( resolve, 40 - ( query.page % 4 ) * 10 )
			);
			inFlight--;
			const size = sizes[ query.page - 1 ] ?? 0;
			return Array.from( { length: size }, ( _, i ) => ( {
				page: query.page,
				i,
			} ) );
		},
		{ preset: 'worship' },
		{ perPage: 100, maxPages: 50 }
	);
	assert.equal( result.events.length, 1437 );
	assert.equal( result.pages, 15 );
	assert.equal( result.truncated, false );
	assert.equal( maxInFlight, 4 );
	assert.deepEqual( requested.slice( 0, 1 ), [ 1 ] );
	assert.equal( requested.length, 17 ); // 1, then 2-5, 6-9, 10-13, 14-17
	const order = result.events.map( ( e ) => e.page * 1000 + e.i );
	assert.deepEqual(
		order,
		[ ...order ].sort( ( x, y ) => x - y )
	);
} );

test( 'pagination asks once for a small result and stops a stale one', async () => {
	const mod = await loadWorshipQuery();
	let calls = 0;
	const small = await mod.paginateEvents(
		async () => {
			calls++;
			return [ {}, {} ];
		},
		{},
		{ perPage: 100 }
	);
	assert.equal( small.events.length, 2 );
	assert.equal( calls, 1 );

	let current = true;
	await assert.rejects(
		mod.paginateEvents(
			async () => {
				current = false;
				return Array.from( { length: 100 }, () => ( {} ) );
			},
			{},
			{ perPage: 100, isCurrent: () => current }
		),
		( error ) => error.code === 'iarf_cal_stale'
	);
} );

test( 'latest request gate aborts and ignores stale responses', async () => {
	const mod = await loadWorshipQuery();
	const gate = mod.createRequestGate();
	const first = gate.begin();
	assert.equal( gate.isCurrent( first ), true );

	const second = gate.begin();
	assert.equal( first.signal.aborted, true );
	assert.equal( gate.isCurrent( first ), false );
	assert.equal( gate.isCurrent( second ), true );

	gate.cancel();
	assert.equal( second.signal.aborted, true );
	assert.equal( gate.isCurrent( second ), false );
} );

test( 'other modes keep the previous native query shape', async () => {
	const mod = await loadWorshipQuery();
	const native = mod.buildEventQuery( {
		preset: '',
		native: {
			categories: [ 5 ],
			organisers: [ 'IARF' ],
			search: 'lecture',
			upcoming: true,
		},
		extra: { per_page: 50, page: 1 },
	} );
	assert.equal( 'preset' in native, false );
	assert.deepEqual( native.categories, [ 5 ] );
	assert.deepEqual( native.organisers, [ 'IARF' ] );
	assert.equal( native.search, 'lecture' );
	assert.equal( native.upcoming, true );

	const general = mod.buildEventQuery( {
		preset: 'general',
		native: { categories: [ 5 ], organisers: [ 'IARF' ] },
		extra: { page: 1 },
	} );
	assert.equal( general.preset, 'general' );
	assert.deepEqual( general.categories, [ 5 ] );
	assert.equal(
		Object.keys( general ).some( ( key ) => key.startsWith( 'worship_' ) ),
		false
	);
	assert.equal( 'Service' in general, false );

	const windowed = mod.buildEventQuery( {
		preset: 'general',
		native: { categories: [ 5 ], upcoming: true },
		extra: mod.dateWindowFilters( {
			startStr: '2026-11-01',
			endStr: '2026-12-01',
		} ),
	} );
	assert.equal( 'upcoming' in windowed, false );
	assert.equal( windowed.start_date_after, '2026-11-01' );
	assert.equal( windowed.start_date_before, '2026-11-30' );
} );

test( 'embedded payload returns local assets without enqueuing or inline scripts', () => {
	const payload = read( 'includes/class-iarf-cal-worship-embed.php' );
	assert.match( payload, /class IARF_Cal_Worship_Embed/ );
	assert.match(
		payload,
		/public static function payload\( \$filters = array\(\) \)/
	);
	assert.match( payload, /'view'\s*=>\s*'calendar'/ );
	assert.match( payload, /'styles'\s*=>/ );
	assert.match( payload, /'scripts'\s*=>/ );
	assert.match(
		payload,
		/IARF_CAL_PLUGIN_DIR \. 'build\/index\.asset\.php'/
	);
	assert.match( payload, /build\/index\.js/ );
	assert.doesNotMatch( payload, /wp_enqueue_(?:script|style)\(/ );
	assert.doesNotMatch( payload, /<script\b/i );
	assert.doesNotMatch( payload, /<iframe\b/i );
	assert.doesNotMatch(
		payload,
		/can_moderate|admin_of_groups|prefill_email|auto_open_subscribe/
	);
} );

test( 'embedded runtime config registers the Jed catalogue without storing it', () => {
	const calls = [];
	const window = {
		iarf_cal_data: { rest_url: 'https://iarf.test/wp-json/iarf-cal/v1/' },
		wp: {
			i18n: {
				setLocaleData( data, domain ) {
					calls.push( [ data, domain ] );
				},
			},
		},
	};
	const state = { timezones: [], locale: 'en-US', designOptions: {} };
	const app = loadRuntimeConfigApp( window, state );
	const catalogue = {
		'': { domain: 'iarf-network', lang: 'pl_PL' },
		'Saving...': [ 'Zapisywanie...' ],
	};

	app.applyRuntimeConfig( {
		locale: 'pl_PL',
		i18n: catalogue,
		timezones: [ 'Europe/Warsaw' ],
	} );

	assert.deepEqual( calls, [ [ catalogue, 'iarf-network' ] ] );
	assert.equal( 'i18n' in window.iarf_cal_data, false );
	assert.equal( state.locale, 'pl_PL' );
	assert.deepEqual( state.timezones, [ 'Europe/Warsaw' ] );
} );

test( 'native display defers embedded init and answers only homepage/default with general', () => {
	const display = read( 'includes/class-iarf-cal-display.php' );
	assert.match( display, /'preset'\s*=>\s*''/ );
	assert.match( display, /'embedded'\s*=>\s*false/ );
	assert.match( display, /function resolve_public_preset/ );
	assert.match( display, /is_front_page\(\)/ );
	assert.match( display, /is_page\(\$default_page_id\)/ );
	assert.match( display, /return 'general';/ );
	assert.match( display, /data-iarf-cal-defer-init="1"/ );
	assert.match( display, /data-iarf-cal-embedded=/ );
	assert.match( display, /data-worship-directory-link/ );
	assert.match( display, /catalogue_url/ );
	assert.doesNotMatch( display, /data-worship-catalogue-link/ );
} );

test( 'embedded markup hides duplicate controls but keeps view, date and timezone', () => {
	const display = read( 'includes/class-iarf-cal-display.php' );
	assert.match( display, /if \(!\$atts\['embedded'\]\): \?>/ );
	assert.match( display, /iarf-cal-embedded-timezone/ );
	assert.match( display, /data-iarf-cal-timezone-indicator/ );
	assert.match( display, /iarf-cal-view-selector/ );
	assert.match( display, /data-iarf-cal-status/ );
	assert.match(
		display,
		/if \(!\$atts\['embedded'\]\) \{ \$this->render_subscribe_modal\(\); \}/
	);
	assert.match(
		display,
		/if \(!\$atts\['embedded'\]\) \{ \$this->render_notification_modal\(\); \}/
	);
} );

test( 'main exposes exactly one lazily mounted native App API', () => {
	const main = read( 'src/js/main.js' );
	assert.match( main, /mount\( container, options = \{\} \)/ );
	assert.match( main, /setWorshipFilters\( filters \)/ );
	assert.match( main, /setWorshipState\( patch = \{\} \)/ );
	assert.match( main, /getWorshipState\(\)/ );
	assert.match( main, /:not\(\[data-iarf-cal-defer-init\]\)/ );
	assert.match( main, /eventLoadController\.abort\(\)/ );
	assert.match( main, /new CustomEvent\( 'iarf:calendar-state'/ );
	assert.match( main, /detail,\s*\n\s*bubbles: true/ );
	assert.match(
		main,
		/if \( this\.initialized \) \{\s*\n\s*return this\.publicHandle;/
	);
	assert.doesNotMatch( main, /new IARFCalendar|createApp\(/ );
} );

test( 'calendar fetches the visible window with bounded pagination and stale protection', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	assert.match( calendar, /dateWindowFilters\(\s*fetchInfo(?:\s*,|\s*\))/ );
	assert.match( calendar, /paginateEvents\(/ );
	assert.match( calendar, /createRequestGate\(\)/ );
	assert.match( calendar, /eventsGate\.begin\(\)/ );
	assert.match( calendar, /eventsGate\.isCurrent\( token \)/ );
	assert.match( calendar, /state\.worship\.truncated = result\.truncated/ );
	assert.match( calendar, /iarf-cal-dates-set/ );
	assert.match( calendar, /export function setVisibleDate/ );
} );

test( 'a dense worship day opens the list from that day', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	const main = read( 'src/js/main.js' );
	assert.match( calendar, /moreLinkClick\( info \)/ );
	assert.match( calendar, /'iarf-cal-open-day-list'/ );
	assert.match(
		main,
		/addEventListener\( 'iarf-cal-open-day-list', \( event \) =>\s*\n\s*this\.openDayList\( event\?\.detail\?\.date \)/
	);
	const openDayList = main.slice(
		main.indexOf( '\topenDayList( date ) {' ),
		main.indexOf( '\thandleCalendarDatesSet( event ) {' )
	);
	assert.match( openDayList, /state\.embedded && state\.preset === 'worship'/ );
	assert.match( openDayList, /state\.worship\.state\.date = date;/ );
	assert.match( openDayList, /this\.switchView\( 'list' \);/ );
} );

test( 'subscription controls are absent in embedded worship while save/share remain', () => {
	const cards = read( 'src/js/modules/views/cards.js' );
	const list = read( 'src/js/modules/views/list.js' );
	const carousel = read( 'src/js/modules/views/carousel.js' );
	const details = read( 'src/js/modules/event-details.js' );
	for ( const source of [ cards, list, carousel, details ] ) {
		assert.match( source, /notificationsAllowed\(/ );
		assert.match( source, /renderSaveEventButton/ );
	}
	assert.match( details, /iarf-cal-share-btn/ );
	assert.match(
		details,
		/! state\.embedded && window\.iarf_cal_data\.default_page_url/
	);
} );

test( 'effective occurrence language override is preferred over offering languages', async () => {
	const mod = await loadWorshipQuery();
	assert.deepEqual(
		mod.effectiveWorshipLanguages( {
			languages: null,
			offering_languages: [ 'en' ],
		} ),
		{ languages: [ 'EN' ], unknown: false }
	);
	assert.deepEqual(
		mod.effectiveWorshipLanguages( {
			languages: [],
			offering_languages: [ 'en' ],
		} ),
		{ languages: [], unknown: true }
	);
	assert.deepEqual(
		mod.effectiveWorshipLanguages( {
			languages: [ 'de', 'fr' ],
			offering_languages: [ 'en' ],
		} ),
		{ languages: [ 'DE', 'FR' ], unknown: false }
	);
} );

test( 'event details name languages and countries as the server does', async () => {
	const mod = await loadWorshipQuery();
	assert.equal( mod.worshipLanguageName( 'EN', 'en' ), 'English' );
	assert.equal( mod.worshipLanguageName( 'nl', 'en-GB' ), 'Dutch' );
	assert.equal( mod.worshipLanguageName( 'de', 'de-DE-formal' ), 'Deutsch' );
	assert.equal( mod.worshipLanguageName( 'xx', 'en' ), 'XX' );
	assert.equal(
		mod.worshipCountryName( { country: 'GB' }, 'en' ),
		'United Kingdom'
	);
	assert.equal(
		mod.worshipCountryName(
			{ country: 'GB', country_name: 'Great Britain' },
			'en'
		),
		'Great Britain'
	);
	assert.equal( mod.worshipCountryName( { country: '' }, 'en' ), '' );
	assert.equal( mod.worshipCountryName( null, 'en' ), '' );

	const details = read( 'src/js/modules/event-details.js' );
	assert.match( details, /worshipLanguageName\( language, pageLocale \)/ );
	assert.match( details, /worshipCountryName\( link, pageLocale \)/ );
	assert.doesNotMatch( details, /link\.region/ );
} );

test( 'event details render the backend public projection without guessing', () => {
	const details = read( 'src/js/modules/event-details.js' );
	const display = read( 'includes/class-iarf-cal-display.php' );
	assert.match( details, /eventData\.worship_links/ );
	assert.match( details, /effectiveWorshipLanguages/ );
	assert.match( details, /link\.catalogue_url/ );
	assert.match( details, /data-worship-directory-link/ );
	assert.match( details, /data-worship-offering-id/ );
	assert.match( details, /View in the online worship directory/ );
	assert.match( display, /array_key_exists\('languages',\s*\$link\)/ );
	assert.match( display, /offering_languages/ );
	assert.match( display, /Language not specified/ );
} );

test( 'embedded timezone indicator is single, explicit and keeps the original zone', () => {
	const display = read( 'includes/class-iarf-cal-display.php' );
	assert.match( display, /data-iarf-cal-timezone-indicator/ );
	assert.match( display, /Change timezone/ );
	assert.match( display, /View original time/ );
	assert.match( display, /iarf-cal-tz-switch-link/ );
} );

test( 'embedded worship hides the unsupported cards view control', () => {
	const scss = read( 'src/scss/partials/_worship-embed.scss' );
	assert.match(
		scss,
		/\.iarf-cal-container\[data-iarf-cal-embedded="1"\]\s*\{[\s\S]*\.iarf-cal-view-btn\[data-view="cards"\]\s*\{\s*display:\s*none !important;/
	);
} );

test( 'embedded dark Calendar maps native grid surfaces to IARF tokens', () => {
	const scss = read( 'src/scss/partials/_worship-embed.scss' );
	assert.match(
		scss,
		/data-iarf-cal-embedded="1"\]\[data-iarf-cal-preset="worship"\]/
	);
	assert.match( scss, /--fc-classic-background:\s*var\(--color-white\)/ );
	assert.match( scss, /--fc-classic-border:\s*var\(--color-border\)/ );
	assert.match( scss, /--fc-classic-foreground:\s*var\(--color-text\)/ );
	assert.match( scss, /\.fc \.fc-daygrid-day/ );
	assert.match( scss, /\.iarf-fc-event-main\s*\{/ );
	assert.match(
		scss,
		/--fc-event-contrast-color,\s*var\(--color-text-on-primary\)/
	);
	assert.match(
		scss,
		/\.iarf-fc-event-main \.iarf-fc-event-time,\s*\.iarf-fc-event-main \.iarf-fc-event-title/
	);
} );

test( 'embedded worship keeps the native event modal on mobile', () => {
	const main = read( 'src/js/main.js' );
	assert.match(
		main,
		/const isEmbeddedWorship =\s*state\.embedded && state\.preset === 'worship';/
	);
	assert.match(
		main,
		/window\.innerWidth <= 768 &&\s*event\?\.event_url &&\s*! isEmbeddedWorship/
	);
	assert.match( main, /showEventDetails\( eventId \)/ );
} );

test( 'calendar uses a civil month anchor and callback-style events', () => {
	const calendar = read( 'src/js/modules/views/calendar.js' );
	const main = read( 'src/js/main.js' );

	// A date-only civil anchor avoids a November Date instant becoming October
	// when FullCalendar is reconfigured to UTC or another zone.
	assert.match( calendar, /function monthAnchor\( date \)/ );
	assert.match( calendar, /state\.currentMonthAnchor/ );
	assert.match(
		calendar,
		/initialDate:\s*state\.currentMonthAnchor \|\| monthAnchor\( state\.currentMonth \)/
	);
	assert.match(
		calendar,
		/formatIso\( dateInfo\.view\.currentStart, true \)/
	);
	assert.match( calendar, /gotoDate\( anchor \)/ );
	assert.match( main, /state\.currentMonthAnchor =/ );

	// Callback-style outer function with an internal async IIFE. Returning a
	// Promise alongside success/failure callbacks lets FullCalendar read
	// undefined as an event array after a stale/abort path.
	assert.doesNotMatch( calendar, /async events\(/ );
	assert.match(
		calendar,
		/events\( fetchInfo, successCallback, failureCallback \)/
	);
	assert.match( calendar, /\( async \(\) => \{/ );
	assert.match( calendar, /successCallback\( fcEvents \)/ );
	assert.match( calendar, /failureCallback\( error \)/ );
} );

test( 'empty copy distinguishes no listed dates from no worship', async () => {
	const mod = await loadWorshipQuery();
	assert.equal(
		mod.worshipEmptyMessage( { embedded: true, preset: 'worship' } ),
		'No confirmed dates are listed for these filters and dates. The Directory may still contain regular services and recordings.'
	);
	assert.equal(
		mod.worshipEmptyMessage( { embedded: false, preset: '' } ),
		'No events found.'
	);
} );
