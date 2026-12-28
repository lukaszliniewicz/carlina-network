/**
 * Pure worship/Calendar query and state adapter.
 *
 * This module keeps no DOM access and no window reads at import time so it can
 * be unit-tested directly from source. Its only import is the gettext bridge,
 * which resolves the host's catalogue when a message is actually needed. UI
 * orchestration remains in main.js; the shapes below are the bridge between the
 * containing worship page (unprefixed shared filters) and the Calendar REST
 * contract (worship_* args).
 */

import { __ } from './i18n';

export const WORSHIP_DEFAULT_TIMEZONE = 'browser_detected';
export const WORSHIP_MODES = Object.freeze( [ 'calendar', 'list' ] );
export const WORSHIP_TYPES = Object.freeze( [
	'live_meeting',
	'live_broadcast',
	'recording',
] );
/**
 * The only fields the embedded worship month grid draws. The grid asks for
 * exactly these via _fields; the server answers a worship request asking
 * only for grid fields without the full per-event preparation.
 */
export const WORSHIP_GRID_FIELDS = Object.freeze( [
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
] );
export const WORSHIP_FILTER_KEYS = Object.freeze( [
	'search',
	'type',
	'region',
	'country',
	'language',
	'organisation',
	'community',
	'offering',
] );

const WORSHIP_QUERY_ARGS = Object.freeze( {
	search: 'worship_search',
	type: 'worship_type',
	region: 'worship_region',
	country: 'worship_country',
	language: 'worship_language',
	organisation: 'worship_organisation',
	community: 'worship_community',
	offering: 'worship_offering',
} );

const NATIVE_FILTER_KEYS = Object.freeze( [
	'categories',
	'organisers',
	'search',
	'upcoming',
	'working_group',
	'tags',
	'country',
	'highlighted',
	'recurrence_id',
	'orderby',
	'order',
] );

const EXTRA_QUERY_KEYS = Object.freeze( [
	'per_page',
	'page',
	'orderby',
	'order',
	'start_date_after',
	'start_date_before',
	'upcoming',
] );

function textValue( value, maxLength ) {
	if ( typeof value !== 'string' && typeof value !== 'number' ) {
		return '';
	}
	const text = String( value )
		.replace( /[\u0000-\u001f\u007f]/g, '' )
		.trim();
	return maxLength > 0 ? text.slice( 0, maxLength ) : text;
}

function positiveInteger( value ) {
	if ( typeof value === 'number' && Number.isInteger( value ) && value > 0 ) {
		return String( value );
	}
	if ( typeof value === 'string' && /^\d+$/.test( value.trim() ) ) {
		const parsed = Number.parseInt( value.trim(), 10 );
		return parsed > 0 ? String( parsed ) : '';
	}
	return '';
}

function validDate( value ) {
	if ( typeof value !== 'string' || ! /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return '';
	}
	const [ year, month, day ] = value.split( '-' ).map( Number );
	const date = new Date( Date.UTC( year, month - 1, day ) );
	if (
		date.getUTCFullYear() !== year ||
		date.getUTCMonth() !== month - 1 ||
		date.getUTCDate() !== day
	) {
		return '';
	}
	return value;
}

function validTimezone( value, allowedTimezones = [] ) {
	const timezone = textValue( value, 64 );
	if (
		timezone === 'browser_detected' ||
		timezone === 'event_local' ||
		timezone === 'UTC'
	) {
		return timezone;
	}
	if (
		Array.isArray( allowedTimezones ) &&
		allowedTimezones.includes( timezone )
	) {
		return timezone;
	}
	return WORSHIP_DEFAULT_TIMEZONE;
}

function copyNativeFilters( filters ) {
	const source = filters && typeof filters === 'object' ? filters : {};
	const native = {};
	NATIVE_FILTER_KEYS.forEach( ( key ) => {
		if ( ! Object.prototype.hasOwnProperty.call( source, key ) ) {
			return;
		}
		const value = source[ key ];
		if ( Array.isArray( value ) ) {
			const items = value.filter(
				( item ) =>
					( typeof item === 'string' && item.trim() !== '' ) ||
					typeof item === 'number'
			);
			if ( items.length ) {
				native[ key ] = items;
			}
			return;
		}
		if (
			typeof value !== 'string' &&
			typeof value !== 'number' &&
			typeof value !== 'boolean'
		) {
			return;
		}
		if ( value === '' ) {
			return;
		}
		native[ key ] = value;
	} );
	return native;
}

