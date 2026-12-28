import { withRestLocale } from './api';
import { __, sprintf } from './i18n';
import { normalizeSafeUrl } from './utils';

const limits = { DAILY: 366, WEEKLY: 52, MONTHLY: 24, YEARLY: 10 };
const datePattern = /^\d{4}-\d{2}-\d{2}$/;
const localPattern = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/;
const editors = new WeakMap();

function integer( value, min, max ) {
	const text = String( value );
	const number = Number( text );
	if (
		! /^\d+$/.test( text ) ||
		! Number.isInteger( number ) ||
		number < min ||
		number > max
	) {
		throw new Error(
			sprintf( __( 'Enter a whole number between %1$s and %2$s.', 'iarf-network' ), min, max )
		);
	}
	return number;
}

function uniqueNumbers( values, min, max ) {
	const numbers = values
		.map( ( value ) => integer( value, min, max ) )
		.sort( ( a, b ) => a - b );
	if ( new Set( numbers ).size !== numbers.length ) {
		throw new Error( __( 'Remove duplicate recurrence values.', 'iarf-network' ) );
	}
	return numbers;
}

function localTime( value ) {
	const text = String( value || '' );
	if ( ! localPattern.test( text ) ) {
		throw new Error( __( 'Enter both local start and end times.', 'iarf-network' ) );
	}
	const normalized = text.replace( 'T', ' ' );
	return normalized.length === 16 ? normalized + ':00' : normalized;
}

/**
 * Compose the closed recurrence object. The server remains authoritative
 * for valid calendar dates, phase, timezone transitions and the final plan.
 *
 * @param {Object} draft Current form values.
 * @return {Object} Structured recurrence rule.
 */
export function buildWorshipRule( draft ) {
	if ( ! Object.hasOwn( limits, draft.freq ) ) {
		throw new Error( __( 'Choose a recurrence frequency.', 'iarf-network' ) );
	}
	const rule = {
		freq: draft.freq,
		interval: integer( draft.interval, 1, limits[ draft.freq ] ),
	};
	if ( draft.freq === 'WEEKLY' && draft.byweekday.length ) {
		rule.byweekday = uniqueNumbers( draft.byweekday, 1, 7 );
	}
	if ( draft.freq === 'MONTHLY' ) {
		if ( draft.month_mode === 'ordinal' ) {
			const seen = new Set();
			if ( ! draft.byordinal.length || draft.byordinal.length > 35 ) {
				throw new Error(
					__( 'Choose between 1 and 35 ordinal weekday rules.', 'iarf-network' )
				);
			}
			rule.byordinal = draft.byordinal
				.map( ( entry ) => {
					const weekday = integer( entry.weekday, 1, 7 );
					const ordinal =
						String( entry.ordinal ) === '-1'
							? -1
							: integer( entry.ordinal, 1, 5 );
					const key = weekday + ':' + ordinal;
					if ( seen.has( key ) ) {
						throw new Error(
							__( 'Remove duplicate ordinal weekday rules.', 'iarf-network' )
						);
					}
					seen.add( key );
					return { weekday, ordinal };
				} )
				.sort(
					( a, b ) => a.weekday - b.weekday || a.ordinal - b.ordinal
				);
		} else if ( draft.bymonthday.trim() ) {
			rule.bymonthday = uniqueNumbers(
				draft.bymonthday.split( ',' ).map( ( value ) => value.trim() ),
				1,
				31
			);
		}
	}
	if ( draft.season_months.length ) {
		rule.season_months = uniqueNumbers( draft.season_months, 1, 12 );
	}
	const exclusions = draft.exclude_dates
		.trim()
		.split( /[\s,]+/ )
		.filter( Boolean );
	if ( exclusions.length ) {
		if (
			exclusions.length > 100 ||
			exclusions.some( ( date ) => ! datePattern.test( date ) ) ||
			new Set( exclusions ).size !== exclusions.length
		) {
			throw new Error(
				__( 'Enter at most 100 unique excluded dates in YYYY-MM-DD format.', 'iarf-network' )
			);
		}
		rule.exclude_dates = exclusions.sort();
	}
	if ( draft.end_mode === 'count' ) {
		rule.count = integer( draft.count, 1, 100 );
	} else if (
		draft.end_mode === 'until' &&
		datePattern.test( draft.until )
	) {
		rule.until = draft.until;
	} else {
		throw new Error( __( 'Choose a valid inclusive end date.', 'iarf-network' ) );
	}
	return rule;
}

/**
 * Maximum interval for one recurrence frequency, matching the server caps.
 *
 * @param {string} freq Recurrence frequency.
 * @return {number|null} Maximum interval, or null for an unknown frequency.
 */
export function intervalMaxForFreq( freq ) {
	return Object.hasOwn( limits, freq ) ? limits[ freq ] : null;
}

function parseCalendarDate( value ) {
	const match = /^(\d{4})-(\d{2})-(\d{2})/.exec( String( value || '' ) );
	if ( ! match ) {
		return null;
	}
	const parts = {
		year: Number( match[ 1 ] ),
		month: Number( match[ 2 ] ),
		day: Number( match[ 3 ] ),
	};
	const date = new Date( Date.UTC( parts.year, parts.month - 1, parts.day ) );
	if (
		date.getUTCFullYear() !== parts.year ||
		date.getUTCMonth() !== parts.month - 1 ||
		date.getUTCDate() !== parts.day
	) {
		return null;
	}
	return parts;
}

function formatCalendarDate( parts ) {
	return (
		String( parts.year ).padStart( 4, '0' ) +
		'-' +
		String( parts.month ).padStart( 2, '0' ) +
		'-' +
		String( parts.day ).padStart( 2, '0' )
	);
}

function isoWeekday( parts ) {
	const day = new Date(
		Date.UTC( parts.year, parts.month - 1, parts.day )
	).getUTCDay();
	return day === 0 ? 7 : day;
}

function ordinalInMonth( parts ) {
	return Math.ceil( parts.day / 7 );
}

function isLastWeekdayOfMonth( parts ) {
	return (
		parts.day + 7 >
		new Date( Date.UTC( parts.year, parts.month, 0 ) ).getUTCDate()
	);
}

/**
 * Add whole calendar days to a YYYY-MM-DD date.
 *
 * @param {string} value YYYY-MM-DD date (a datetime prefix is accepted).
 * @param {number} days  Whole days to add (may be negative).
 * @return {string|null} Resulting YYYY-MM-DD, or null for an invalid date.
 */
export function addCalendarDays( value, days ) {
	const parts = parseCalendarDate( value );
	if ( ! parts || ! Number.isInteger( days ) ) {
		return null;
	}
	const date = new Date(
		Date.UTC( parts.year, parts.month - 1, parts.day ) + days * 86400000
	);
	return formatCalendarDate( {
		year: date.getUTCFullYear(),
		month: date.getUTCMonth() + 1,
		day: date.getUTCDate(),
	} );
}

/**
 * ISO weekday and ordinal in the month for one calendar date.
 *
 * @param {string} value YYYY-MM-DD date or local datetime.
 * @return {Object|null} { weekday: 1..7 (Monday first), ordinal: 1..5 }.
 */
export function weekdayOrdinalForDate( value ) {
	const parts = parseCalendarDate( value );
	if ( ! parts ) {
		return null;
	}
	return {
		weekday: isoWeekday( parts ),
		ordinal: ordinalInMonth( parts ),
	};
}

