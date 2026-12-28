import { formatInTimeZone } from 'date-fns-tz';
// The same dependency-free primitives serve Network's timezone utilities and private-event form.
import {
	addCalendarDays,
	normalizeUtcDateString,
} from '../../../../../../../../../../../frontend/src/shared/utils/calendarDates';
import { decodeEntities, isEnabledFlag } from '../utils';

const occurrenceDates = ( occurrence, displayTimezone ) => {
	const allDay = isEnabledFlag( occurrence.all_day );
	const zone = occurrence.event_timezone || 'UTC';
	const formatDate = ( value ) => {
		if ( ! value ) {
			return null;
		}
		const instant = normalizeUtcDateString( value );
		if ( allDay ) {
			return formatInTimeZone( instant, zone, 'yyyy-MM-dd' );
		}
		return displayTimezone === 'event_local'
			? formatInTimeZone( instant, zone, "yyyy-MM-dd'T'HH:mm:ss" )
			: instant;
	};
	let end = null;
	if ( allDay ) {
		if (
			occurrence.end_date &&
			occurrence.end_date !== occurrence.start_date
		) {
			end = addCalendarDays( formatDate( occurrence.end_date ), 1 );
		}
	} else {
		end = formatDate( occurrence.end_date );
	}
	return {
		allDay,
		start: formatDate( occurrence.start_date ),
		// Shared Calendar stores an inclusive final day; FullCalendar requires an exclusive end.
		end,
	};
};

/**
 * Expand shared-event sessions while retaining the parent's navigation and command identity.
 * @param {Array}  events          Shared Calendar REST rows, including nested sessions.
 * @param {string} displayTimezone Selected display zone or event_local floating-time mode.
 * @return {Array} FullCalendar occurrences.
 */
export function mapCalendarOccurrences( events, displayTimezone ) {
	const occurrences = [];
	for ( const event of events ) {
		const parentTitle = decodeEntities( event.title );
		const sessions =
			event.event_type === 'parent' && event.sessions?.length
				? event.sessions
				: null;
		for ( const occurrence of sessions || [ event ] ) {
			if ( ! occurrence.start_date ) {
				continue;
			}
			let title = sessions
				? decodeEntities( occurrence.title || '' )
				: parentTitle;
			if ( sessions ) {
				if ( ! title ) {
					title = parentTitle;
				} else if ( ! title.includes( parentTitle ) ) {
					title = `${ parentTitle }: ${ title }`;
				}
			}
			occurrences.push( {
				id: occurrence.id,
				title,
				...occurrenceDates( occurrence, displayTimezone ),
				url: event.event_url,
				...( sessions ? { className: 'iarf-cal-is-session' } : {} ),
				extendedProps: {
					parentId: sessions ? event.id : null,
					isOverrideLink:
						isEnabledFlag( event.use_override_link ) &&
						event.override_link,
					overrideLink: event.override_link,
					isSession: Boolean( sessions ),
				},
			} );
		}
	}
	return occurrences;
}
