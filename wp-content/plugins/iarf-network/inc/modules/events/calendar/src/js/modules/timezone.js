import { formatInTimeZone } from 'date-fns-tz';
import { parseISO } from 'date-fns';
import state from './state';
import { __, sprintf } from './i18n';

/**
 * A time zone as people name it: the place and its offset on the day in question ("Warsaw, UTC+1"),
 * not the identifier ("Europe/Warsaw").
 * @param {string} timeZone IANA time zone.
 * @param {Date}   date     The day whose offset is meant.
 * @return {string} The label.
 */
function zoneLabel( timeZone, date = new Date() ) {
	if ( timeZone === 'UTC' ) {
		return 'UTC';
	}
	const place = timeZone.split( '/' ).pop().replace( /_/g, ' ' );
	try {
		const offset = new Intl.DateTimeFormat( 'en', { timeZone, timeZoneName: 'shortOffset' } )
			.formatToParts( date )
			.find( ( part ) => part.type === 'timeZoneName' )?.value;
		return offset ? `${ place }, ${ offset.replace( /^GMT/, 'UTC' ) }` : place;
	} catch {
		return place;
	}
}

/**
 * Formats a user-facing timezone name.
 * @param {string} tzIdentifier - Timezone string ('browser_detected', 'event_local', 'UTC', or IANA string).
 * @param {Date}   date         The day whose offset is meant.
 * @return {string} - Formatted timezone name.
 */
export function formatTimezoneName( tzIdentifier, date = new Date() ) {
	if ( tzIdentifier === 'browser_detected' ) {
		return sprintf(
			/* translators: %s: time zone name detected from the visitor's browser. */
			__( '%s (Detected)', 'iarf-network' ),
			zoneLabel( state.detectedTimezone, date )
		);
	}
	if ( tzIdentifier === 'event_local' ) {
		return __( 'Event Local Time', 'iarf-network' );
	}
	if ( tzIdentifier === 'UTC' ) {
		return 'UTC';
	}
	// For IANA strings, handle potential 'event_local' value from the backend
	if ( state.timezones.includes( tzIdentifier ) ) {
		return zoneLabel( tzIdentifier, date );
	}
	return __( 'Event Local Time', 'iarf-network' ); // Fallback for 'event_local' passed as IANA string
}

/**
 * Returns the primary language subtag of a locale, lower-cased.
 * @param {string} locale Locale code such as 'en-GB' or 'pl_PL'.
 * @return {string} Primary subtag.
 */
function primarySubtag( locale ) {
	return String( locale || 'en-US' )
		.split( /[-_]/ )[ 0 ]
		.toLowerCase();
}

/** True when the Calendar page is served in English, where English text is unaltered from date-fns defaults. */
function isEnglishLocale() {
	return primarySubtag( state.locale ) === 'en';
}

/** Cache of Intl.DateTimeFormat instances, so each locale/time zone/option set is built once. */
const intlFormatterCache = new Map();

/**
 * Formats one date part with the Calendar page's locale in a time zone.
 * @param {Date}   dateObj  Parsed date.
 * @param {string} timeZone Target IANA time zone.
 * @param {Object} options  Intl.DateTimeFormat options.
 * @return {string} Localized date part.
 */
function formatIntlPart( dateObj, timeZone, options ) {
	const locale = state.locale || 'en-US';
	const key = `${ locale }|${ timeZone }|${ JSON.stringify( options ) }`;
	let formatter = intlFormatterCache.get( key );
	if ( ! formatter ) {
		try {
			formatter = new Intl.DateTimeFormat( locale, {
				...options,
				timeZone,
			} );
		} catch {
			formatter = new Intl.DateTimeFormat( 'en-US', {
				...options,
				timeZone,
			} );
		}
		intlFormatterCache.set( key, formatter );
	}
	return formatter.format( dateObj );
}

function formatTimezoneShortName( dateObj, timezone ) {
	if ( timezone === 'UTC' ) {
		return 'UTC';
	}

	try {
		return formatInTimeZone( dateObj, timezone, 'zzz' );
	} catch {
		// Fall through to Intl-based formatting below.
	}

	try {
		const parts = new Intl.DateTimeFormat( undefined, {
			timeZone: timezone,
			timeZoneName: 'short',
		} ).formatToParts( dateObj );
		const timezonePart = parts.find(
			( part ) => part.type === 'timeZoneName'
		);

		return timezonePart?.value || timezone.replace( /_/g, ' ' );
	} catch {
		return timezone.replace( /_/g, ' ' );
	}
}

/**
 * Formats a UTC date string into a specific timezone.
 * @param {string}  utcDateTimeString     UTC date string from the server (e.g., "2025-07-01 14:00:00").
 * @param {string}  displayPreference     The target display preference ('browser_detected', 'event_local', 'UTC', or IANA string).
 * @param {string}  eventSpecificTimezone The event's own timezone.
 * @param {Object}  options               Formatting options.
 * @param {boolean} options.allDay        Whether to render only the civil date.
 * @return {Object} An object with formatted date parts.
 */
