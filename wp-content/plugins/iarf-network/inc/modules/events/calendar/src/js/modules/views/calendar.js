import classicTheme from 'fullcalendar/themes/classic';
import 'fullcalendar/skeleton.css';
import 'fullcalendar/themes/classic/theme.css';
import 'fullcalendar/themes/classic/palette.css';
import { Calendar } from 'fullcalendar';
import dayGridPlugin from 'fullcalendar/daygrid';
import timeGridPlugin from 'fullcalendar/timegrid';
import { mapCalendarOccurrences } from './calendar-occurrences';
import { calendarLocaleCode } from './calendar-locale.mjs';
import state from '../state';
import * as api from '../api';
import * as ui from '../ui';
import * as utils from '../utils';
import { show as showEventDetails } from '../event-details';
import { __, sprintf } from '../i18n';
import {
	buildEventQuery,
	createRequestGate,
	dateWindowFilters,
	paginateEvents,
	WORSHIP_GRID_FIELDS,
	worshipEmptyMessage,
} from '../worship-query';

// FullCalendar's own words, for the languages the plugin is translated into. Each import is written out, because the
// build cannot find a file whose name is put together while the page runs.
const LOCALES = {
	de: () =>
		import(
			/* webpackChunkName: "calendar-locale-de" */ 'fullcalendar/locales/de'
		),
	hi: () =>
		import(
			/* webpackChunkName: "calendar-locale-hi" */ 'fullcalendar/locales/hi'
		),
	hu: () =>
		import(
			/* webpackChunkName: "calendar-locale-hu" */ 'fullcalendar/locales/hu'
		),
	ja: () =>
		import(
			/* webpackChunkName: "calendar-locale-ja" */ 'fullcalendar/locales/ja'
		),
	nl: () =>
		import(
			/* webpackChunkName: "calendar-locale-nl" */ 'fullcalendar/locales/nl'
		),
	pl: () =>
		import(
			/* webpackChunkName: "calendar-locale-pl" */ 'fullcalendar/locales/pl'
		),
};

async function loadCalendarLocale( code ) {
	try {
		return ( await LOCALES[ code ]?.() )?.default || null;
	} catch {
		return null;
	}
}

let calendarInstance = null;
// Bumped by destroy(), so a render still waiting for its locale does not build a calendar after the view has gone.
let renderToken = 0;
const eventsGate = createRequestGate();

function setEmbeddedStatus( message, isError = false ) {
	if ( state.embedded ) {
		ui.setEmbeddedStatus( state.container, message, isError );
	}
}

/** Stop both the mounted grid and its outstanding network request. */
export function destroy() {
	renderToken += 1;
	eventsGate.cancel();
	if ( calendarInstance ) {
		calendarInstance.destroy();
		calendarInstance = null;
	}
}

/**
 * Stable civil month anchor for FullCalendar. A Date instant shifts to the
 * previous month when the display timezone becomes UTC, so pass date-only.
 * @param {Date} date Source date.
 * @return {string} YYYY-MM-01 or an empty string.
 */
function monthAnchor( date ) {
	if ( ! ( date instanceof Date ) || Number.isNaN( date.getTime() ) ) {
		return '';
	}
	return `${ date.getFullYear() }-${ String( date.getMonth() + 1 ).padStart(
		2,
		'0'
	) }-01`;
}

/**
 * Ignore the padded UTC query margin when deciding whether a grid is empty.
 * Timed events overlap instants; all-day events overlap the grid's civil dates.
 *
 * @param {Object} occurrence Mapped FullCalendar occurrence.
 * @param {Object} fetchInfo  Native visible range, with an exclusive end.
 * @return {boolean} Whether the occurrence appears in the visible range.
 */
function occurrenceOverlapsRange( occurrence, fetchInfo ) {
	const parse = ( value, civil = false ) => {
		if ( typeof value !== 'string' || ! value ) {
			return NaN;
		}
		if ( civil || /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
			return Date.parse( `${ value.slice( 0, 10 ) }T00:00:00Z` );
		}
		return Date.parse(
			/(?:Z|[+-]\d{2}:\d{2})$/i.test( value ) ? value : `${ value }Z`
		);
	};
	const start = parse( occurrence.start, occurrence.allDay );
	let end = parse( occurrence.end, occurrence.allDay );
	if ( occurrence.allDay && ! Number.isFinite( end ) ) {
		end = start + 86400000;
	}
	const rangeStart = parse( fetchInfo.startStr, occurrence.allDay );
	const rangeEnd = parse( fetchInfo.endStr, occurrence.allDay );
	return (
		start < rangeEnd &&
		( end > start ? end > rangeStart : start >= rangeStart )
	);
}