/**
 * Whether one candidate date is generated by a built rule, using the same
 * pattern, season and exclusion logic as the server planner. Defaults that
 * the server resolves from the anchor (anchor weekday, anchor month day)
 * are resolved from the anchor date given here; the interval phase is not
 * applied, because a candidate adopted as the new first start is offset
 * zero of its own plan.
 *
 * @param {Object} rule          Built rule from buildWorshipRule().
 * @param {string} anchorDate    Anchor (first start) YYYY-MM-DD.
 * @param {string} candidateDate Candidate YYYY-MM-DD.
 * @return {boolean} Whether the candidate matches the rule pattern.
 */
export function ruleMatchesDate( rule, anchorDate, candidateDate ) {
	const anchor = parseCalendarDate( anchorDate );
	const candidate = parseCalendarDate( candidateDate );
	if ( ! anchor || ! candidate || ! rule ) {
		return false;
	}
	if ( rule.exclude_dates?.includes( formatCalendarDate( candidate ) ) ) {
		return false;
	}
	if (
		rule.season_months?.length &&
		! rule.season_months.includes( candidate.month )
	) {
		return false;
	}
	switch ( rule.freq ) {
		case 'WEEKLY': {
			const weekdays = rule.byweekday?.length
				? rule.byweekday
				: [ isoWeekday( anchor ) ];
			return weekdays.includes( isoWeekday( candidate ) );
		}
		case 'MONTHLY': {
			if ( rule.byordinal?.length ) {
				const weekday = isoWeekday( candidate );
				return rule.byordinal.some(
					( entry ) =>
						entry.weekday === weekday &&
						( entry.ordinal === -1
							? isLastWeekdayOfMonth( candidate )
							: entry.ordinal === ordinalInMonth( candidate ) )
				);
			}
			const monthDays = rule.bymonthday?.length
				? rule.bymonthday
				: [ anchor.day ];
			return monthDays.includes( candidate.day );
		}
		case 'YEARLY':
			return (
				candidate.month === anchor.month && candidate.day === anchor.day
			);
		default:
			return true;
	}
}

/**
 * First date on or after the start that the built rule pattern generates.
 *
 * @param {Object} rule      Built rule from buildWorshipRule().
 * @param {string} startDate YYYY-MM-DD date or local datetime.
 * @return {string|null} First matching YYYY-MM-DD within a year, or null.
 */
export function firstMatchingRuleDate( rule, startDate ) {
	const parts = parseCalendarDate( startDate );
	if ( ! parts ) {
		return null;
	}
	const start = formatCalendarDate( parts );
	for ( let offset = 0; offset <= 366; offset++ ) {
		const candidate = addCalendarDays( start, offset );
		if ( ruleMatchesDate( rule, start, candidate ) ) {
			return candidate;
		}
	}
	return null;
}

/**
 * Why the built rule would not generate the draft's first local start.
 *
 * The server check remains the authority; this only explains a mismatch
 * before preview and offers the first matching date instead.
 *
 * @param {Object} draft Current form values (see buildWorshipRule()).
 * @return {Object|null} Null when the rule generates the first start or the
 *                       draft cannot be built yet; otherwise
 *                       { reason, anchor_date, first_match } with reason one
 *                       of excluded, season, weekday, ordinal or monthday.
 */
export function anchorRuleMismatch( draft ) {
	let rule;
	let anchor;
	try {
		rule = buildWorshipRule( draft );
		anchor = localTime( draft.start_date ).slice( 0, 10 );
	} catch {
		return null;
	}
	const parts = parseCalendarDate( anchor );
	if ( ! parts ) {
		return null;
	}
	let reason = null;
	if ( rule.exclude_dates?.includes( anchor ) ) {
		reason = 'excluded';
	} else if (
		rule.season_months?.length &&
		! rule.season_months.includes( parts.month )
	) {
		reason = 'season';
	} else if ( ! ruleMatchesDate( rule, anchor, anchor ) ) {
		if ( rule.freq === 'WEEKLY' ) {
			reason = 'weekday';
		} else if ( rule.freq === 'MONTHLY' && rule.byordinal?.length ) {
			reason = 'ordinal';
		} else if ( rule.freq === 'MONTHLY' ) {
			reason = 'monthday';
		} else {
			reason = 'weekday';
		}
	}
	if ( ! reason ) {
		return null;
	}
	return {
		reason,
		anchor_date: anchor,
		first_match: firstMatchingRuleDate( rule, anchor ),
	};
}

/**
 * Extract only published catalogue offering identity and reference text.
 * Do not transport room links, contact information or HTML into the editor.
 *
 * @param {Object} response Collection response.
 * @param {string} type     Selected live offering type.
 * @return {Array} Safe display records.
 */
export function catalogueOfferingOptions( response, type ) {
	const records = new Map();
	if ( ! [ 'live_meeting', 'live_broadcast' ].includes( type ) ) {
		return [];
	}
	for ( const group of response?.groups || [] ) {
		for ( const community of group.communities || [] ) {
			const entityId = Number( community.id );
			if ( ! Number.isSafeInteger( entityId ) || entityId < 1 ) {
				continue;
			}
			for ( const entry of community.entries || [] ) {
				if (
					entry.type !== type ||
					typeof entry.id !== 'string' ||
					! /^[a-z0-9][a-z0-9_-]{0,63}$/.test( entry.id )
				) {
					continue;
				}
				const key = entityId + ':' + entry.id;
				records.set( key, {
					key,
					entity_id: entityId,
					offering_id: entry.id,
					community: String(
						community.name_en || community.name || ''
					),
					title: String( entry.title || '' ),
					schedule: String( entry.schedule || '' ),
					timezone: String( entry.timezone || '' ),
				} );
			}
		}
	}
	return Array.from( records.values() );
}

/**
 * A fresh, explicit preview is required before the first publish attempt.
 * Keep an immutable operation key/payload for retries of that attempt.
 *
 * @param {Object} draft    Confirmed form values.
 * @param {Array}  selected Selected offering identities.
 * @param {number} category Configured worship category.
 * @return {Object} Native create payload without the retry key.
 */
export function worshipSeriesPayload( draft, selected, category ) {
	const start = localTime( draft.start_date );
	const end = localTime( draft.end_date );
	if ( end <= start ) {
		throw new Error( __( 'The first local end must be later than its start.', 'iarf-network' ) );
	}
	if (
		! draft.title.trim() ||
		! draft.description.trim() ||
		! draft.organiser_type ||
		! draft.event_timezone.trim()
	) {
		throw new Error(
			__( 'Complete the service title, description, organiser type and time zone.', 'iarf-network' )
		);
	}
	if (
		! Number.isSafeInteger( category ) ||
		category < 1 ||
		! selected.length ||
		selected.length > 20
	) {
		throw new Error( __( 'Select between 1 and 20 published offerings.', 'iarf-network' ) );
	}
	return {
		title: draft.title.trim(),
		description: draft.description.trim(),
		organiser_type: draft.organiser_type,
		start_date: start,
		end_date: end,
		event_timezone: draft.event_timezone.trim(),
		category_id: category,
		location_type: 'online',
		status: 'approved',
		is_recurring: true,
		has_sessions: false,
		all_day: false,
		login_not_required: false,
		requires_registration: false,
		bypass_requirements: true,
		notification_policy: {
			announcements: 'suppress',
			reminders: 'suppress',
		},
		worship_links: selected
			.map( ( entry ) => ( {
				entity_id: entry.entity_id,
				offering_id: entry.offering_id,
			} ) )
			.sort(
				( a, b ) =>
					a.entity_id - b.entity_id ||
					a.offering_id.localeCompare( b.offering_id )
			),
		worship_recurrence_rule: buildWorshipRule( draft ),
	};
}

