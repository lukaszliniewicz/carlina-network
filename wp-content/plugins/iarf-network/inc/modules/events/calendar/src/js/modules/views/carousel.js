import Splide from '@splidejs/splide';
import '@splidejs/splide/css';
import '../../../scss/partials/_carousel.scss';
import state from '../state';
import * as api from '../api';
import * as ui from '../ui';
import * as utils from '../utils';
import { formatDateTimeInTimezone } from '../timezone';
import { __, _n, sprintf } from '../i18n';
import { notificationsAllowed } from '../worship-query';

let isLoading = false;
let isLastPage = false;
let page = 0;
let renderRequestId = 0;
const limit = 10;

/**
 * Translated Splide accessibility strings for the events carousel.
 * @return {Object} Splide i18n option.
 */
export function splideI18n() {
	return {
		prev: __( 'Previous slide', 'iarf-network' ),
		next: __( 'Next slide', 'iarf-network' ),
		first: __( 'Go to first slide', 'iarf-network' ),
		last: __( 'Go to last slide', 'iarf-network' ),
		/* translators: Screen-reader label of the events carousel; %s is replaced by the carousel with a number. */
		slideX: __( 'Go to slide %s', 'iarf-network' ),
		/* translators: Screen-reader label of the events carousel; %s is replaced by the carousel with a number. */
		pageX: __( 'Go to page %s', 'iarf-network' ),
		/* translators: Screen-reader role description of the events carousel. */
		carousel: __( 'carousel', 'iarf-network' ),
		select: __( 'Select a slide to show', 'iarf-network' ),
		/* translators: Screen-reader role description of the events carousel. */
		slide: __( 'slide', 'iarf-network' ),
	};
}

function getCustomCardHtml() {
	const customCardEl = document.getElementById(
		'iarf-cal-custom-card-content'
	);
	if ( customCardEl && customCardEl.innerHTML.trim() !== '' ) {
		return `
        <li class="splide__slide">
            <div class="iarf-cal-card iarf-cal-carousel-cell iarf-cal-custom-card">
                <div class="iarf-cal-card-content">
                    ${ customCardEl.innerHTML }
                </div>
            </div>
        </li>
        `;
	}
	return '';
}

function renderDateBookmarks( event ) {
	const isParent =
		event.event_type === 'parent' &&
		event.sessions &&
		event.sessions.length > 0;
	if ( ! isParent && ! event.start_date ) {
		return '';
	}

	const isAllDay = utils.isEnabledFlag( event.all_day );
	const startDate = formatDateTimeInTimezone(
		event.start_date,
		state.displayTimezone,
		event.event_timezone,
		{ allDay: isAllDay }
	);
	const endDate =
		event.end_date && event.end_date !== event.start_date
			? formatDateTimeInTimezone(
					event.end_date,
					state.displayTimezone,
					event.event_timezone,
					{ allDay: isAllDay }
				)
			: null;

	let dayContent = startDate.dayOfMonth;
	let monthContent = startDate.monthShort;
	let bookmarkClass = 'iarf-cal-date-bookmark';
	let superText = '';

	if ( isParent ) {
		// Multi-session event
		const sessionDates = event.sessions.map( ( s ) =>
			formatDateTimeInTimezone(
				s.start_date,
				state.displayTimezone,
				s.event_timezone,
				{ allDay: utils.isEnabledFlag( s.all_day ) }
			)
		);
		const uniqueDays = [
			...new Set( sessionDates.map( ( d ) => d.isoDate ) ),
		];

		if ( uniqueDays.length > 1 ) {
			const firstSessionDate = sessionDates[ 0 ];
			const lastSessionDate = sessionDates[ sessionDates.length - 1 ];

			dayContent = sprintf(
				/* translators: 1: first day of the month, 2: last day of the month. */
				__( '%1$s and %2$s', 'iarf-network' ),
				firstSessionDate.dayOfMonth,
				lastSessionDate.dayOfMonth
			);
			monthContent = firstSessionDate.monthShort;
			if ( firstSessionDate.month !== lastSessionDate.month ) {
				monthContent += ` - ${ lastSessionDate.monthShort }`;
			}
			bookmarkClass += ' wide';
			superText = __( 'Multi-Session', 'iarf-network' );
		} else if ( event.sessions.length > 1 ) {
			superText = __( 'Multi-Session', 'iarf-network' );
		}
	} else if ( endDate && startDate.isoDate !== endDate.isoDate ) {
		// Single event spanning multiple consecutive days
		dayContent = sprintf(
			/* translators: 1: first day of the month, 2: last day of the month. */
			__( '%1$s to %2$s', 'iarf-network' ),
			startDate.dayOfMonth,
			endDate.dayOfMonth
		);
		monthContent = startDate.monthShort;
		if ( startDate.month !== endDate.month ) {
			monthContent += ` - ${ endDate.monthShort }`;
		}
		bookmarkClass += ' wide';
		superText = __( 'Multi-Day', 'iarf-network' );
	}

	const superHtml = superText
		? `<span class="date-super">${ superText }</span>`
		: '';

	return `
        <div class="${ bookmarkClass }">
            ${ superHtml }
            <span class="date-day">${ dayContent }</span>
            <span class="date-month">${ monthContent }</span>
        </div>
    `;
}