export function formatDateTimeInTimezone(
	utcDateTimeString,
	displayPreference,
	eventSpecificTimezone,
	options = {}
) {
	if ( ! utcDateTimeString || typeof utcDateTimeString !== 'string' ) {
		// Return a safe dummy object to prevent "undefined" errors in templates
		return {
			/* translators: Abbreviation for "to be announced"; a date is not set yet. */
			date: __( 'TBA', 'iarf-network' ),
			time: '',
			full: __( 'TBA', 'iarf-network' ),
			dayOfMonth: __( 'TBA', 'iarf-network' ),
			month: '',
			monthShort: '',
			year: '',
			isoDate: '',
			timezone: '',
			timezoneShort: '',
			isAllDay: true,
			isDateMissing: true,
		};
	}

	const isoUtcString = utcDateTimeString.replace( ' ', 'T' ) + 'Z';
	const dateObj = parseISO( isoUtcString );
	if ( isNaN( dateObj ) ) {
		console.warn(
			`Calendar: Invalid date string received: ${ utcDateTimeString }`
		);
		return {
			date: __( 'Invalid Date', 'iarf-network' ),
			time: '',
			full: '',
			dayOfMonth: '',
			month: '',
			monthShort: '',
			year: '',
			isoDate: '',
			timezone: '',
			timezoneShort: '',
			isAllDay: true,
			isDateMissing: true,
		};
	}

	const isAllDay = !! options.allDay;
	let targetTimezoneStr;
	let displayTimezoneLabel = '';

	if ( isAllDay ) {
		targetTimezoneStr = eventSpecificTimezone || 'UTC';
		displayTimezoneLabel = '';
	} else if ( displayPreference === 'event_local' ) {
		// Fix: Ensure we have a fallback if eventSpecificTimezone comes in null/undefined
		targetTimezoneStr = eventSpecificTimezone || 'UTC';
		displayTimezoneLabel = zoneLabel( targetTimezoneStr, dateObj );
	} else if ( displayPreference === 'UTC' ) {
		targetTimezoneStr = 'UTC';
		displayTimezoneLabel = 'UTC';
	} else if ( displayPreference === 'browser_detected' ) {
		targetTimezoneStr = state.detectedTimezone;
		// Beside a time the zone is only named; that it was detected is said once, in the note above the calendar.
		displayTimezoneLabel = zoneLabel( targetTimezoneStr, dateObj );
	} else {
		// IANA string from dropdown
		targetTimezoneStr = displayPreference;
		displayTimezoneLabel = zoneLabel( targetTimezoneStr, dateObj );
	}

	try {
		Intl.DateTimeFormat( undefined, { timeZone: targetTimezoneStr } );
	} catch {
		console.warn(
			`Calendar: Invalid timezone "${ targetTimezoneStr }". Falling back to detected timezone.`
		);
		targetTimezoneStr = state.detectedTimezone;
		displayTimezoneLabel = zoneLabel( state.detectedTimezone, dateObj );
	}

	// English keeps date-fns' unaltered output from before locales were wired
	// in; every other locale formats the three parts through Intl.
	const english = isEnglishLocale();
	const dateOptions = {
		weekday: 'long',
		day: 'numeric',
		month: 'long',
		year: 'numeric',
	};
	const timeOptions = { hour: 'numeric', minute: '2-digit' };
	const datePart = english
		? formatInTimeZone( dateObj, targetTimezoneStr, 'eeee, d MMMM yyyy' )
		: formatIntlPart( dateObj, targetTimezoneStr, dateOptions );
	let timePart = '';
	if ( ! isAllDay ) {
		timePart = english
			? formatInTimeZone( dateObj, targetTimezoneStr, 'h:mm a' )
			: formatIntlPart( dateObj, targetTimezoneStr, timeOptions );
	}
	const monthShortPart = english
		? formatInTimeZone( dateObj, targetTimezoneStr, 'MMM' )
		: formatIntlPart( dateObj, targetTimezoneStr, { month: 'short' } );

	return {
		date: datePart,
		time: timePart,
		dayOfMonth: formatInTimeZone( dateObj, targetTimezoneStr, 'd' ),
		month: formatInTimeZone( dateObj, targetTimezoneStr, 'M' ),
		monthShort: monthShortPart,
		year: formatInTimeZone( dateObj, targetTimezoneStr, 'yyyy' ),
		isoDate: formatInTimeZone( dateObj, targetTimezoneStr, 'yyyy-MM-dd' ),
		timezone: isAllDay ? '' : displayTimezoneLabel,
		timezoneShort: isAllDay
			? ''
			: formatTimezoneShortName( dateObj, targetTimezoneStr ),
		isAllDay,
	};
}

export function formatCoverDateRibbonParts(
	startUtc,
	endUtc,
	displayPreference,
	eventSpecificTimezone,
	options = {}
) {
	const start = formatDateTimeInTimezone(
		startUtc,
		displayPreference,
		eventSpecificTimezone,
		options
	);
	const end =
		endUtc && endUtc !== startUtc
			? formatDateTimeInTimezone(
					endUtc,
					displayPreference,
					eventSpecificTimezone,
					options
				)
			: null;
	const hasDateRange = !! end && start.isoDate !== end.isoDate;
	const startZone = start.timezoneShort || start.timezone;
	const endZone = end?.timezoneShort || end?.timezone || '';
	const timezone =
		endZone && endZone !== startZone
			? `${ startZone }/${ endZone }`
			: startZone;
	let time = '';

	if ( ! options.allDay ) {
		time = end ? `${ start.time } - ${ end.time }` : start.time;
	}

	return {
		day: hasDateRange
			? `${ start.dayOfMonth }-${ end.dayOfMonth }`
			: start.dayOfMonth,
		month:
			hasDateRange && start.monthShort !== end.monthShort
				? `${ start.monthShort }-${ end.monthShort }`
				: start.monthShort,
		time,
		timezone,
		isRange: hasDateRange,
		isAllDay: !! options.allDay,
	};
}
