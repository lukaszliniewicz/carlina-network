import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { formatInTimeZone } from 'date-fns-tz';
import { parseISO } from 'date-fns';

const read = ( relative ) =>
	fs.readFileSync( new URL( `../${ relative }`, import.meta.url ), 'utf8' );
const pureModule = ( relative ) =>
	import(
		`data:text/javascript;base64,${ Buffer.from( read( relative ) ).toString( 'base64' ) }`
	);

// WordPress's untranslated catalogue returns the source text; these stand-ins
// keep that contract without a host page.
const __ = ( text ) => text;
const _n = ( single, plural, count ) =>
	Number( count ) === 1 ? single : plural;
const _nx = ( single, plural, count ) =>
	Number( count ) === 1 ? single : plural;
const _x = ( text ) => text;
const sprintf = ( format, ...args ) => {
	let next = 0;
	return String( format ).replace(
		/%(\d+\$)?([sd])/g,
		( match, position, type ) => {
			const value = position
				? args[ Number.parseInt( position, 10 ) - 1 ]
				: args[ next++ ];
			return type === 'd'
				? String( Number.parseInt( value, 10 ) )
				: String( value );
		}
	);
};
const gettext = { __, _n, _nx, _x, sprintf };

const queryNames = [
	...read( 'src/js/modules/worship-query.js' ).matchAll(
		/^export (?:async\s+)?(?:function|const) (\w+)/gm
	),
].map( ( match ) => match[ 1 ] );
const query = sourceFunctions( 'src/js/modules/worship-query.js', queryNames, {} );
const { createWorshipListPager } = await pureModule(
	'src/js/modules/worship-list.js'
);