function copyExtraFilters( extra ) {
	const source = extra && typeof extra === 'object' ? extra : {};
	const result = {};
	EXTRA_QUERY_KEYS.forEach( ( key ) => {
		if ( ! Object.prototype.hasOwnProperty.call( source, key ) ) {
			return;
		}
		const value = source[ key ];
		if ( value === undefined || value === null || value === '' ) {
			return;
		}
		if ( key === 'upcoming' ) {
			if ( typeof value === 'boolean' ) {
				result[ key ] = value;
			}
			return;
		}
		if ( key === 'per_page' || key === 'page' ) {
			const number = Number.parseInt( value, 10 );
			if ( Number.isFinite( number ) && number > 0 ) {
				result[ key ] = number;
			}
			return;
		}
		result[ key ] = textValue( value, 64 );
	} );
	return result;
}

/**
 * Start from an explicit empty filter set, never from caller-owned state.
 * @return {Object} Unprefixed shared filter values.
 */
export function emptyWorshipFilters() {
	return {
		search: '',
		type: '',
		region: '',
		country: '',
		language: '',
		organisation: '',
		community: '',
		offering: '',
	};
}

/**
 * Sanitize shared, unprefixed filters. Unknown keys (including preset and
 * native category/organiser controls) are dropped so a caller cannot widen or
 * replace the embedded scope.
 * @param {Object} input Raw shared filters.
 * @return {Object} Sanitized filter set.
 */