function renderCard( event ) {
	const isParent = event.event_type === 'parent';
	const mainEventData = isParent ? event : event;

	const isHighlighted = utils.isEnabledFlag( mainEventData.highlighted );
	const titleContent = `${
		isHighlighted
			? '<span class="iarf-cal-icon iarf-cal-icon--star" aria-hidden="true"></span> '
			: ''
	}${ utils.escapeHtml( mainEventData.title ) }`;
	const isOverrideLink =
		utils.isEnabledFlag( mainEventData.use_override_link ) &&
		mainEventData.override_link;

	let titleRenderContent;
	let viewDetailsButtonHtml;
	let titleTagAttributes = `class="iarf-cal-card-title"`;

	if ( isOverrideLink ) {
		const url = utils.escapeHtml( mainEventData.override_link );
		titleRenderContent = `<a href="${ url }" target="_blank" rel="noopener noreferrer">${ titleContent }</a>`;
		viewDetailsButtonHtml = state.designOptions.title_link_only
			? ''
			: `<a href="${ url }" target="_blank" rel="noopener noreferrer" class="iarf-cal-read-more">${ __(
					'View Details',
					'iarf-network'
				) } <span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></a>`;
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Go to external page', 'iarf-network' ) ) }"`;
	} else if ( state.designOptions.title_link_only ) {
		titleRenderContent = `<button type="button" class="iarf-cal-title-modal-btn">${ titleContent }</button>`;
		viewDetailsButtonHtml = '';
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"`;
	} else {
		titleRenderContent = `<button type="button" class="iarf-cal-title-modal-btn">${ titleContent }</button>`;
		viewDetailsButtonHtml = `<button class="iarf-cal-read-more" data-event-id="${
			mainEventData.id
		}">${ __(
			'View Details',
			'iarf-network'
		) } <span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></button>`;
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"`;
	}

	const organiserDisplay = (
		Array.isArray( mainEventData.organisers )
			? utils.normalizeSeparatedList( mainEventData.organisers )
			: utils.normalizeSeparatedList( mainEventData.organiser_detail )
	).join( ', ' );

	const displayStart = formatDateTimeInTimezone(
		event.start_date,
		state.displayTimezone,
		event.event_timezone,
		{ allDay: utils.isEnabledFlag( event.all_day ) }
	);
	const timeString = displayStart.isAllDay
		? displayStart.date
		: sprintf(
				/* translators: 1: date or time, 2: time zone. */
				__( '%1$s (%2$s)', 'iarf-network' ),
				displayStart.time,
				displayStart.timezoneShort || displayStart.timezone
			);

	const hasReg =
		utils.isEnabledFlag( mainEventData.requires_registration ) &&
		mainEventData.registration_link;
	const hasCourse = !! mainEventData.course_link;
	let actionBtnHtml = '';

	if ( hasReg || hasCourse ) {
		let regUrl = hasReg
			? mainEventData.registration_link
			: mainEventData.course_link;
		let btnText = __( 'Register', 'iarf-network' );
		let btnIcon = 'pencil-alt';
		if ( mainEventData.is_enrolled ) {
			btnText = __( 'Go to Course', 'iarf-network' );
			btnIcon = 'graduation-cap';
			regUrl = mainEventData.course_link || regUrl;
		}
		actionBtnHtml = `<a href="${ utils.escapeHtml(
			regUrl
		) }" target="_blank" rel="noopener" class="iarf-cal-zoom-btn" title="${ utils.escapeHtml( __( 'Register for this event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--${ btnIcon }" aria-hidden="true"></span> ${ btnText }</a>`;
	} else if (
		( mainEventData.online_link ||
			utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ) &&
		[ 'online', 'hybrid' ].includes( mainEventData.location_type )
	) {
		actionBtnHtml = `<button class="iarf-cal-zoom-btn" data-online-link="${ utils.escapeHtml( mainEventData.online_link || '' ) }" data-requires-sign-in="${ utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ? 'true' : 'false' }" data-course-link="${ utils.escapeHtml(
			mainEventData.course_link || ''
		) }" data-login-not-required="${
			utils.isEnabledFlag( mainEventData.login_not_required )
				? 'true'
				: 'false'
		}" data-event-id="${ mainEventData.id }" title="${ utils.escapeHtml( __( 'Join online session', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--video" aria-hidden="true"></span> ${ __(
			'Join Session',
			'iarf-network'
		) }</button>`;
	}

	let sessionsListHtml = '';

	const sessionCount =
		isParent && mainEventData.sessions ? mainEventData.sessions.length : 0;
	const sessionsDisplayHtml = isParent
		? `<div class="iarf-cal-meta-item"><span class="iarf-cal-icon iarf-cal-icon--clone" aria-hidden="true"></span> ${ sprintf(
				/* translators: %d: number of sessions in a multi-session event. */
				_n( '%d session', '%d sessions', sessionCount, 'iarf-network' ),
				sessionCount
			) }</div>`
		: `<span class="iarf-cal-meta-item time"><span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span> ${ timeString }</span>`;

	if (
		isParent &&
		mainEventData.sessions &&
		mainEventData.sessions.length > 0
	) {
		const sessionsList = mainEventData.sessions
			.slice( 0, 2 )
			.map( ( session ) => {
				const sessionAllDay = utils.isEnabledFlag( session.all_day );
				const s_displayStart = formatDateTimeInTimezone(
					session.start_date,
					state.displayTimezone,
					session.event_timezone,
					{ allDay: sessionAllDay }
				);
				const sessionTitle = session.title.startsWith(
					mainEventData.title + ': '
				)
					? session.title.substring( mainEventData.title.length + 2 )
					: session.title;
				const sessionDateText = s_displayStart.isAllDay
					? s_displayStart.date
					: sprintf(
							/* translators: 1: date, 2: time. */
							__( '%1$s at %2$s', 'iarf-network' ),
							s_displayStart.date,
							s_displayStart.time
						);
				return `<div class="iarf-cal-session-entry">
                <div class="iarf-cal-session-title">${ utils.escapeHtml(
					sessionTitle
				) }</div>
                <div class="iarf-cal-meta-item time"><span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span> ${ sessionDateText }</div>
            </div>`;
			} )
			.join( '' );

		let moreSessions = '';
		if ( mainEventData.sessions.length > 2 ) {
			const remainingSessions = mainEventData.sessions.length - 2;
			moreSessions = `<div class="iarf-cal-session-entry-more">${ sprintf(
				/* translators: %d: number of further sessions not listed. */
				_n(
					'... and %d more session.',
					'... and %d more sessions.',
					remainingSessions,
					'iarf-network'
				),
				remainingSessions
			) }</div>`;
		}

		sessionsListHtml = `<div class="iarf-cal-sessions-display">${ sessionsList }${ moreSessions }</div>`;
	}

	const exportUrl =
		mainEventData.ics_url ||
		mainEventData.google_calendar_url ||
		mainEventData.event_url ||
		'';
	const exportAction = state.designOptions.carousel_light
		? `<a class="iarf-cal-export-btn" href="${ utils.escapeHtml(
				exportUrl
			) }" target="_blank" rel="noopener noreferrer" ${
				mainEventData.ics_url ? 'download' : ''
			} title="${ utils.escapeHtml( __( 'Export event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span> ${ __(
				'Export',
				'iarf-network'
			) }</a>`
		: `<button class="iarf-cal-share-btn" data-event-id="${
				mainEventData.id
			}" title="${ utils.escapeHtml( __( 'Share or export event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--calendar-alt" aria-hidden="true"></span> ${ __(
				'Export',
				'iarf-network'
			) }</button>`;
	let topActions = `
        ${
			notificationsAllowed( {
				embedded: state.embedded,
				preset: state.preset,
			} )
				? utils.renderReminderControl( `<button class="iarf-cal-notification-btn" data-event-id="${
						mainEventData.id
					}" title="${ utils.escapeHtml( __( 'Set notification', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
						'Notify',
						'iarf-network'
					) }</button>`, '', __( 'Notify', 'iarf-network' ) )
				: ''
		}
        ${ exportAction }
        ${ utils.renderSaveEventButton( mainEventData.id ) }`;
	if ( ! state.designOptions.carousel_light && mainEventData.can_edit ) {
		topActions += `<button class="iarf-cal-edit-btn" data-event-id="${
			mainEventData.id
		}" title="${ utils.escapeHtml( __( 'Edit Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span> ${ __(
			'Edit',
			'iarf-network'
		) }</button>`;
		if ( window.iarf_cal_data.can_moderate ) {
			topActions += `<button class="iarf-cal-delete-btn" data-event-id="${
				mainEventData.id
			}" title="${ utils.escapeHtml( __( 'Delete Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--trash" aria-hidden="true"></span> ${ __(
				'Delete',
				'iarf-network'
			) }</button>`;
		}
	}

	return `
        <li class="splide__slide">
            <div class="iarf-cal-card iarf-cal-carousel-cell" data-event-id="${
				event.id
			}" data-event-url="${ utils.escapeHtml(
				mainEventData.event_url || ''
			) }">
                ${ topActions ? `<div class="iarf-cal-card-top-actions">${ topActions }</div>` : '' }
                <div class="iarf-cal-card-image iarf-cal-clickable-image ${
					! event.image_url ? 'no-image' : ''
				}" title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }">
                    ${
						event.image_url
							? utils.renderEventImage(
									event,
									'card',
									event.title
								)
							: ''
					}
                    ${ renderDateBookmarks( event ) }
                    ${ actionBtnHtml }
                </div>
                <div class="iarf-cal-card-content">
                    <h3 ${ titleTagAttributes }>${ titleRenderContent }</h3>
                    <div class="iarf-cal-event-meta">
                        ${ sessionsDisplayHtml }
                        <span class="iarf-cal-meta-item"><span class="iarf-cal-icon iarf-cal-icon--${
							mainEventData.location_type === 'online'
								? 'globe'
								: 'map-marker'
						}" aria-hidden="true"></span> ${
							mainEventData.location_type === 'online'
								? __( 'Online', 'iarf-network' )
								: utils.escapeHtml( mainEventData.country ) ||
									__( 'Physical', 'iarf-network' )
						}</span>
                        ${
							organiserDisplay
								? `<span class="iarf-cal-meta-item"><span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span> ${ utils.escapeHtml(
										organiserDisplay
									) }</span>`
								: ''
						}
                    </div>
                    ${ sessionsListHtml }
                    <div class="iarf-cal-card-description">
                        ${ utils.truncateText(
							mainEventData.description,
							100
						) }
                    </div>
                    <div class="iarf-cal-card-footer">
                        <div class="iarf-cal-card-footer-actions">
                            ${ viewDetailsButtonHtml }
                        </div>
                    </div>
                </div>
            </div>
        </li>
    `;
}