// Execute the real source functions with only their module/DOM boundaries
// replaced. Assertions observe rendered markup, requests and resulting state.
function sourceFunctions( relative, names, bindings ) {
	const source = read( relative )
		.replace( /^import[\s\S]*?;\n/gm, '' )
		.replace( /^export /gm, '' );
	const scope = { ...gettext, ...bindings };
	return new Function(
		...Object.keys( scope ),
		`${ source }\nreturn { ${ names.join( ', ' ) } };`
	)( ...Object.values( scope ) );
}
function deferred() {
	let resolve;
	let reject;
	const promise = new Promise( ( res, rej ) => {
		resolve = res;
		reject = rej;
	} );
	return { promise, resolve, reject };
}
function classList() {
	const values = new Set();
	return {
		add: ( value ) => values.add( value ),
		remove: ( value ) => values.delete( value ),
		contains: ( value ) => values.has( value ),
		toggle( value, force ) {
			const enabled = force === undefined ? ! values.has( value ) : force;
			if ( enabled ) values.add( value );
			else values.delete( value );
		},
	};
}
function element() {
	return {
		innerHTML: '',
		textContent: '',
		style: {},
		dataset: {},
		disabled: false,
		classList: classList(),
		attributes: {},
		children: [],
		setAttribute( key, value ) {
			this.attributes[ key ] = value;
		},
		removeAttribute( key ) {
			delete this.attributes[ key ];
		},
		getBoundingClientRect: () => ( { height: 0 } ),
		appendChild( node ) {
			this.children.push( node );
		},
		focus() {
			this.focused = true;
		},
	};
}
function makeHarness( fetchPage = async () => [] ) {
	const content = element();
	const loading = element();
	const more = element();
	const status = element();
	const document = {
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: () => [],
		createElement: () => element(),
	};
	const window = {
		iarf_cal_data: { event_page_size: 50 },
		innerWidth: 390,
		location: {},
	};
	const state = {
		container: {
			querySelector: ( selector ) =>
				( {
					'.iarf-cal-content': content,
					'.iarf-cal-loading': loading,
					'.iarf-cal-load-more-worship-btn': more,
					'[data-iarf-cal-status]': status,
				} )[ selector ] || null,
			querySelectorAll: () => [],
		},
		currentView: 'list',
		currentMode: 'normal',
		currentMonth: new Date( 2026, 10, 1 ),
		currentMonthAnchor: '',
		events: [],
		eventLoadRequestId: 0,
		eventLoadController: null,
		preset: 'worship',
		embedded: true,
		atts: { number: -1 },
		filters: { upcoming: true },
		worship: {
			filters: query.emptyWorshipFilters(),
			state: { date: '', mode: 'list', timezone: 'browser_detected' },
			listHasMore: false,
			truncated: false,
		},
		displayTimezone: 'browser_detected',
		detectedTimezone: 'Europe/Warsaw',
		timezones: [
			'Europe/Warsaw',
			'America/New_York',
			'Pacific/Kiritimati',
		],
		designOptions: {},
	};
	const utilNames = [
		...read( 'src/js/modules/utils.js' ).matchAll(
			/^export function (\w+)/gm
		),
	].map( ( match ) => match[ 1 ] );
	const utils = sourceFunctions( 'src/js/modules/utils.js', utilNames, {
		window,
		document,
	} );
	const timezone = sourceFunctions(
		'src/js/modules/timezone.js',
		[
			'formatDateTimeInTimezone',
			'formatTimezoneName',
			'formatCoverDateRibbonParts',
		],
		{ state, formatInTimeZone, parseISO }
	);
	const statuses = [];
	const details = [];
	const renders = [];
	const moduleGate = deferred();
	const bindings = {
		...gettext,
		state,
		api: { getEvents: fetchPage },
		utils,
		window,
		document,
		...timezone,
		...query,
		createWorshipListPager,
		ui: {
			showToast() {},
			setEmbeddedStatus( ...args ) {
				statuses.push( args );
			},
		},
		listView: {
			render() {
				renders.push( state.events.map( ( event ) => event.id ) );
			},
		},
		cardsView: { render() {} },
		showEventDetails: ( id ) => details.push( id ),
		loadModule: () => moduleGate.promise,
	};
	let appSource = read( 'src/js/main.js' );
	appSource = appSource
		.slice(
			appSource.indexOf( 'const getOrganiserTypeLabel' ),
			appSource.indexOf( 'function resolveCalendarContainer' )
		)
		.replace( /\bimport\s*\(/g, 'loadModule(' );
	const app = new Function(
		...Object.keys( bindings ),
		`${ appSource }\nreturn App;`
	)( ...Object.values( bindings ) );
	app.initialized = true;
	app.updateActiveFilters = () => {};
	app.initTimezoneWidget = () => {};
	return {
		app,
		state,
		content,
		loading,
		more,
		status,
		utils,
		document,
		window,
		timezone,
		statuses,
		details,
		renders,
		moduleGate,
	};
}
const event = ( id, overrides = {} ) => ( {
	id,
	title: `Service ${ id }`,
	start_date: '2026-11-08 10:00:00',
	event_timezone: 'Europe/London',
	location_type: 'online',
	event_url: `https://example.test/event/${ id }`,
	...overrides,
} );
const events = ( start, count ) =>
	Array.from( { length: count }, ( _, index ) => event( start + index ) );

test( 'worship defaults to list while an explicit grid URL remains valid', () => {
	assert.equal( query.mergeWorshipState( {}, {} ).mode, 'list' );
	assert.equal(
		query.mergeWorshipState( {}, { mode: 'cards' } ).mode,
		'list'
	);
	assert.equal(
		query.mergeWorshipState( {}, { mode: 'calendar' } ).mode,
		'calendar'
	);
	const h = makeHarness();
	assert.equal(
		h.app.getWorshipState().date,
		'',
		'default list must not inherit the grid month start'
	);
} );

test( 'worship list requests just 50 services initially and advances only on demand', async () => {
	const calls = [];
	const h = makeHarness( async ( filters ) => {
		calls.push( filters );
		return [ events( 1, 50 ), events( 51, 50 ), events( 101, 5 ) ][
			filters.page - 1
		];
	} );
	await h.app.loadEvents();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].per_page, 50 );
	assert.equal( calls[ 0 ].upcoming, true );
	assert.equal( 'start_date_after' in calls[ 0 ], false );
	assert.equal( h.state.events.length, 50 );
	assert.equal( h.state.worship.listHasMore, true );
	await h.app.loadMoreWorshipEvents();
	assert.equal( h.state.events.length, 100 );
	await h.app.loadMoreWorshipEvents();
	assert.equal( h.state.events.length, 105 );
	assert.equal( h.state.worship.listHasMore, false );
	assert.deepEqual(
		calls.map( ( item ) => item.page ),
		[ 1, 2, 3 ]
	);
} );