const revisionActions = {
	keep: () => __( 'Keep existing date', 'iarf-network' ),
	preserve_exception: () => __( 'Keep individual correction', 'iarf-network' ),
	update_time: () => __( 'Change time', 'iarf-network' ),
	cancel: () => __( 'Cancel existing date', 'iarf-network' ),
	add: () => __( 'Add new date', 'iarf-network' ),
	keep_cancelled: () => __( 'Keep cancelled', 'iarf-network' ),
};
const fingerprintPattern = /^sha256:[a-f0-9]{64}$/;

/**
 * Read the authoritative staff-only managed series summary.
 * @param {Object} event Staff edit-context event.
 * @return {Object|null} Verified editor identity.
 */
export function revisionSeriesContext( event ) {
	const summary = event?.worship_series;
	if (
		event?.worship_series_managed !== true ||
		event?.worship_series_locked !== true ||
		! summary ||
		! /^rec-[a-z0-9]{1,32}$/.test( summary.recurrence_id ) ||
		summary.recurrence_id !== event.recurrence_id ||
		! Number.isSafeInteger( summary.revision ) ||
		summary.revision < 1 ||
		! Array.isArray( summary.slots ) ||
		summary.slots.length < 1 ||
		summary.slots.length > 100 ||
		! localPattern.test( summary.first_start_local ) ||
		typeof summary.zone !== 'string' ||
		! summary.zone
	) {
		return null;
	}
	const schedule = summary.latest_revision || summary;
	if (
		schedule.zone !== summary.zone ||
		! localPattern.test( schedule.first_start_local ) ||
		! localPattern.test( schedule.first_end_local ) ||
		! Object.hasOwn( limits, schedule.rule?.freq ) ||
		( summary.latest_revision &&
			! datePattern.test( schedule.effective_from ) )
	) {
		return null;
	}
	return {
		recurrence_id: summary.recurrence_id,
		revision: summary.revision,
		zone: summary.zone,
		anchor: summary.first_start_local.slice( 0, 10 ),
		schedule,
		slots: summary.slots,
	};
}

/**
 * Compose a closed revision body without changing existing event content.
 * @param {Object} draft    Current form values.
 * @param {Array}  selected Selected offering identities.
 * @param {Object} context  Authoritative series identity.
 * @return {Object} Revision preview body.
 */
export function worshipRevisionPayload( draft, selected, context ) {
	const start = localTime( draft.start_date );
	const end = localTime( draft.end_date );
	if (
		! context ||
		draft.event_timezone !== context.zone ||
		! datePattern.test( draft.effective_from ) ||
		draft.effective_from < context.anchor ||
		draft.effective_from <
			( context.schedule.effective_from || context.anchor ) ||
		start.slice( 0, 10 ) < draft.effective_from ||
		end <= start
	) {
		throw new Error(
			__( 'Choose a valid effective date and later local end, retaining the original time zone.', 'iarf-network' )
		);
	}
	const body = {
		expected_revision: context.revision,
		effective_from: draft.effective_from,
		replacement: {
			rule: buildWorshipRule( draft ),
			first_start_local: start,
			first_end_local: end,
		},
	};
	if ( draft.include_additions ) {
		const title = String( draft.title || '' ).trim();
		const description = String( draft.description || '' ).trim();
		const language = String( draft.content_language || '' ).trim();
		if (
			! title ||
			! description ||
			! draft.organiser_type ||
			! /^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/.test( language ) ||
			! selected.length ||
			selected.length > 20
		) {
			throw new Error(
				__( 'Review the new event title, description, organiser type, language and offerings.', 'iarf-network' )
			);
		}
		body.new_slot_template = {
			title,
			description,
			organiser_type: draft.organiser_type,
			organiser_detail: String( draft.organiser_detail || '' ).trim(),
			content_language: language,
			worship_links: selected
				.map( ( entry ) => ( {
					entity_id: entry.entity_id,
					offering_id: entry.offering_id,
				} ) )
				.sort(
					( a, b ) =>
						a.entity_id - b.entity_id ||
						a.offering_id.localeCompare( b.offering_id )
				),
		};
	}
	return body;
}

/**
 * Verify the complete preview envelope before enabling confirmation.
 * @param {Object} data    Server response.
 * @param {Object} context Series identity.
 * @param {Object} payload Submitted preview body.
 * @return {boolean} Whether the preview is structurally usable.
 */
export function validRevisionPreview( data, context, payload ) {
	if (
		! data ||
		data.recurrence_id !== context.recurrence_id ||
		data.revision !== context.revision ||
		data.zone !== context.zone ||
		data.effective_from !== payload.effective_from ||
		! fingerprintPattern.test( data.preview_fingerprint ) ||
		typeof data.can_apply !== 'boolean' ||
		data.checked?.complete !== true ||
		! Array.isArray( data.actions ) ||
		! data.actions.length ||
		data.actions.length > 100 ||
		! Array.isArray( data.blockers )
	) {
		return false;
	}
	const counts = Object.fromEntries(
		Object.keys( revisionActions ).map( ( action ) => [ action, 0 ] )
	);
	let previous = '';
	for ( const action of data.actions ) {
		if (
			! action ||
			! Object.hasOwn( revisionActions, action.action ) ||
			! datePattern.test( action.local_date ) ||
			action.local_date <= previous ||
			( action.action !== 'add' &&
				( ! Number.isSafeInteger( action.event_id ) ||
					action.event_id < 1 ) ) ||
			( [ 'add', 'update_time' ].includes( action.action ) &&
				( ! localPattern.test( action.after_start_utc ) ||
					! localPattern.test( action.after_end_utc ) ) ) ||
			( [ 'update_time', 'preserve_exception' ].includes(
				action.action
			) &&
				( ! localPattern.test( action.before_start_utc ) ||
					! localPattern.test( action.before_end_utc ) ) )
		) {
			return false;
		}
		previous = action.local_date;
		counts[ action.action ]++;
	}
	if (
		Object.entries( counts ).some(
			( [ action, count ] ) => data.counts?.[ action ] !== count
		) ||
		data.counts?.total !== data.actions.length ||
		data.counts?.resulting_slots !== data.actions.length ||
		( data.can_apply &&
			( data.blocker !== null || data.blockers.length !== 0 ) )
	) {
		return false;
	}
	if ( data.can_apply && counts.add > 0 ) {
		const template = data.addition_template;
		if (
			! payload.new_slot_template ||
			! template ||
			! template.title ||
			! template.content_language ||
			! Array.isArray( template.worship_links ) ||
			! template.worship_links.length
		) {
			return false;
		}
	}
	return true;
}

/**
 * Confirm success for precisely the reviewed revision.
 * @param {Object} receipt Apply receipt.
 * @param {Object} context Series identity.
 * @param {Object} preview Reviewed preview.
 * @return {boolean} Whether application was confirmed.
 */
export function confirmedRevisionReceipt( receipt, context, preview ) {
	return (
		receipt?.applied === true &&
		receipt.recurrence_id === context.recurrence_id &&
		receipt.previous_revision === context.revision &&
		receipt.revision === context.revision + 1 &&
		receipt.preview_fingerprint === preview.preview_fingerprint &&
		receipt.notifications_sent === false &&
		Array.isArray( receipt.event_ids ) &&
		receipt.event_ids.length === preview.counts.resulting_slots &&
		new Set( receipt.event_ids ).size === receipt.event_ids.length &&
		receipt.event_ids.every(
			( id ) => Number.isSafeInteger( id ) && id > 0
		)
	);
}