export function sanitizeWorshipFilters( input ) {
	const source = input && typeof input === 'object' ? input : {};
	const filters = emptyWorshipFilters();

	filters.search = textValue( source.search, 160 );

	const type = textValue( source.type, 40 ).toLowerCase();
	filters.type = WORSHIP_TYPES.includes( type ) ? type : '';

	const region = textValue( source.region, 60 ).toLowerCase();
	filters.region = /^[a-z0-9-]+$/.test( region ) ? region : '';

	const country = textValue( source.country, 2 ).toUpperCase();
	filters.country = /^[A-Z]{2}$/.test( country ) ? country : '';

	const language = textValue( source.language, 3 ).toLowerCase();
	filters.language = /^(und|[a-z]{2,3})$/.test( language ) ? language : '';

	filters.organisation = positiveInteger( source.organisation );
	filters.community = positiveInteger( source.community );

	const offering = textValue( source.offering, 64 ).replace( /[<>"']/g, '' );
	filters.offering = filters.community ? offering : '';

	return filters;
}

/**
 * Merge and sanitize date/mode/timezone state.
 * @param {Object} current          Existing state.
 * @param {Object} patch            Requested state.
 * @param {Array}  allowedTimezones Supported IANA identifiers.
 * @return {Object} Normalized state.
 */
export function mergeWorshipState( current, patch, allowedTimezones = [] ) {
	const base = current && typeof current === 'object' ? current : {};
	const next = patch && typeof patch === 'object' ? patch : {};
	const requestedMode = textValue( next.mode, 20 ).toLowerCase();
	let mode = 'list';
	if ( WORSHIP_MODES.includes( requestedMode ) ) {
		mode = requestedMode;
	} else if ( WORSHIP_MODES.includes( base.mode ) ) {
		mode = base.mode;
	}

	return {
		date: Object.prototype.hasOwnProperty.call( next, 'date' )
			? validDate( next.date )
			: validDate( base.date ) || '',
		mode,
		timezone: Object.prototype.hasOwnProperty.call( next, 'timezone' )
			? validTimezone( next.timezone, allowedTimezones )
			: validTimezone( base.timezone, allowedTimezones ),
	};
}

/**
 * Convert a Date to the local YYYY-MM-DD used by the shared page URL.
 * @param {Date} date Date to format.
 * @return {string} Local date or an empty string.
 */
export function dateToIsoDate( date ) {
	if ( ! ( date instanceof Date ) || Number.isNaN( date.getTime() ) ) {
		return '';
	}
	const year = date.getFullYear();
	const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
	const day = String( date.getDate() ).padStart( 2, '0' );
	return `${ year }-${ month }-${ day }`;
}

/**
 * Parse the inclusive URL/booking date into a local Date without timezone drift.
 * @param {string} value YYYY-MM-DD.
 * @return {Date|null} Local midnight date.
 */
export function isoDateToDate( value ) {
	const valid = validDate( value );
	if ( ! valid ) {
		return null;
	}
	const [ year, month, day ] = valid.split( '-' ).map( Number );
	const date = new Date( year, month - 1, day );
	return Number.isNaN( date.getTime() ) ? null : date;
}

/**
 * Build the native REST query object.
 *
 * preset=worship is structural: native category/organiser/search filters are
 * never forwarded, and only the documented worship_* arguments are emitted.
 * All other modes keep their previous native query shape.
 * @param {Object} options Query options.
 * @return {Object} REST query params.
 */
export function buildEventQuery( options = {} ) {
	const rawExtra =
		options.extra && typeof options.extra === 'object' ? options.extra : {};
	const extra = copyExtraFilters( rawExtra );
	const extraHasUpcoming = Object.prototype.hasOwnProperty.call(
		rawExtra,
		'upcoming'
	);
	const requestedPreset = textValue( options.preset, 20 ).toLowerCase();
	const preset =
		requestedPreset === 'worship' || requestedPreset === 'general'
			? requestedPreset
			: '';

	if ( preset === 'worship' ) {
		const worship =
			options.worship && typeof options.worship === 'object'
				? options.worship
				: {};
		const filters = sanitizeWorshipFilters( worship.filters || {} );
		const query = { ...extra, preset: 'worship' };

		WORSHIP_FILTER_KEYS.forEach( ( key ) => {
			if ( filters[ key ] ) {
				query[ WORSHIP_QUERY_ARGS[ key ] ] = filters[ key ];
			}
		} );

		return query;
	}

	const query = {
		...copyNativeFilters( options.native || {} ),
		...extra,
	};
	// A visible date window overrides the native upcoming toggle, including the
	// default "upcoming" state, without changing other modes.
	if ( extraHasUpcoming ) {
		if ( rawExtra.upcoming === null || rawExtra.upcoming === undefined ) {
			delete query.upcoming;
		} else if ( typeof rawExtra.upcoming === 'boolean' ) {
			query.upcoming = rawExtra.upcoming;
		}
	}
	if ( preset === 'general' ) {
		query.preset = 'general';
	}
	return query;
}

/**
 * FullCalendar returns an exclusive end date. The Calendar REST contract treats
 * start_date_before as inclusive, so move the boundary back one day.
 * @param {string} endDate YYYY-MM-DD.
 * @return {string} Inclusive YYYY-MM-DD or an empty string.
 */
export function inclusiveEndDate( endDate ) {
	const valid = validDate( endDate );
	if ( ! valid ) {
		return '';
	}
	const [ year, month, day ] = valid.split( '-' ).map( Number );
	const date = new Date( Date.UTC( year, month - 1, day ) );
	date.setUTCDate( date.getUTCDate() - 1 );
	return date.toISOString().slice( 0, 10 );
}

/**
 * Convert an explicitly zoned range boundary to its containing UTC day.
 * Date-only and floating values keep the established civil-date contract.
 * @param {string}  value        ISO timestamp with an explicit offset or Z.
 * @param {boolean} exclusiveEnd Whether to exclude the final instant.
 * @return {string} Inclusive UTC date, or empty without an explicit offset.
 */
function utcBoundaryDate( value, exclusiveEnd = false ) {
	if ( ! /T.*(?:Z|[+-]\d{2}:?\d{2})$/i.test( value ) ) {
		return '';
	}
	const timestamp = Date.parse( value );
	if ( ! Number.isFinite( timestamp ) ) {
		return '';
	}
	return new Date( timestamp - ( exclusiveEnd ? 1 : 0 ) )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * Derive an inclusive UTC-day API window from FullCalendar's exclusive range.
 * The grid clips the deliberately broader day boundaries after mapping events.
 * Original-time and all-day displays also retain host civil dates, which can
 * fall on either adjacent UTC date independently of the viewer's timezone.
 * @param {Object} fetchInfo FullCalendar fetch range.
 * @param {Object} options   Whether host-date event mapping needs a margin.
 * @return {Object} REST query fragment.
 */
export function dateWindowFilters( fetchInfo = {}, options = {} ) {
	const startValue = textValue( fetchInfo.startStr, 40 );
	const endValue = textValue( fetchInfo.endStr, 40 );
	const start = startValue.split( 'T' )[ 0 ];
	const end = endValue.split( 'T' )[ 0 ];
	const filters = { per_page: 100, upcoming: null };
	const includeHostDates = options.eventLocal || options.includeAllDay;

	if ( validDate( start ) ) {
		filters.start_date_after = utcBoundaryDate( startValue ) || start;
		if ( includeHostDates ) {
			const hostStart = inclusiveEndDate( start );
			if ( hostStart < filters.start_date_after ) {
				filters.start_date_after = hostStart;
			}
		}
	}
	if ( validDate( end ) ) {
		filters.start_date_before =
			utcBoundaryDate( endValue, true ) || inclusiveEndDate( end );
		if ( includeHostDates && end > filters.start_date_before ) {
			filters.start_date_before = end;
		}
	}
	return filters;
}

/**
 * Fetch every page for a bounded result set. The hard page cap is a safety
 * limit, not a silent truncation: callers receive truncated=true and must show
 * a truthful status instead of pretending the window is complete.
 *
 * Page 1 is fetched alone, so a small result costs one request. After a full
 * first page the rest are fetched a few at a time (options.concurrency,
 * default 4): a month of managed worship series runs to 15 pages, and one
 * after another they took about 12 s. Dated views sort by start date and id,
 * so pages fetched together still join in order; the first short page ends
 * the set and any later page of the same round is ignored.
 * @param {Function} fetchPage Page fetcher.
 * @param {Object}   baseQuery Repeated query filters.
 * @param {Object}   options   Pagination and staleness options.
 * @return {Promise<Object>} {events, truncated, pages}.
 */
export async function paginateEvents(
	fetchPage,
	baseQuery = {},
	options = {}
) {
	if ( typeof fetchPage !== 'function' ) {
		throw new TypeError( 'paginateEvents requires a page fetcher.' );
	}
	// The page size is capped at 100 unless the caller raises the cap
	// explicitly: only the lean worship grid request may use 500 (see
	// views/calendar.js), matching the server cap for other requests.
	const maximumPerPage = Math.min(
		Math.max( Number.parseInt( options.maximumPerPage, 10 ) || 100, 1 ),
		500
	);
	const perPage = Math.min(
		Math.max( Number.parseInt( options.perPage, 10 ) || 100, 1 ),
		maximumPerPage
	);
	const maxPages = Math.min(
		Math.max( Number.parseInt( options.maxPages, 10 ) || 50, 1 ),
		200
	);
	const concurrency = Math.min(
		Math.max( Number.parseInt( options.concurrency, 10 ) || 4, 1 ),
		8
	);
	const events = [];
	const assertCurrent = () => {
		if ( options.isCurrent && ! options.isCurrent() ) {
			const error = new Error(
				'A newer calendar request replaced this one.'
			);
			error.code = 'iarf_cal_stale';
			throw error;
		}
	};

	let first = 1;
	while ( first <= maxPages ) {
		assertCurrent();
		const size = first === 1 ? 1 : concurrency;
		const last = Math.min( first + size - 1, maxPages );
		const numbers = [];
		for ( let page = first; page <= last; page++ ) {
			numbers.push( page );
		}
		const batches = await Promise.all(
			numbers.map( ( page ) =>
				fetchPage( {
					...baseQuery,
					page,
					per_page: perPage,
				} )
			)
		);

		for ( let index = 0; index < batches.length; index++ ) {
			const batch = batches[ index ];
			if ( ! Array.isArray( batch ) ) {
				throw new TypeError(
					'Calendar page response was not an array.'
				);
			}
			events.push( ...batch );
			if ( batch.length < perPage ) {
				return { events, truncated: false, pages: numbers[ index ] };
			}
		}
		first = last + 1;
	}

	return { events, truncated: true, pages: maxPages };
}

/**
 * Latest-request gate. Beginning a request aborts the previous fetch and
 * invalidates any response that still arrives.
 * @param {Function} AbortControllerImpl Testable AbortController constructor.
 * @return {Object} Gate with begin/isCurrent/cancel.
 */
export function createRequestGate( AbortControllerImpl = AbortController ) {
	let currentId = 0;
	let controller = null;

	return {
		begin() {
			if ( controller ) {
				controller.abort();
			}
			controller = new AbortControllerImpl();
			currentId += 1;
			return { id: currentId, signal: controller.signal };
		},
		isCurrent( token ) {
			return Boolean(
				token &&
				token.id === currentId &&
				token.signal &&
				! token.signal.aborted
			);
		},
		cancel() {
			if ( controller ) {
				controller.abort();
			}
			currentId += 1;
			controller = null;
		},
	};
}

/**
 * Resolve the effective language list for one event-link projection.
 *
 * `languages` is the typed occurrence override: null means inherit the
 * offering languages, [] means explicitly unknown, and a non-empty array is
 * the effective override. `offering_languages` is only the inherited base.
 *
 * @param {Object} link Public worship link projection.
 * @return {Object} { languages: string[], unknown: boolean }
 */
export function effectiveWorshipLanguages( link ) {
	const source = link && typeof link === 'object' ? link : {};
	const hasOverride =
		Object.prototype.hasOwnProperty.call( source, 'languages' ) &&
		source.languages !== null;
	let values = [];
	let unknown = false;

	if ( hasOverride ) {
		values = Array.isArray( source.languages ) ? source.languages : [];
		unknown = values.length === 0;
	} else {
		values = Array.isArray( source.offering_languages )
			? source.offering_languages
			: [];
	}

	const languages = [
		...new Set(
			values
				.filter( ( language ) => typeof language === 'string' )
				.map( ( language ) => language.trim() )
				.filter( Boolean )
				.map( ( language ) =>
					/^[a-z]{2,3}$/i.test( language )
						? language.toUpperCase()
						: language
				)
		),
	];

	return { languages, unknown: unknown && languages.length === 0 };
}

/**
 * Intl display names for the page language, falling back to the runtime's
 * default when the page language is not one Intl accepts.
 *
 * @param {string} type     Intl.DisplayNames type: language or region.
 * @param {string} [locale] BCP 47 locale.
 * @return {Intl.DisplayNames|null} Names, or null without Intl support.
 */
function displayNames( type, locale ) {
	const attempts = locale ? [ [ locale ], undefined ] : [ undefined ];
	for ( const locales of attempts ) {
		try {
			return new Intl.DisplayNames( locales, { type, fallback: 'none' } );
		} catch {
			// Try the runtime default next.
		}
	}
	return null;
}

/**
 * Name of a language code in the page language, as the server-rendered event
 * page prints it. Unknown codes stay as upper-case codes.
 *
 * @param {string} code     ISO 639 code, any case.
 * @param {string} [locale] Page locale.
 * @return {string} Display name or code.
 */
export function worshipLanguageName( code, locale ) {
	const value = typeof code === 'string' ? code.trim() : '';
	if ( ! /^[a-z]{2,3}$/i.test( value ) ) {
		return value;
	}
	const name = displayNames( 'language', locale )?.of( value.toLowerCase() );
	return name || value.toUpperCase();
}

/**
 * Country of a worship link in the page language: the projected name when the
 * server sent one, otherwise the ISO code's display name, otherwise the value.
 *
 * @param {Object} link     Public worship link projection.
 * @param {string} [locale] Page locale.
 * @return {string} Country label, or an empty string.
 */
export function worshipCountryName( link, locale ) {
	const source = link && typeof link === 'object' ? link : {};
	const projected =
		typeof source.country_name === 'string'
			? source.country_name.trim()
			: '';
	if ( projected ) {
		return projected;
	}
	const value =
		typeof source.country === 'string' ? source.country.trim() : '';
	if ( ! /^[a-z]{2}$/i.test( value ) ) {
		return value;
	}
	return (
		displayNames( 'region', locale )?.of( value.toUpperCase() ) ||
		value.toUpperCase()
	);
}

/**
 * Native notification/subscription controls are only safe when the whole
 * Calendar scope can be guaranteed. Embedded worship cannot guarantee that.
 * @param {Object} options Preset/embed flags.
 * @return {boolean} Whether subscription controls may render.
 */
export function notificationsAllowed( options = {} ) {
	return ! ( options.embedded && options.preset === 'worship' );
}

/**
 * Truthful empty copy for the embedded calendar panel.
 * @param {Object} options Context flags.
 * @return {string} Empty-state copy.
 */
export function worshipEmptyMessage( options = {} ) {
	if ( options.embedded && options.preset === 'worship' ) {
		return __(
			'No confirmed dates are listed for these filters and dates. The Directory may still contain regular services and recordings.',
			'iarf-network'
		);
	}
	return __( 'No events found.', 'iarf-network' );
}