test( 'a failed extra page preserves the list and retries the same page', async () => {
	const calls = [];
	let fail = true;
	const h = makeHarness( async ( filters ) => {
		calls.push( filters.page );
		if ( filters.page === 1 ) return events( 1, 50 );
		if ( fail ) {
			fail = false;
			throw new Error( 'Offline' );
		}
		return [ event( 51 ) ];
	} );
	await h.app.loadEvents();
	await h.app.loadMoreWorshipEvents();
	assert.equal( h.state.events.length, 50 );
	assert.equal( h.more.disabled, false );
	assert.equal( h.statuses.at( -1 )[ 3 ], 'more' );
	await h.app.loadMoreWorshipEvents();
	assert.deepEqual( calls, [ 1, 2, 2 ] );
	assert.equal( h.state.events.length, 51 );
	assert.equal( h.state.worship.listHasMore, false );
} );

test( 'double-clicks share one page request and repeated event IDs are removed', async () => {
	const page = deferred();
	let calls = 0;
	const pager = createWorshipListPager( async () => {
		calls++;
		return page.promise;
	}, {} );
	const a = pager.loadNext();
	const b = pager.loadNext();
	assert.equal( calls, 1 );
	page.resolve( [ event( 1 ), event( 1 ), event( 2 ) ] );
	const [ first, second ] = await Promise.all( [ a, b ] );
	assert.deepEqual(
		first.events.map( ( item ) => item.id ),
		[ 1, 2 ]
	);
	assert.deepEqual( second, first );
} );

test( 'changing filters cancels a pending extra page and resets to page one', async () => {
	const oldPage = deferred();
	const signals = [];
	const h = makeHarness( async ( filters, options ) => {
		signals.push( options.signal );
		if ( filters.worship_country === 'GB' ) return [ event( 501 ) ];
		if ( filters.page === 1 ) return events( 1, 50 );
		return oldPage.promise;
	} );
	await h.app.loadEvents();
	const more = h.app.loadMoreWorshipEvents();
	h.state.worship.filters.country = 'GB';
	await h.app.loadEvents();
	assert.equal( signals[ 1 ].aborted, true );
	oldPage.resolve( events( 51, 50 ) );
	await more;
	assert.deepEqual(
		h.state.events.map( ( item ) => item.id ),
		[ 501 ]
	);
	assert.equal( h.state.worship.listHasMore, false );
} );

test( 'an old initial response cannot overwrite a newer filter result', async () => {
	const oldPage = deferred();
	const h = makeHarness( async ( filters ) =>
		filters.worship_language === 'en' ? [ event( 200 ) ] : oldPage.promise
	);
	const oldLoad = h.app.loadEvents();
	h.state.worship.filters.language = 'en';
	await h.app.loadEvents();
	oldPage.resolve( events( 1, 50 ) );
	await oldLoad;
	assert.deepEqual(
		h.state.events.map( ( item ) => item.id ),
		[ 200 ]
	);
	assert.equal( h.loading.classList.contains( 'active' ), false );
	assert.equal( h.content.inert, false );
} );

test( 'explicit dates include the full viewer-local day across UTC boundaries', async () => {
	const source = [
		event( 1, { start_date: '2026-11-05 10:30:00' } ),
		event( 2, { start_date: '2026-11-05 22:30:00' } ),
		event( 3, { start_date: '2026-11-05 23:30:00' } ),
		event( 4, { start_date: '2026-11-06 00:30:00' } ),
		event( 5, { start_date: '2026-11-06 05:30:00' } ),
	];
	for ( const [ timezone, ids ] of [
		[ 'Europe/Warsaw', [ 3, 4, 5 ] ],
		[ 'America/New_York', [ 5 ] ],
		[ 'Pacific/Kiritimati', [ 1, 2, 3, 4, 5 ] ],
	] ) {
		const calls = [];
		const h = makeHarness( async ( filters ) => {
			calls.push( filters );
			return source.filter(
				( item ) =>
					item.start_date >= `${ filters.start_date_after } 00:00:00`
			);
		} );
		h.state.worship.state.date = '2026-11-06';
		h.state.displayTimezone = timezone;
		await h.app.loadEvents();
		assert.equal( calls[ 0 ].start_date_after, '2026-11-05' );
		assert.equal( 'upcoming' in calls[ 0 ], false );
		assert.deepEqual(
			h.state.events.map( ( item ) => item.id ),
			ids,
			timezone
		);
	}
} );