function localDateToday( zone ) {
	const parts = new Intl.DateTimeFormat( 'en-GB', {
		timeZone: zone,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
	} ).formatToParts( new Date() );
	const values = Object.fromEntries(
		parts.map( ( part ) => [ part.type, part.value ] )
	);
	return values.year + '-' + values.month + '-' + values.day;
}

function displayRevisionTime( utc, zone ) {
	if ( ! utc ) {
		return '';
	}
	try {
		return new Intl.DateTimeFormat( 'en-GB', {
			timeZone: zone,
			dateStyle: 'medium',
			timeStyle: 'short',
		} ).format( new Date( utc.replace( ' ', 'T' ) + 'Z' ) );
	} catch {
		return utc + ' UTC';
	}
}

function revisionUrl( panel, kind, context ) {
	const raw =
		kind === 'preview'
			? panel.dataset.revisionPreviewUrl
			: panel.dataset.revisionApplyUrl;
	if ( ! raw?.includes( 'rec-placeholder' ) ) {
		throw new Error( __( 'The series revision endpoint is unavailable.', 'iarf-network' ) );
	}
	return sameOriginUrl(
		raw.replace( 'rec-placeholder', context.recurrence_id )
	);
}

function sameOriginUrl( raw ) {
	const url = new URL( raw, window.location.href );
	if (
		url.origin !== window.location.origin ||
		! [ 'http:', 'https:' ].includes( url.protocol )
	) {
		throw new Error( __( 'The worship API is not on this site.', 'iarf-network' ) );
	}
	return url;
}

// Codes that mean the series, or the schedule read for it, changed since staff read it.
const staleRevisionCodes = new Set( [
	'iarf_cal_worship_series_revision_conflict',
	'iarf_cal_worship_series_revision_preview_stale',
	'iarf_cal_worship_series_reconciliation_stale_fingerprint',
] );

/**
 * What a failed revision request means for the form.
 * 'stale': the series changed since staff read it, so they reopen it.
 * 'refused': the server wrote nothing, so the form stays open with what was typed.
 * 'uncertain': no answer, a server error, or a receipt that cannot be confirmed; staff reopen it and check.
 * @param {Error} error The error from requestJson or fetch.
 * @return {string} 'stale', 'refused' or 'uncertain'.
 */
export function revisionFailure( error ) {
	if (
		staleRevisionCodes.has( error.code ) ||
		error.details?.committed === true
	) {
		return 'stale';
	}
	if ( error.status >= 400 && error.status < 500 ) {
		return 'refused';
	}
	return 'uncertain';
}

/**
 * A UTC date and time from the server, shown in the series time zone.
 * @param {string} utc  Server time, 'Y-m-d H:i:s' in UTC.
 * @param {string} zone IANA time zone name.
 * @return {string} The local date and time.
 */
function localDateTime( utc, zone ) {
	const date = new Date( `${ String( utc ).replace( ' ', 'T' ) }Z` );
	if ( Number.isNaN( date.getTime() ) ) {
		return String( utc );
	}
	try {
		return new Intl.DateTimeFormat( undefined, {
			dateStyle: 'medium',
			timeStyle: 'short',
			timeZone: zone,
		} ).format( date );
	} catch {
		return `${ utc } UTC`;
	}
}

/**
 * Adds a line for each clash of a blocked revision. An existing event is named by its title and linked
 * to its page when the server gives them, and by its id otherwise. Two dates of this series that overlap
 * are named by their dates. Each line gives the local times.
 * @param {Element}       container The list to add to.
 * @param {Array<Object>} blockers  Blockers from the server.
 * @param {string}        zone      The series time zone.
 */
export function appendClashes( container, blockers, zone ) {
	for ( const blocker of blockers ) {
		const conflicts = Array.isArray( blocker?.conflicts )
			? blocker.conflicts.slice( 0, 50 )
			: [];
		for ( const conflict of conflicts ) {
			const line = document.createElement( 'p' );
			if ( Array.isArray( conflict.left_utc ) ) {
				line.textContent = sprintf(
					__( '%1$s and %2$s overlap: %3$s to %4$s', 'iarf-network' ),
					String( conflict.left ?? '' ),
					String( conflict.right ?? '' ),
					localDateTime( conflict.left_utc[ 0 ], zone ),
					localDateTime( conflict.left_utc[ 1 ], zone )
				);
			} else {
				const name =
					conflict.event_title ||
					sprintf(
						__( 'Event #%s', 'iarf-network' ),
						String( conflict.event_id ?? '' )
					);
				const href = normalizeSafeUrl( conflict.event_url );
				if ( href ) {
					const link = document.createElement( 'a' );
					link.href = href;
					link.textContent = name;
					line.append( link );
				} else {
					line.append( name );
				}
				line.append(
					' ',
					sprintf(
						__( '(existing %1$s, proposed %2$s)', 'iarf-network' ),
						localDateTime(
							String( conflict.event_start_utc ?? '' ),
							zone
						),
						localDateTime(
							String( conflict.preview_start_utc ?? '' ),
							zone
						)
					)
				);
			}
			container.append( line );
		}
	}
}

async function requestJson( panel, raw, options = {} ) {
	const url = sameOriginUrl( raw );
	const response = await fetch( withRestLocale( url.href ), {
		...options,
		credentials: 'same-origin',
		headers: {
			'X-WP-Nonce': panel.dataset.restNonce,
			'Content-Type': 'application/json',
		},
	} );
	const data = await response.json().catch( () => null );
	if ( ! response.ok || ! data ) {
		const error = new Error(
			data?.message || __( 'The server response could not be confirmed.', 'iarf-network' )
		);
		error.status = response.status;
		error.details = data?.data;
		error.code = data?.code;
		throw error;
	}
	return data;
}

function newKey() {
	const bytes = crypto.getRandomValues( new Uint8Array( 16 ) );
	return (
		'worship-ui-' +
		Array.from( bytes, ( byte ) =>
			byte.toString( 16 ).padStart( 2, '0' )
		).join( '' )
	);
}