async function loadMoreEvents( splide, requestId ) {
	if ( requestId !== renderRequestId || isLastPage || isLoading ) {
		return;
	}

	isLoading = true;
	page++;

	const filters = {
		...state.filters,
		preset: state.preset || undefined,
		per_page: limit,
		page,
		orderby: 'start_date',
		order: 'asc',
	};

	try {
		const newEvents = await api.getEvents( filters );
		if ( requestId !== renderRequestId ) {
			return;
		}
		if ( newEvents.length < limit ) {
			isLastPage = true;
		}

		if ( newEvents.length > 0 ) {
			state.events = [ ...state.events, ...newEvents ];
			// Splide reads a string as a single slide, so each card is added as its own entry.
			splide.add( newEvents.map( ( event ) => renderCard( event ) ) );
		}
	} catch ( error ) {
		if ( requestId !== renderRequestId ) {
			return;
		}
		ui.showToast(
			sprintf(
				/* translators: %s: error message returned by the calendar request. */
				__( 'Error loading more events: %s', 'iarf-network' ),
				error.message
			),
			'error'
		);
	} finally {
		if ( requestId === renderRequestId ) {
			isLoading = false;
		}
	}
}

export function render() {
	const contentEl = state.container.querySelector( '.iarf-cal-content' );
	if ( ! contentEl ) {
		return;
	}

	const requestId = ++renderRequestId;

	// Reset state for re-renders
	isLoading = false;
	isLastPage = false;
	page = 0;

	const carouselHtml = `
        <div class="splide" role="group" aria-label="${ utils.escapeHtml(
			__( 'Upcoming Events', 'iarf-network' )
		) }">
            <div class="splide__track">
                <ul class="splide__list"></ul>
            </div>
        </div>
    `;
	contentEl.innerHTML = carouselHtml;

	const splideElement = contentEl.querySelector( '.splide' );
	const splide = new Splide( splideElement, {
		type: 'slide',
		perPage: 3,
		perMove: 1,
		gap: '20px',
		pagination: false,
		i18n: splideI18n(),
		breakpoints: {
			1200: {
				perPage: 3,
			},
			992: {
				perPage: 2,
			},
			768: {
				perPage: 1,
				gap: '10px',
			},
		},
	} );

	// Arrow and swipe moves emit 'moved'; 'scrolled' comes only from the free-scroll component.
	splide.on( 'moved', () => {
		// Preload when we are approaching the end, using a buffer of 6 slides
		if ( splide.index >= splide.length - 6 ) {
			loadMoreEvents( splide, requestId );
		}
	} );

	// Initial load
	( async () => {
		const loadingEl = state.container.querySelector( '.iarf-cal-loading' );
		if ( loadingEl ) {
			loadingEl.classList.add( 'active' );
		}

		isLoading = true;
		page = 1;
		const filters = {
			...state.filters,
			preset: state.preset || undefined,
			per_page: limit,
			page,
			orderby: 'start_date',
			order: 'asc',
		};

		try {
			const initialEvents = await api.getEvents( filters );
			if ( requestId !== renderRequestId ) {
				return;
			}
			state.events = initialEvents;

			if ( initialEvents.length < limit ) {
				isLastPage = true;
			}

			const customCardHtml = getCustomCardHtml();
			const initialCellsHtml = initialEvents
				.map( ( event ) => renderCard( event ) )
				.join( '' );
			splideElement.querySelector( '.splide__list' ).innerHTML =
				customCardHtml + initialCellsHtml;
			splide.mount();
		} catch ( error ) {
			if ( requestId !== renderRequestId ) {
				return;
			}
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__( 'Error: %s', 'iarf-network' ),
					error.message
				),
				'error'
			);
			contentEl.innerHTML = `<p>${ __(
				'Could not load events.',
				'iarf-network'
			) }</p>`;
		} finally {
			if ( requestId === renderRequestId && loadingEl ) {
				loadingEl.classList.remove( 'active' );
			}
			isLoading = false;
		}
	} )();
}