test( 'original-time explicit dates use each host timezone and all-day date', async () => {
	const h = makeHarness( async () => [
		event( 1, {
			start_date: '2026-11-05 15:30:00',
			event_timezone: 'Asia/Tokyo',
		} ),
		event( 2, {
			start_date: '2026-11-06 04:30:00',
			event_timezone: 'America/New_York',
		} ),
		event( 3, {
			start_date: '2026-11-05 23:30:00',
			event_timezone: 'Europe/Warsaw',
			all_day: 1,
		} ),
	] );
	h.state.worship.state.date = '2026-11-06';
	h.state.displayTimezone = 'event_local';
	await h.app.loadEvents();
	assert.deepEqual(
		h.state.events.map( ( item ) => item.id ),
		[ 1, 3 ]
	);
} );

test( 'date changes reset the list, while unchanged filters and formatting changes avoid requests', () => {
	const h = makeHarness();
	let loads = 0;
	let renders = 0;
	h.app.loadEvents = () => loads++;
	h.app.renderView = () => renders++;
	h.app.setWorshipFilters( { ...h.state.worship.filters } );
	assert.equal( loads, 0 );
	h.app.setWorshipState( { timezone: 'UTC' } );
	assert.equal( loads, 0 );
	assert.equal( renders, 1 );
	h.app.setWorshipState( { date: '2026-12-01' } );
	assert.equal( loads, 1 );
	h.app.setWorshipState( { timezone: 'Europe/Warsaw' } );
	assert.equal( loads, 2 );
	h.app.setWorshipState( { date: '' } );
	assert.equal( loads, 3 );
	assert.equal( h.app.getWorshipState().date, '' );
} );

test( 'worship rows contain no image requests and retain chronological accessible titles', () => {
	const h = makeHarness();
	h.state.events = [
		event( 1, { image_url: 'https://example.test/logo.png' } ),
		event( 2, {
			highlighted: 1,
			organiser_detail: 'A host',
			category_name: 'Service',
			category_id: 5,
		} ),
	];
	const list = sourceFunctions(
		'src/js/modules/views/list.js',
		[ 'render' ],
		{
			state: h.state,
			utils: h.utils,
			...h.timezone,
			...query,
			document: h.document,
			window: h.window,
		}
	);
	list.render();
	assert.doesNotMatch(
		h.content.innerHTML,
		/<img|iarf-cal-list-thumb|data-filter-type=/
	);
	assert.match(
		h.content.innerHTML,
		/<button type="button" class="iarf-cal-list-title-button"/
	);
	assert.ok(
		h.content.innerHTML.indexOf( 'Service 1' ) <
			h.content.innerHTML.indexOf( 'Service 2' )
	);
	h.state.embedded = false;
	h.state.preset = '';
	list.render();
	assert.match( h.content.innerHTML, /<img|iarf-cal-list-thumb/ );
	assert.match( h.content.innerHTML, /data-filter-type=/ );
	assert.ok(
		h.content.innerHTML.indexOf( 'Service 2' ) <
			h.content.innerHTML.indexOf( 'Service 1' ),
		'generic highlight order is preserved'
	);
} );

test( 'native title button activates event details on mobile', () => {
	const h = makeHarness();
	h.state.events = [ event( 1 ) ];
	const target = {
		dataset: { eventId: '1' },
		closest( selector ) {
			return selector.includes( '.iarf-cal-list-title-button' ) ||
				selector === '[data-event-id]'
				? this
				: null;
		},
		matches: () => false,
	};
	let prevented = false;
	h.app.handleGlobalClick( {
		target,
		preventDefault() {
			prevented = true;
		},
	} );
	assert.equal( prevented, true );
	assert.deepEqual( h.details, [ '1' ] );
	assert.equal( h.window.location.href, undefined );
} );