function createEditor( panel ) {
	const form = panel.querySelector( 'form' );
	const q = ( selector ) => panel.querySelector( selector );
	const field = ( name ) => form.elements.namedItem( name );
	const checked = ( name ) =>
		Array.from(
			form.querySelectorAll( 'input[name="' + name + '"]:checked' ),
			( el ) => el.value
		);
	const searchStatus = q( '[data-series-search-status]' );
	const status = q( '[data-series-status]' );
	const publish = q( '[data-series-publish]' );
	const preview = q( '[data-series-preview]' );
	const confirm = q( '[data-series-confirm]' );
	const reviewPanel = q( '[data-series-review]' );
	const selected = new Map();
	let options = [];
	let review = null;
	let pending = null;
	let busy = false;
	let searchVersion = 0;
	let page = 1;
	let totalPages = 1;
	let searchTerm = '';
	let searchType = 'live_meeting';
	let services = null;
	let revision = null;
	let revisionNeedsReload = false;

	function visible( selector, show ) {
		q( selector ).hidden = ! show;
	}

	function updatePublish() {
		publish.disabled =
			busy ||
			revisionNeedsReload ||
			( ! pending && ( ! review?.can_create || ! confirm.checked ) );
		publish.textContent = revision
			? __( 'Apply reviewed schedule changes', 'iarf-network' )
			: __( 'Publish reviewed dates', 'iarf-network' );
		if ( pending ) {
			publish.textContent = __( 'Retry the same publication request', 'iarf-network' );
		}
		preview.disabled = busy || Boolean( pending ) || revisionNeedsReload;
	}

	function invalidate() {
		if ( pending || revisionNeedsReload ) {
			return;
		}
		review = null;
		confirm.checked = false;
		reviewPanel.hidden = true;
		status.textContent = '';
		updatePublish();
	}

	function lock( locked ) {
		locked = locked || revisionNeedsReload;
		const additions = ! revision || field( 'include_additions' ).checked;
		for ( const fieldset of panel.querySelectorAll(
			'[data-series-inputs]'
		) ) {
			const hidden =
				( fieldset.hasAttribute( 'data-revision-only' ) &&
					! revision ) ||
				( fieldset.hasAttribute( 'data-series-content' ) &&
					! additions );
			fieldset.hidden = hidden;
			fieldset.disabled = locked || hidden;
		}
		const revisionFields = q( '[data-revision-template-fields]' );
		revisionFields.hidden = ! revision;
		for ( const input of revisionFields.querySelectorAll(
			'input, select'
		) ) {
			input.disabled = ! revision || ! additions || locked;
		}
		confirm.disabled = locked || revisionNeedsReload;
	}

	function addOrdinal( preset = null ) {
		const rows = q( '[data-series-ordinal-rows]' );
		if ( rows.children.length >= 35 ) {
			return;
		}
		const fragment = q(
			'[data-series-ordinal-template]'
		).content.cloneNode( true );
		if (
			preset &&
			Number.isInteger( preset.weekday ) &&
			Number.isInteger( preset.ordinal )
		) {
			const ordinalSelect = fragment.querySelector(
				'[data-series-ordinal]'
			);
			const weekdaySelect = fragment.querySelector(
				'[data-series-ordinal-weekday]'
			);
			if ( ordinalSelect ) {
				ordinalSelect.value = String( preset.ordinal );
			}
			if ( weekdaySelect ) {
				weekdaySelect.value = String( preset.weekday );
			}
		}
		fragment.querySelector( '[data-series-remove-ordinal]' ).onclick = (
			event
		) => {
			event.target.closest( '[data-series-ordinal-row]' ).remove();
			invalidate();
		};
		rows.append( fragment );
		invalidate();
	}

	function fullDateLabel( value ) {
		const parts = parseCalendarDate( value );
		if ( ! parts ) {
			return value;
		}
		const date = new Date(
			Date.UTC( parts.year, parts.month - 1, parts.day )
		);
		try {
			return new Intl.DateTimeFormat(
				document.documentElement.lang || undefined,
				{
					timeZone: 'UTC',
					dateStyle: 'full',
				}
			).format( date );
		} catch {
			return value;
		}
	}

	function updateAnchorGuidance() {
		const box = q( '[data-series-anchor-guidance]' );
		if ( ! box ) {
			return;
		}
		const messageEl = box.querySelector( '[data-series-anchor-message]' );
		const button = box.querySelector( '[data-series-use-first-matching]' );
		let guidance = null;
		try {
			guidance = anchorRuleMismatch( formDraft() );
		} catch {
			guidance = null;
		}
		if ( ! guidance ) {
			box.hidden = true;
			if ( messageEl ) {
				messageEl.textContent = '';
			}
			return;
		}
		const { __, sprintf } = window.wp.i18n;
		if ( messageEl ) {
			messageEl.textContent = guidance.first_match
				? sprintf(
						/* translators: %s: a full date, such as Sunday 3 January 2027. */
						__(
							'The first start does not follow the rule. The first date that does is %s.',
							'iarf-network'
						),
						fullDateLabel( guidance.first_match )
					)
				: __(
						'No date in the next year follows the rule. Change the rule or the first start.',
						'iarf-network'
					);
		}
		if ( button ) {
			button.hidden = ! guidance.first_match;
		}
		box.hidden = false;
	}

	function syncRuleControls() {
		const freq = field( 'freq' ).value;
		const monthly = freq === 'MONTHLY';
		const ordinal = monthly && field( 'month_mode' ).value === 'ordinal';
		const maxInterval = intervalMaxForFreq( freq );
		if ( maxInterval ) {
			field( 'interval' ).max = maxInterval;
		}
		visible( '[data-series-weekly]', freq === 'WEEKLY' );
		visible( '[data-series-monthly]', monthly );
		visible( '[data-series-month-days]', ! ordinal );
		visible( '[data-series-ordinal-panel]', ordinal );
		if ( ordinal && ! q( '[data-series-ordinal-rows]' ).children.length ) {
			// The default row follows the first local start: its weekday and
			// its actual ordinal in that month.
			addOrdinal( weekdayOrdinalForDate( field( 'start_date' )?.value ) );
		}
		const useCount = field( 'end_mode' ).value === 'count';
		visible( '[data-series-count]', useCount );
		visible( '[data-series-until]', ! useCount );
		field( 'count' ).disabled = ! useCount;
		field( 'until' ).disabled = useCount;
		field( 'until' ).required = ! useCount;
		updateAnchorGuidance();
	}

	function renderOption( entry, isSelected ) {
		const wrapper = document.createElement( 'div' );
		wrapper.className = 'iarf-cal-form-group';
		const title = document.createElement( 'strong' );
		title.textContent = entry.community + ' — ' + entry.title;
		const reference = document.createElement( 'p' );
		reference.textContent =
			[ entry.schedule, entry.timezone ]
				.filter( Boolean )
				.join( ' · ' ) || __( 'No schedule or time zone supplied.', 'iarf-network' );
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'iarf-cal-action-btn';
		button.textContent = isSelected ? __( 'Remove', 'iarf-network' ) : __( 'Select offering', 'iarf-network' );
		button.disabled =
			! isSelected &&
			( selected.has( entry.key ) || selected.size >= 20 );
		button.onclick = () => {
			if ( pending || busy ) {
				return;
			}
			if ( isSelected ) {
				selected.delete( entry.key );
			} else if ( selected.size < 20 ) {
				selected.set( entry.key, entry );
			}
			renderSelections();
			invalidate();
		};
		wrapper.append( title, reference, button );
		return wrapper;
	}

	function renderSelections() {
		const list = q( '[data-series-selected]' );
		list.replaceChildren(
			...Array.from( selected.values(), ( entry ) =>
				renderOption( entry, true )
			)
		);
		if ( ! selected.size ) {
			list.textContent = __( 'No offerings selected.', 'iarf-network' );
		}
		q( '[data-series-results]' ).replaceChildren(
			...options.map( ( entry ) => renderOption( entry, false ) )
		);
	}

	async function search( targetPage, fresh = false ) {
		if ( pending || busy ) {
			return;
		}
		if ( fresh ) {
			searchTerm = q( '#iarf-cal-series-search' ).value.trim();
			searchType = q( '#iarf-cal-series-offering-type' ).value;
			if ( ! searchTerm ) {
				searchStatus.textContent =
					__( 'Enter a congregation or service name.', 'iarf-network' );
				return;
			}
		}
		const version = ++searchVersion;
		searchStatus.textContent = __( 'Searching the directory…', 'iarf-network' );
		q( '[data-series-prev]' ).disabled = true;
		q( '[data-series-next]' ).disabled = true;
		try {
			const url = sameOriginUrl( panel.dataset.catalogueUrl );
			for ( const [ key, value ] of Object.entries( {
				search: searchTerm,
				type: searchType,
				page: targetPage,
				per_page: 10,
			} ) ) {
				url.searchParams.set( key, value );
			}
			const result = await requestJson( panel, url );
			if ( version !== searchVersion || pending ) {
				return;
			}
			options = catalogueOfferingOptions( result, searchType );
			page = Number( result.page ) || 1;
			totalPages = Number( result.total_pages ) || 1;
			renderSelections();
			searchStatus.textContent = options.length
				? sprintf( __( 'Page %1$s of %2$s', 'iarf-network' ), page, totalPages )
				: __( 'No matching published live offerings on this page.', 'iarf-network' );
		} catch ( error ) {
			if ( version === searchVersion ) {
				options = [];
				renderSelections();
				searchStatus.textContent = error.message;
			}
		} finally {
			if ( version === searchVersion ) {
				q( '[data-series-prev]' ).disabled = page <= 1;
				q( '[data-series-next]' ).disabled = page >= totalPages;
			}
		}
	}

	function formDraft() {
		const draft = Object.fromEntries( new FormData( form ) );
		draft.byweekday = checked( 'byweekday' );
		draft.season_months = checked( 'season_months' );
		draft.byordinal = Array.from(
			panel.querySelectorAll( '[data-series-ordinal-row]' ),
			( row ) => ( {
				ordinal: row.querySelector( '[data-series-ordinal]' ).value,
				weekday: row.querySelector( '[data-series-ordinal-weekday]' )
					.value,
			} )
		);
		return draft;
	}

	function currentPayload() {
		const draft = formDraft();
		if ( revision ) {
			return worshipRevisionPayload(
				draft,
				Array.from( selected.values() ),
				revision
			);
		}
		return worshipSeriesPayload(
			draft,
			Array.from( selected.values() ),
			Number( panel.dataset.category )
		);
	}

	function renderRevisionPreview( data, payload ) {
		if ( ! validRevisionPreview( data, revision, payload ) ) {
			throw new Error(
				__( 'The server did not return a valid revision preview.', 'iarf-network' )
			);
		}
		review = { payload, data, can_create: data.can_apply };
		const dates = data.actions.map( ( action ) => {
			const li = document.createElement( 'li' );
			const label = document.createElement( 'strong' );
			label.textContent =
				action.local_date + ' · ' + ( revisionActions[ action.action ]?.() ?? '' );
			li.append( label );
			const before = displayRevisionTime(
				action.before_start_utc,
				revision.zone
			);
			const beforeEnd = displayRevisionTime(
				action.before_end_utc,
				revision.zone
			);
			const after = displayRevisionTime(
				action.after_start_utc,
				revision.zone
			);
			const afterEnd = displayRevisionTime(
				action.after_end_utc,
				revision.zone
			);
			if ( before || after ) {
				const detail = document.createElement( 'p' );
				detail.textContent = [
					before ? sprintf( __( 'Existing: %1$s – %2$s', 'iarf-network' ), before, beforeEnd ) : '',
					after ? sprintf( __( 'Proposed: %1$s – %2$s', 'iarf-network' ), after, afterEnd ) : '',
				]
					.filter( Boolean )
					.join( ' · ' );
				li.append( detail );
			}
			return li;
		} );
		q( '[data-series-dates]' ).replaceChildren( ...dates );
		const conflicts = q( '[data-series-conflicts]' );
		conflicts.replaceChildren();
		if ( ! data.can_apply ) {
			const notice = document.createElement( 'p' );
			notice.textContent =
				__( 'Changes blocked. Review the following before applying:', 'iarf-network' );
			conflicts.append( notice );
			for ( const blocker of data.blockers.slice( 0, 10 ) ) {
				const item = document.createElement( 'p' );
				item.textContent = [
					blocker.local_date,
					blocker.message || blocker.code,
				]
					.filter( Boolean )
					.join( ': ' );
				conflicts.append( item );
			}
			appendClashes(
				conflicts,
				data.blockers.slice( 0, 10 ),
				payload.event_timezone
			);
		}
		const templatePanel = q( '[data-series-reviewed-template]' );
		templatePanel.replaceChildren();
		if ( data.addition_template && data.counts.add > 0 ) {
			const template = data.addition_template;
			const heading = document.createElement( 'strong' );
			heading.textContent =
				sprintf( __( 'Reviewed details for %s new dates', 'iarf-network' ), data.counts.add );
			const description = document.createElement( 'p' );
			description.textContent = [
				template.title,
				template.description,
				sprintf( __( 'Language: %s', 'iarf-network' ), template.content_language ),
				sprintf( __( 'Organiser: %s', 'iarf-network' ), template.organiser_type ),
				template.organiser_detail,
			]
				.filter( Boolean )
				.join( ' · ' );
			const links = document.createElement( 'ul' );
			for ( const link of template.worship_links ) {
				const li = document.createElement( 'li' );
				const key = link.entity_id + ':' + link.offering_id;
				const entry = selected.get( key );
				li.textContent = entry
					? entry.community + ' · ' + entry.title + ' (' + key + ')'
					: key;
				links.append( li );
			}
			templatePanel.append( heading, description, links );
		}
		reviewPanel.hidden = false;
		status.textContent =
			[
				sprintf( __( '%s time changes', 'iarf-network' ), data.counts.update_time ),
				sprintf( __( '%s cancellations', 'iarf-network' ), data.counts.cancel ),
				sprintf( __( '%s additions', 'iarf-network' ), data.counts.add ),
				sprintf( __( '%s retained dates', 'iarf-network' ), data.counts.keep + data.counts.preserve_exception + data.counts.keep_cancelled ),
			].join( ' · ' ) + '. ' + sprintf( __( 'Times shown in %s.', 'iarf-network' ), revision.zone );
	}

	async function runPreview() {
		if (
			busy ||
			pending ||
			revisionNeedsReload ||
			! form.reportValidity()
		) {
			return;
		}
		invalidate();
		let payload;
		try {
			payload = currentPayload();
		} catch ( error ) {
			status.textContent = error.message;
			return;
		}
		busy = true;
		lock( true );
		updatePublish();
		status.textContent = __( 'Checking the schedule and existing events…', 'iarf-network' );
		try {
			if ( revision ) {
				const data = await requestJson(
					panel,
					revisionUrl( panel, 'preview', revision ),
					{
						method: 'POST',
						body: JSON.stringify( payload ),
					}
				);
				renderRevisionPreview( data, payload );
				return;
			}
			const body = Object.fromEntries(
				[
					'start_date',
					'end_date',
					'event_timezone',
					'worship_recurrence_rule',
					'worship_links',
				].map( ( key ) => [ key, payload[ key ] ] )
			);
			const data = await requestJson( panel, panel.dataset.previewUrl, {
				method: 'POST',
				body: JSON.stringify( body ),
			} );
			if (
				! Array.isArray( data.occurrences ) ||
				! Number.isInteger( data.count ) ||
				data.count !== data.occurrences.length ||
				data.count < 1 ||
				data.count > 100 ||
				data.occurrences.some(
					( occurrence ) =>
						! localPattern.test( occurrence.start_local ) ||
						! localPattern.test( occurrence.end_local )
				)
			) {
				throw new Error(
					__( 'The server did not return a valid bounded schedule.', 'iarf-network' )
				);
			}
			review = {
				payload,
				can_create:
					data.can_create === true &&
					Array.isArray( data.conflicts ) &&
					data.conflicts.length === 0,
			};
			const dates = data.occurrences.map( ( occurrence ) => {
				const li = document.createElement( 'li' );
				li.textContent =
					occurrence.start_local + ' – ' + occurrence.end_local;
				return li;
			} );
			q( '[data-series-dates]' ).replaceChildren( ...dates );
			const conflicts = q( '[data-series-conflicts]' );
			conflicts.replaceChildren();
			if ( ! review.can_create ) {
				const notice = document.createElement( 'p' );
				// An incomplete check says why, and what to do about it.
				notice.textContent =
					data.conflict_check?.message ||
					__( 'Publication blocked: existing or unverified Calendar records need review.', 'iarf-network' );
				conflicts.append( notice );
				for ( const conflict of Array.isArray( data.conflicts )
					? data.conflicts.slice( 0, 100 )
					: [] ) {
					appendClashes(
						conflicts,
						[ { conflicts: [ conflict ] } ],
						payload.event_timezone
					);
					const detail = [
						conflict.match || '',
						conflict.state || '',
						conflict.series_id || '',
						conflict.reason || conflict.code || '',
					]
						.filter( Boolean )
						.join( ' · ' );
					if ( detail ) {
						conflicts.lastElementChild.append( ' · ' + detail );
					}
				}
			}
			reviewPanel.hidden = false;
			status.textContent =
				sprintf( __( '%1$s dated occurrences in %2$s. Review each local date and time.', 'iarf-network' ), data.count, payload.event_timezone );
		} catch ( error ) {
			review = null;
			status.textContent = error.message;
			if ( revision && revisionFailure( error ) === 'stale' ) {
				revisionNeedsReload = true;
				status.textContent +=
					' ' + __( 'Reopen this series to read its current revision.', 'iarf-network' );
			}
		} finally {
			busy = false;
			lock( false );
			syncRuleControls();
			updatePublish();
		}
	}

	async function applyRevision() {
		if (
			revisionNeedsReload ||
			! review?.can_create ||
			! confirm.checked
		) {
			return;
		}
		const reviewed = review;
		try {
			if (
				JSON.stringify( currentPayload() ) !==
				JSON.stringify( reviewed.payload )
			) {
				invalidate();
				status.textContent =
					__( 'The schedule changed. Preview it again before applying.', 'iarf-network' );
				return;
			}
		} catch ( error ) {
			status.textContent = error.message;
			return;
		}
		busy = true;
		lock( true );
		updatePublish();
		status.textContent = __( 'Applying the reviewed schedule changes…', 'iarf-network' );
		try {
			const receipt = await requestJson(
				panel,
				revisionUrl( panel, 'apply', revision ),
				{
					method: 'POST',
					body: JSON.stringify( {
						...reviewed.payload,
						preview_fingerprint: reviewed.data.preview_fingerprint,
					} ),
				}
			);
			if (
				! confirmedRevisionReceipt( receipt, revision, reviewed.data )
			) {
				throw new Error(
					__( 'The revision receipt could not be confirmed.', 'iarf-network' )
				);
			}
			review = null;
			services.saved( receipt );
		} catch ( error ) {
			review = null;
			confirm.checked = false;
			if ( revisionFailure( error ) === 'refused' ) {
				// Nothing was written: the form stays open with what was typed, and staff preview again.
				status.textContent = error.message;
				const blockers = Array.isArray( error.details?.blockers )
					? error.details.blockers
					: error.details?.blocker
						? [ error.details.blocker ]
						: [];
				const conflicts = panel.querySelector( '[data-series-conflicts]' );
				if ( conflicts ) {
					conflicts.replaceChildren();
					appendClashes(
						conflicts,
						blockers.slice( 0, 10 ),
						reviewed.payload.event_timezone
					);
				}
			} else {
				// A stale or uncertain result always requires a fresh staff read.
				revisionNeedsReload = true;
				status.textContent =
					error.message +
					' ' + __( 'Reopen this series and inspect its current state before trying again.', 'iarf-network' );
			}
		} finally {
			busy = false;
			lock( false );
			syncRuleControls();
			updatePublish();
		}
	}

	async function submit( event ) {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		if ( revision ) {
			await applyRevision();
			return;
		}
		if ( ! pending ) {
			if ( ! review?.can_create || ! confirm.checked ) {
				return;
			}
			try {
				if (
					JSON.stringify( currentPayload() ) !==
					JSON.stringify( review.payload )
				) {
					invalidate();
					status.textContent =
						__( 'The schedule changed. Check it again before publishing.', 'iarf-network' );
					return;
				}
				pending = { ...review.payload, idempotency_key: newKey() };
			} catch ( error ) {
				status.textContent = error.message;
				return;
			}
		}
		busy = true;
		lock( true );
		updatePublish();
		status.textContent = __( 'Publishing the reviewed dates…', 'iarf-network' );
		try {
			const url = sameOriginUrl( panel.dataset.createUrl );
			url.searchParams.set( '_minimal', 'true' );
			const result = await requestJson( panel, url, {
				method: 'POST',
				body: JSON.stringify( pending ),
			} );
			const receipt = result.worship_series_receipt;
			if (
				! result.id ||
				! receipt?.managed ||
				! Array.isArray( receipt.event_ids ) ||
				receipt.event_count !== receipt.event_ids.length ||
				receipt.event_count < 1
			) {
				throw new Error(
					__( 'The publication receipt could not be confirmed.', 'iarf-network' )
				);
			}
			pending = null;
			review = null;
			services.saved( receipt );
		} catch ( error ) {
			// Only release a known rejected/rolled-back attempt. An uncertain
			// result retains the exact request and key for explicit retry.
			const rolledBack =
				error.details?.rolled_back === true &&
				error.details?.committed === false;
			const rejected =
				error.status === 400 && ! error.details?.recovery_required;
			if ( rolledBack || rejected ) {
				pending = null;
				invalidate();
				status.textContent =
					error.message +
					' ' + __( 'Check the schedule again before publishing.', 'iarf-network' );
			} else {
				status.textContent =
					error.message +
					' ' + __( 'Do not create a replacement series. Retry this same request or inspect the existing Calendar dates.', 'iarf-network' );
			}
		} finally {
			busy = false;
			lock( Boolean( pending ) );
			syncRuleControls();
			updatePublish();
		}
	}

	form.addEventListener( 'submit', submit );
	form.addEventListener( 'input', () => {
		invalidate();
		updateAnchorGuidance();
	} );
	form.addEventListener( 'change', () => {
		syncRuleControls();
		lock( busy || Boolean( pending ) );
		invalidate();
	} );
	confirm.addEventListener( 'change', ( event ) => {
		event.stopPropagation();
		updatePublish();
	} );
	confirm.addEventListener( 'input', ( event ) => event.stopPropagation() );
	q( '[data-series-add-ordinal]' ).onclick = () => addOrdinal();
	const useFirstMatching = q( '[data-series-use-first-matching]' );
	if ( useFirstMatching ) {
		useFirstMatching.onclick = () => {
			let guidance = null;
			try {
				guidance = anchorRuleMismatch( formDraft() );
			} catch {
				guidance = null;
			}
			if ( ! guidance?.first_match ) {
				return;
			}
			const startField = field( 'start_date' );
			const oldValue = String( startField.value || '' );
			const timePart = /^T\d{2}:\d{2}(?::\d{2})?$/.test(
				oldValue.slice( 10 )
			)
				? oldValue.slice( 10 )
				: 'T10:00';
			const oldDate = parseCalendarDate( oldValue );
			const newDate = parseCalendarDate( guidance.first_match );
			startField.value = guidance.first_match + timePart;
			if ( oldDate && newDate ) {
				const offsetDays = Math.round(
					( Date.UTC( newDate.year, newDate.month - 1, newDate.day ) -
						Date.UTC(
							oldDate.year,
							oldDate.month - 1,
							oldDate.day
						) ) /
						86400000
				);
				const endField = field( 'end_date' );
				const endValue = String( endField.value || '' );
				const shiftedEnd = addCalendarDays(
					endValue.slice( 0, 10 ),
					offsetDays
				);
				if ( shiftedEnd ) {
					const endTime = /^T\d{2}:\d{2}(?::\d{2})?$/.test(
						endValue.slice( 10 )
					)
						? endValue.slice( 10 )
						: timePart;
					endField.value = shiftedEnd + endTime;
				}
			}
			invalidate();
			syncRuleControls();
		};
	}
	q( '[data-series-search]' ).onclick = () => search( 1, true );
	q( '#iarf-cal-series-search' ).addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			search( 1, true );
		}
	} );
	q( '[data-series-prev]' ).onclick = () => search( page - 1 );
	q( '[data-series-next]' ).onclick = () => search( page + 1 );
	preview.onclick = runPreview;
	q( '[data-series-back]' ).onclick = () => {
		if ( ! busy ) {
			services.back();
		}
	};

	function initialiseRevision() {
		const schedule = revision.schedule;
		const rule = schedule.rule;
		const cutoff = [
			localDateToday( revision.zone ),
			revision.anchor,
			schedule.effective_from || '',
		]
			.sort()
			.at( -1 );
		field( 'effective_from' ).value = cutoff;
		field( 'effective_from' ).min = [
			revision.anchor,
			schedule.effective_from || '',
		]
			.sort()
			.at( -1 );
		field( 'event_timezone' ).value = revision.zone;
		field( 'freq' ).value = rule.freq;
		field( 'interval' ).value = rule.interval || 1;
		field( 'month_mode' ).value = rule.byordinal?.length
			? 'ordinal'
			: 'date';
		field( 'bymonthday' ).value = ( rule.bymonthday || [] ).join( ', ' );
		for ( const name of [ 'byweekday', 'season_months' ] ) {
			for ( const input of form.querySelectorAll(
				'input[name="' + name + '"]'
			) ) {
				input.checked = ( rule[ name ] || [] ).includes(
					Number( input.value )
				);
			}
		}
		for ( const item of rule.byordinal || [] ) {
			addOrdinal();
			const row = q( '[data-series-ordinal-rows]' ).lastElementChild;
			row.querySelector( '[data-series-ordinal]' ).value = item.ordinal;
			row.querySelector( '[data-series-ordinal-weekday]' ).value =
				item.weekday;
		}
		field( 'exclude_dates' ).value = ( rule.exclude_dates || [] )
			.filter( ( date ) => date >= cutoff )
			.join( '\n' );
		field( 'end_mode' ).value = rule.until ? 'until' : 'count';
		field( 'until' ).value =
			rule.until && rule.until >= cutoff ? rule.until : '';
		// Never extend a series by reusing its original finite occurrence count.
		field( 'count' ).value = '';
		q( '[data-revision-summary]' ).textContent =
			sprintf(
				/* translators: 1: number of the revision, 2: number of dates kept, 3: number of days, weeks, months or years, 4: that unit, e.g. "Week(s)", 5: first local start, 6: first local end, 7: time zone. */
				__( 'Current revision %1$s · %2$s retained dates · every %3$s %4$s · Reviewed anchor: %5$s – %6$s (%7$s).', 'iarf-network' ),
				revision.revision,
				revision.slots.length,
				rule.interval || 1,
				// The menu of frequencies already carries the unit in the reader's language.
				field( 'freq' ).selectedOptions[ 0 ]?.textContent.trim() || rule.freq,
				schedule.first_start_local,
				schedule.first_end_local,
				revision.zone
			);
	}

	return {
		open( nextServices, context = null ) {
			if ( busy || ( pending && context ) ) {
				throw new Error(
					__( 'Finish or inspect the pending publication before opening another series operation.', 'iarf-network' )
				);
			}
			services = nextServices;
			if ( ! pending ) {
				++searchVersion;
				revision = context;
				revisionNeedsReload = false;
				form.reset();
				selected.clear();
				options = [];
				q( '[data-series-ordinal-rows]' ).replaceChildren();
				q( '[data-series-reviewed-template]' ).replaceChildren();
				searchStatus.textContent = '';
				q( '[data-series-prev]' ).disabled = true;
				q( '[data-series-next]' ).disabled = true;
				field( 'effective_from' ).min = '';
				invalidate();
				if ( revision ) {
					initialiseRevision();
				}
			}
			q( '[data-series-create-intro]' ).hidden = Boolean( revision );
			field( 'event_timezone' ).readOnly = Boolean( revision );
			preview.textContent = revision
				? __( 'Preview schedule changes', 'iarf-network' )
				: __( 'Check schedule and existing events', 'iarf-network' );
			q( '[data-series-confirm-label]' ).textContent = revision
				? __( 'I have reviewed every listed change and any new service details, and approve applying this revision. No automatic announcements will be sent.', 'iarf-network' )
				: __( 'I have checked the actual source, duration and all listed dates, and approve publishing this series.', 'iarf-network' );
			syncRuleControls();
			renderSelections();
			lock( busy || Boolean( pending ) );
			updatePublish();
		},
	};
}