export async function render() {
	const token = ++renderToken;
	const code = calendarLocaleCode( state.locale );
	const localeObject = await loadCalendarLocale( code );
	if ( token !== renderToken ) {
		return;
	}
	const contentEl = state.container.querySelector( '.iarf-cal-content' );
	if ( ! contentEl ) {
		return;
	}

	destroy();

	contentEl.innerHTML = '<div id="iarf-fullcalendar"></div>';
	const calendarEl = document.getElementById( 'iarf-fullcalendar' );
	const container = state.container;
	const isActiveView = () =>
		state.currentView === 'calendar' &&
		state.container === container &&
		calendarEl.isConnected;
	const isEmbeddedWorship = state.embedded && state.preset === 'worship';

	// Determine Timezone for FullCalendar
	let fcTimezone = 'local'; // Default to browser detected
	if ( state.displayTimezone === 'UTC' ) {
		fcTimezone = 'UTC';
	} else if ( state.displayTimezone === 'event_local' ) {
		// Trick: set calendar to UTC, but feed it event-local times as if they were UTC.
		// This makes 10am London show as 10am on the grid, regardless of viewer location.
		fcTimezone = 'UTC';
	} else if ( state.displayTimezone !== 'browser_detected' ) {
		// If it's a specific IANA string (e.g. 'America/New_York')
		fcTimezone = state.displayTimezone;
	}

	calendarInstance = new Calendar( calendarEl, {
		plugins: [ classicTheme, dayGridPlugin, timeGridPlugin ],
		locales: localeObject ? [ localeObject ] : [],
		// Names of months and days follow any page language, also without a file above.
		locale: code || 'en',
		initialView: 'dayGridMonth',
		...( isEmbeddedWorship
			? {
					dayMaxEvents: 3,
					// A dense day ("+225 more") opens the list from that day, not a
					// popover of hundreds. FullCalendar opens the popover when this
					// returns nothing and moves to the day's month when it returns a
					// view name (a padding day would load the next or previous
					// month), so return true and switch once it has finished
					// handling the click.
					moreLinkClick( info ) {
						const date = info.view.calendar
							.formatIso( info.date, true )
							.slice( 0, 10 );
						window.setTimeout( () => {
							if ( ! isActiveView() ) {
								return;
							}
							container.dispatchEvent(
								new CustomEvent( 'iarf-cal-open-day-list', {
									detail: { date },
									bubbles: true,
								} )
							);
						}, 0 );
						return true;
					},
				}
			: {} ),
		toolbarTitleClass: `${ classicTheme.optionDefaults.toolbarTitleClass } iarf-fc-toolbar-title`,
		buttonClass: ( info ) =>
			`${ classicTheme.optionDefaults.buttonClass( info ) } iarf-fc-button`,
		eventClass: ( info ) =>
			`${ classicTheme.optionDefaults.eventClass( info ) } iarf-fc-event`,
		eventInnerClass: 'iarf-fc-event-main',
		rowMoreLinkClass: 'iarf-fc-more-link',
		timeZone: fcTimezone,
		firstDay: state.designOptions.first_day || 0,
		headerToolbar: {
			left: 'prev,next today',
			center: 'title',
			right: '',
		},
		eventTimeFormat: {
			hour: 'numeric',
			minute: '2-digit',
			meridiem: 'short',
		},
		displayEventTime: true, // Ensure time shows on the bar
		initialDate:
			state.currentMonthAnchor || monthAnchor( state.currentMonth ),
		events( fetchInfo, successCallback, failureCallback ) {
			const token = eventsGate.begin();
			const filters = buildEventQuery( {
				preset: state.preset,
				embedded: state.embedded,
				worship: state.worship,
				native: state.filters,
				extra: dateWindowFilters( fetchInfo, {
					eventLocal: state.displayTimezone === 'event_local',
					includeAllDay: true,
				} ),
			} );
			if ( isEmbeddedWorship ) {
				// The grid draws only these fields, so ask only for them; the
				// server then skips the full per-event preparation. The
				// general calendar keeps asking for complete events.
				filters._fields = WORSHIP_GRID_FIELDS.join( ',' );
			}

			( async () => {
				try {
					const result = await paginateEvents(
						( pageFilters ) =>
							api.getEvents( pageFilters, {
								signal: token.signal,
							} ),
						filters,
						{
							// Only the lean worship grid (the _fields
							// request above) may ask for 500; the server
							// refuses more than 100 for every other
							// request, so the general calendar stays at
							// 100. Pagination and its concurrency are
							// unchanged either way.
							perPage: isEmbeddedWorship ? 500 : 100,
							maximumPerPage: isEmbeddedWorship ? 500 : 100,
							maxPages: 50,
							isCurrent: () =>
								eventsGate.isCurrent( token ) && isActiveView(),
						}
					);
					if ( ! eventsGate.isCurrent( token ) || ! isActiveView() ) {
						return;
					}
					const events = result.events;
					state.events = events; // Keep state in sync for event details modal lookup
					if ( isEmbeddedWorship ) {
						// Lean grid items are not complete events: details
						// must fetch the full event instead of trusting them.
						for ( const gridEvent of events ) {
							gridEvent._iarfCalGridLean = true;
						}
					}
					state.worship.truncated = result.truncated;
					const fcEvents = mapCalendarOccurrences(
						events,
						state.displayTimezone
					);
					let statusMessage = fcEvents.some( ( occurrence ) =>
						occurrenceOverlapsRange( occurrence, fetchInfo )
					)
						? ''
						: worshipEmptyMessage( {
								embedded: state.embedded,
								preset: state.preset,
							} );
					if ( result.truncated ) {
						statusMessage = __(
							'Only part of this month is shown. Narrow the filters to see all matching dates.',
							'iarf-network'
						);
					}
					setEmbeddedStatus( statusMessage );

					successCallback( fcEvents );
				} catch ( error ) {
					if (
						! eventsGate.isCurrent( token ) ||
						! isActiveView() ||
						error?.name === 'AbortError' ||
						error?.code === 'iarf_cal_stale'
					) {
						return;
					}
					ui.showToast(
						sprintf(
							/* translators: %s: error message returned by the calendar request. */
							__(
								'Error loading calendar events: %s',
								'iarf-network'
							),
							error.message
						),
						'error'
					);
					setEmbeddedStatus(
						__(
							'Could not load calendar events. Please try again.',
							'iarf-network'
						),
						true
					);
					failureCallback( error );
				}
			} )();
		},
		async eventClick( info ) {
			info.jsEvent.preventDefault();
			const eventProps = info.event.extendedProps;

			if ( eventProps.isOverrideLink ) {
				const safeUrl = utils.normalizeSafeUrl(
					eventProps.overrideLink
				);
				if ( ! safeUrl ) {
					return;
				}
				const openedWindow = window.open(
					safeUrl,
					'_blank',
					'noopener'
				);
				if ( openedWindow ) {
					openedWindow.opener = null;
				}
				return;
			}

			if (
				! isEmbeddedWorship &&
				( window.innerWidth <= 768 ||
					state.designOptions.title_link_only )
			) {
				window.location.href = info.event.url;
			} else {
				// If it's a session, open the Parent event's details.
				const targetId = eventProps.parentId
					? eventProps.parentId
					: info.event.id;
				await showEventDetails( targetId );
			}
		},
		datesSet( dateInfo ) {
			if ( ! isActiveView() ) {
				return;
			}
			state.currentMonth = dateInfo.view.currentStart;
			const civilDate = dateInfo.view.calendar
				.formatIso( dateInfo.view.currentStart, true )
				.slice( 0, 10 );
			state.currentMonthAnchor = `${ civilDate.slice( 0, 7 ) }-01`;
			state.container?.dispatchEvent(
				new CustomEvent( 'iarf-cal-dates-set', {
					detail: { date: civilDate },
					bubbles: true,
				} )
			);
		},
		loading( isLoading ) {
			if ( ! isActiveView() ) {
				return;
			}
			contentEl.setAttribute( 'aria-busy', String( isLoading ) );
			const loadingEl =
				state.container.querySelector( '.iarf-cal-loading' );
			if ( loadingEl ) {
				loadingEl.classList.toggle( 'active', isLoading );
			}
		},
		// Customize event rendering to show time clearly
		eventContent( arg ) {
			const timeText = arg.timeText;
			const titleText = arg.event.title;

			// Create a custom HTML structure
			let innerHtml = '';
			if ( timeText ) {
				innerHtml += `<div class="iarf-fc-event-time">${ utils.escapeHtml(
					timeText
				) }</div>`;
			}
			innerHtml += `<div class="iarf-fc-event-title">${ utils.escapeHtml(
				titleText
			) }</div>`;

			return { html: innerHtml };
		},
	} );

	calendarInstance.render();
}

/**
 * Navigate the mounted calendar without reconstructing the app.
 * @param {Date} date Target visible date.
 */
export function setVisibleDate( date ) {
	if ( ! ( date instanceof Date ) || Number.isNaN( date.getTime() ) ) {
		return;
	}
	state.currentMonth = date;
	const anchor = monthAnchor( date );
	if ( anchor ) {
		state.currentMonthAnchor = anchor;
	}
	if ( calendarInstance && typeof calendarInstance.gotoDate === 'function' ) {
		calendarInstance.gotoDate( anchor );
	}
}