test( 'a delayed grid module cannot repaint after switching to list', async () => {
	const h = makeHarness();
	h.state.currentView = 'calendar';
	h.app.renderView();
	h.state.currentView = 'list';
	h.app.renderView();
	let gridRenders = 0;
	h.moduleGate.resolve( {
		render() {
			gridRenders++;
		},
		destroy() {},
	} );
	await Promise.resolve();
	await Promise.resolve();
	assert.equal( gridRenders, 0 );
	assert.equal( h.renders.length, 1 );
} );

test( 'destroying the grid aborts its request and prevents list-state overwrite', async () => {
	const h = makeHarness();
	h.state.currentView = 'calendar';
	const page = deferred();
	const gridElement = { isConnected: true };
	let options;
	let signal;
	let destroyed = 0;
	let succeeded = 0;
	class Calendar {
		constructor( _, config ) {
			options = config;
		}
		render() {
			options.events(
				{
					startStr: '2026-11-01T00:00:00Z',
					endStr: '2026-12-01T00:00:00Z',
				},
				() => succeeded++,
				() => {}
			);
		}
		destroy() {
			destroyed++;
		}
	}
	const grid = sourceFunctions(
		'src/js/modules/views/calendar.js',
		[ 'render', 'destroy' ],
		{
			state: h.state,
			Calendar,
			calendarLocaleCode: () => 'en',
			classicTheme: {
				optionDefaults: {
					toolbarTitleClass: '',
					buttonClass: () => '',
					eventClass: () => '',
				},
			},
			dayGridPlugin: {},
			timeGridPlugin: {},
			api: {
				getEvents( _, request ) {
					signal = request.signal;
					return page.promise;
				},
			},
			ui: { setEmbeddedStatus() {}, showToast() {} },
			utils: h.utils,
			mapCalendarOccurrences: ( value ) => value,
			showEventDetails() {},
			...query,
			document: { getElementById: () => gridElement },
			window: h.window,
		}
	);
	await grid.render();
	h.state.currentView = 'list';
	h.state.events = [ event( 999 ) ];
	grid.destroy();
	assert.equal( signal.aborted, true );
	page.resolve( [ event( 1 ) ] );
	await Promise.resolve();
	await Promise.resolve();
	await Promise.resolve();
	assert.deepEqual(
		h.state.events.map( ( item ) => item.id ),
		[ 999 ]
	);
	assert.equal( succeeded, 0 );
	assert.equal( destroyed, 1 );
} );

test( 'empty worship results render one status and a failure exposes a real retry button', () => {
	const h = makeHarness();
	const list = sourceFunctions(
		'src/js/modules/views/list.js',
		[ 'render' ],
		{
			state: h.state,
			utils: h.utils,
			...h.timezone,
			...query,
			document: h.document,
			window: h.window,
		}
	);
	list.render();
	assert.equal( h.content.innerHTML, '' );
	const ui = sourceFunctions(
		'src/js/modules/ui.js',
		[ 'setEmbeddedStatus' ],
		{ document: h.document }
	);
	ui.setEmbeddedStatus(
		h.state.container,
		'Could not load calendar events.',
		true
	);
	assert.equal( h.status.hidden, false );
	assert.equal( h.status.children[ 0 ].type, 'button' );
	assert.equal( h.status.children[ 0 ].dataset.retry, 'all' );
	assert.equal( h.status.children[ 0 ].textContent, 'Try again' );
} );