/**
 * Attach the separate staff form to the existing modal. A pending attempt
 * retains its original key while the modal is reopened in this page.
 *
 * @param {HTMLElement} modal    Calendar event modal.
 * @param {boolean}     enabled  Creation mode only.
 * @param {Object}      services Dialog callbacks.
 */
export function configureWorshipSeriesEntry( modal, enabled, services ) {
	const entry = modal.querySelector( '#iarf-cal-worship-series-entry' );
	const panel = modal.querySelector( '#iarf-cal-worship-series-panel' );
	if ( ! entry || ! panel ) {
		return;
	}
	entry.hidden = ! enabled;
	panel.hidden = true;
	if ( ! enabled ) {
		return;
	}
	entry.querySelector( '[data-worship-series-open]' ).onclick = () => {
		try {
			getEditor( panel ).open( services );
			services.open();
			entry.hidden = true;
			panel.hidden = false;
			panel.focus();
		} catch ( error ) {
			services.error?.( error );
		}
	};
}

function getEditor( panel ) {
	let editor = editors.get( panel );
	if ( ! editor ) {
		editor = createEditor( panel );
		editors.set( panel, editor );
	}
	return editor;
}

/**
 * Open the shared scheduling form in revision mode.
 * @param {HTMLElement} modal    Calendar event modal.
 * @param {Object}      event    Staff edit-context event.
 * @param {Object}      services Dialog callbacks.
 */
export function openWorshipSeriesRevision( modal, event, services ) {
	const context = revisionSeriesContext( event );
	const panel = modal.querySelector( '#iarf-cal-worship-series-panel' );
	if ( ! context || ! panel ) {
		throw new Error( __( 'Read the managed series again before revising it.', 'iarf-network' ) );
	}
	getEditor( panel ).open( services, context );
	services.open();
	panel.hidden = false;
	panel.scrollTop = 0;
	panel.focus();
}