test( 'padded grid queries use visible mapped occurrences for the empty state', () => {
	const h = makeHarness();
	const { occurrenceOverlapsRange } = sourceFunctions(
		'src/js/modules/views/calendar.js',
		[ 'occurrenceOverlapsRange' ],
		{ ...query }
	);
	const range = {
		startStr: '2026-11-01T00:00:00+14:00',
		endStr: '2026-12-01T00:00:00+14:00',
	};
	assert.equal(
		occurrenceOverlapsRange( { start: '2026-10-31T10:30:00Z' }, range ),
		true
	);
	assert.equal(
		occurrenceOverlapsRange( { start: '2026-10-30T23:30:00Z' }, range ),
		false
	);
	assert.equal(
		occurrenceOverlapsRange( { start: '2026-11-30T10:00:00Z' }, range ),
		false,
		'exclusive end'
	);
	assert.equal(
		occurrenceOverlapsRange( { start: '2026-11-01', allDay: true }, range ),
		true
	);
	assert.equal(
		occurrenceOverlapsRange( { start: '2026-10-31', allDay: true }, range ),
		false
	);
	assert.equal(
		occurrenceOverlapsRange(
			{ start: '2026-10-31', end: '2026-11-02', allDay: true },
			range
		),
		true
	);
	assert.equal(
		occurrenceOverlapsRange(
			{ start: '2026-11-06T10:00:00' },
			{ startStr: '2026-11-06T00:00:00Z', endStr: '2026-11-07T00:00:00Z' }
		),
		true,
		'original-time floating occurrence'
	);
	assert.equal( h.state.currentView, 'list' );
} );

test( 'worship dialogs trap visible controls, close with Escape and restore title focus', () => {
	const doc = {
		activeElement: null,
		defaultView: {
			getComputedStyle: ( node ) => ( {
				visibility: node.visibility || 'visible',
			} ),
		},
	};
	const makeControl = ( options = {} ) => {
		const node = {
			...element(),
			ownerDocument: doc,
			isConnected: true,
			tabIndex: 0,
			...options,
		};
		node.getClientRects = () => ( node.hidden ? [] : [ {} ] );
		node.closest = ( selector ) =>
			selector === '.iarf-cal-modal-close' && node.isClose ? node : null;
		node.focus = () => {
			doc.activeElement = node;
		};
		return node;
	};
	const opener = makeControl();
	const close = makeControl( { isClose: true } );
	const hidden = makeControl( { hidden: true } );
	const disabled = makeControl( { disabled: true } );
	const invisible = makeControl( { visibility: 'hidden' } );
	const action = makeControl();
	const title = { id: '' };
	const controls = [ close, hidden, disabled, invisible, action ];
	const listeners = new Map();
	const modal = makeControl();
	modal.querySelector = () => title;
	modal.querySelectorAll = ( selector ) => {
		if ( selector === 'form' ) {
			return [];
		}
		return selector === '.iarf-cal-modal-close' ? [ close ] : controls;
	};
	modal.closest = () => ( {} );
	modal.contains = ( node ) => controls.includes( node );
	modal.hasAttribute = () => false;
	modal.addEventListener = ( key, handler ) => listeners.set( key, handler );
	modal.removeEventListener = ( key ) => listeners.delete( key );
	const ui = sourceFunctions(
		'src/js/modules/ui.js',
		[ 'openModal', 'closeModal' ],
		{ document: doc }
	);
	opener.focus();
	ui.openModal( modal );
	assert.equal( doc.activeElement, close );
	assert.equal( modal.attributes.role, 'dialog' );
	assert.equal( modal.attributes[ 'aria-modal' ], 'true' );
	assert.equal( close.attributes[ 'aria-label' ], 'Close dialog' );
	const key = ( name, shiftKey = false ) => {
		let prevented = false;
		listeners.get( 'keydown' )( {
			key: name,
			shiftKey,
			target: doc.activeElement,
			preventDefault() {
				prevented = true;
			},
			stopPropagation() {},
		} );
		return prevented;
	};
	assert.equal( key( 'Tab', true ), true );
	assert.equal(
		doc.activeElement,
		action,
		'Shift+Tab wraps to last visible enabled control'
	);
	assert.equal( key( 'Tab' ), true );
	assert.equal(
		doc.activeElement,
		close,
		'Tab wraps to first visible enabled control'
	);
	assert.equal( key( 'Escape' ), true );
	assert.equal( modal.style.display, 'none' );
	assert.equal( doc.activeElement, opener );
	assert.equal(
		listeners.has( 'keydown' ),
		false,
		'hidden dialog no longer traps keyboard input'
	);
	assert.equal( modal.attributes[ 'aria-modal' ], undefined );
	ui.openModal( modal );
	assert.equal(
		key( 'Enter' ),
		true,
		'the existing close control is keyboard operable'
	);
	assert.equal( doc.activeElement, opener );
} );
