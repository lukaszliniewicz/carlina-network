import { attendanceBox, fillAttendance } from './attendance';
import state from './state';
import * as api from './api';
import * as ui from './ui';
import * as utils from './utils';
import { videoField } from './video-start';
import {
	formatCoverDateRibbonParts,
	formatDateTimeInTimezone,
	formatTimezoneName,
} from './timezone';
import {
	effectiveWorshipLanguages,
	notificationsAllowed,
	worshipCountryName,
	worshipLanguageName,
} from './worship-query';
import { __, _n, _x, sprintf } from './i18n';

function getOrganiserNames( eventData ) {
	if (
		Array.isArray( eventData.organisers ) &&
		eventData.organisers.length
	) {
		return utils.normalizeSeparatedList( eventData.organisers );
	}

	return utils.normalizeSeparatedList( eventData.organiser_detail );
}

function worshipCatalogueUrl( value ) {
	if ( typeof value !== 'string' ) {
		return '';
	}
	const url = utils.normalizeSafeUrl( value );
	if ( ! url ) {
		return '';
	}
	try {
		const parsed = new URL( url );
		return [ 'http:', 'https:' ].includes( parsed.protocol )
			? parsed.href
			: '';
	} catch {
		return '';
	}
}

function renderWorshipCatalogueSection( eventData ) {
	const links = Array.isArray( eventData.worship_links )
		? eventData.worship_links
		: [];
	if ( ! links.length ) {
		return '';
	}

	const pageLocale = document.documentElement.lang || undefined;
	const items = links.slice( 0, 10 ).map( ( link ) => {
		if ( ! link || typeof link !== 'object' ) {
			return '';
		}
		const title = typeof link.title === 'string' ? link.title.trim() : '';
		const organisationName =
			typeof link.organisation_name === 'string'
				? link.organisation_name.trim()
				: '';
		const communityName =
			typeof link.community_name === 'string'
				? link.community_name.trim()
				: '';
		const type = typeof link.type === 'string' ? link.type.trim() : '';
		const country = worshipCountryName( link, pageLocale );
		const offeringId =
			link.offering_id === undefined || link.offering_id === null
				? ''
				: String( link.offering_id );
		const url = worshipCatalogueUrl( link.catalogue_url );
		const { languages, unknown: languageUnknown } =
			effectiveWorshipLanguages( link );

		const heading =
			title ||
			communityName ||
			organisationName ||
			__( 'Worship offering', 'iarf-network' );
		if ( ! title && ! communityName && ! organisationName && ! url ) {
			return '';
		}

		const meta = [];
		if ( organisationName && organisationName !== heading ) {
			meta.push( organisationName );
		}
		if (
			communityName &&
			communityName !== heading &&
			communityName !== organisationName
		) {
			meta.push( communityName );
		}
		if ( type ) {
			const typeLabels = {
				live_meeting: _x(
					'Live meeting',
					'worship offering type',
					'iarf-network'
				),
				live_broadcast: _x(
					'Live broadcast',
					'worship offering type',
					'iarf-network'
				),
				recording: _x(
					'Recording',
					'worship offering type',
					'iarf-network'
				),
			};
			meta.push(
				typeLabels[ type ] ||
					type
						.replace( /[_-]/g, ' ' )
						.replace( /\b\w/g, ( char ) => char.toUpperCase() )
			);
		}
		if ( languageUnknown ) {
			meta.push( __( 'Language not specified', 'iarf-network' ) );
		} else if ( languages.length ) {
			meta.push(
				[
					...new Set(
						languages.map( ( language ) =>
							worshipLanguageName( language, pageLocale )
						)
					),
				].join( ', ' )
			);
		}
		// Same order and fields as the server-rendered block, which names the
		// country and leaves the region out.
		if ( country ) {
			meta.push( country );
		}

		const offeringAttribute = offeringId
			? ` data-worship-offering-id="${ utils.escapeHtml( offeringId ) }"`
			: '';
		const titleHtml = url
			? `<a class="iarf-cal-worship-catalogue-link" data-worship-directory-link${ offeringAttribute } href="${ utils.escapeHtml(
					url
				) }">${ utils.escapeHtml( heading ) } <span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></a>`
			: `<span class="iarf-cal-worship-offering-title">${ utils.escapeHtml(
					heading
				) }</span>`;
		const metaHtml = meta.length
			? `<span class="iarf-cal-worship-offering-meta">${ meta
					.map( utils.escapeHtml )
					.join( ' &middot; ' ) }</span>`
			: '';
		const backHtml = url
			? `<a class="iarf-cal-worship-catalogue-back" data-worship-directory-link${ offeringAttribute } href="${ utils.escapeHtml(
					url
				) }">${ __( 'View in the online worship directory', 'iarf-network' ) }</a>`
			: '';

		return `<div class="iarf-cal-worship-offering"${ offeringAttribute }>${ titleHtml }${ metaHtml }${ backHtml }</div>`;
	} );

	const content = items.filter( Boolean ).join( '' );
	return content
		? `<div class="iarf-cal-detail-section iarf-cal-worship-catalogue" data-worship-catalogue><h3>${ __(
				'Worship catalogue',
				'iarf-network'
			) }</h3>${ content }</div>`
		: '';
}

function renderCoverDateRibbon( parts ) {
	if ( ! parts ) {
		return '';
	}

	const timeHtml = parts.time
		? `<span class="date-time">${ utils.escapeHtml( parts.time ) }</span>`
		: '';
	const zoneHtml = parts.timezone
		? `<span class="date-zone">${ utils.escapeHtml(
				parts.timezone
			) }</span>`
		: '';
	const classes = [
		'iarf-cal-cover-date-ribbon',
		parts.isRange ? 'is-range' : '',
		parts.isAllDay ? 'is-all-day' : '',
	]
		.filter( Boolean )
		.join( ' ' );
	const label = parts.isAllDay
		? __( 'Event date', 'iarf-network' )
		: __( 'Event date and time', 'iarf-network' );

	return `<div class="${ classes }" aria-label="${ label }"><span class="date-day">${ utils.escapeHtml(
		parts.day
	) }</span><span class="date-month">${ utils.escapeHtml(
		parts.month
	) }</span>${ timeHtml }${ zoneHtml }</div>`;
}

/**
 * Fetches an event in full and puts it in place of a lean worship-grid item
 * (see views/calendar.js), so later readers of state.events (share and
 * notification modals, cover position) see the full event.
 *
 * @param {string|number} eventId Event ID.
 * @return {Promise<Object>} The full event.
 */
export async function fetchFullEvent( eventId ) {
	const event = await api.getEvent( eventId );
	const cachedIndex = state.events.findIndex( ( e ) =>
		utils.isSameId( e.id, eventId )
	);
	if ( cachedIndex >= 0 ) {
		state.events[ cachedIndex ] = event;
	}
	return event;
}

// Each call takes the next number, so a slower answer for an earlier click is dropped.
let latestShowRequest = 0;

export async function show( eventId ) {
	const showRequest = ++latestShowRequest;
	let event = state.events.find( ( e ) => utils.isSameId( e.id, eventId ) );

	// A lean worship-grid item (see views/calendar.js) carries only the
	// fields the grid draws, so it must not be rendered as a complete event.
	if ( event?._iarfCalGridLean ) {
		event = null;
	}

	if ( ! event ) {
		const modal = document.querySelector( '#iarf-cal-event-modal' );
		try {
			// Show a loading indicator if we need to fetch
			if ( modal ) {
				modal.querySelector( '.iarf-cal-modal-body' ).innerHTML =
					`<div class="iarf-cal-loading active"><span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __(
						'Loading details...',
						'iarf-network'
					) }</div>`;
				ui.openModal( modal );
			}

			event = await fetchFullEvent( eventId );
		} catch ( error ) {
			if ( showRequest !== latestShowRequest ) {
				return;
			}
			console.error( 'Error fetching event details:', error );
			ui.showToast(
				__( 'Could not load event details.', 'iarf-network' ),
				'error'
			);
			if ( modal ) {
				ui.closeModal( modal );
			}
			return;
		}
		// A later click owns the dialog, and a dialog closed while loading stays closed.
		if (
			showRequest !== latestShowRequest ||
			( modal && modal.style.display !== 'flex' )
		) {
			return;
		}
	}

	let allSessions = [];
	const mainEventData = { ...event };

	if ( event.event_type === 'parent' ) {
		allSessions = event.sessions || [];
	} else if ( event.parent_id > 0 ) {
		allSessions = event.sessions || [];
	}

	const isArchived = mainEventData.status === 'archived';
	const isAllDay = utils.isEnabledFlag( mainEventData.all_day );

	// Action Buttons
	const notificationButton = notificationsAllowed( {
		embedded: state.embedded,
		preset: state.preset,
	} )
		? utils.renderReminderControl( `<button class="iarf-cal-notification-btn iarf-cal-action-btn" data-event-id="${
				mainEventData.id
			}" title="${ utils.escapeHtml( __( 'Set notification', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
				'Notify',
				'iarf-network'
			) }</button>`, 'iarf-cal-action-btn' )
		: '';
	let interactiveButtons = `
        ${ notificationButton }
        <button class="iarf-cal-share-btn iarf-cal-action-btn" data-event-id="${
			mainEventData.id
		}" title="${ utils.escapeHtml( __( 'Share or Export Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--share" aria-hidden="true"></span> ${ __(
			'Share / Export',
			'iarf-network'
		) }</button>
        ${ utils.renderSaveEventButton(
			mainEventData.id,
			'iarf-cal-action-btn'
		) }`;

	const hasReg =
		utils.isEnabledFlag( mainEventData.requires_registration ) &&
		mainEventData.registration_link;
	const hasCourse = !! mainEventData.course_link;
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
		const primaryActionUrl = regUrl;
		interactiveButtons += `<a href="${ utils.escapeHtml(
			regUrl
		) }" target="_blank" rel="noopener" class="iarf-cal-action-btn iarf-cal-primary-btn" aria-label="${ utils.escapeHtml( btnText ) }"><span class="iarf-cal-icon iarf-cal-icon--${ btnIcon }" aria-hidden="true"></span> ${ btnText }</a>`;

		if (
			mainEventData.category_kind === 'course' &&
			mainEventData.course_link &&
			primaryActionUrl !== mainEventData.course_link
		) {
			interactiveButtons += `<a href="${ utils.escapeHtml(
				mainEventData.course_link
			) }" target="_blank" rel="noopener" class="iarf-cal-action-btn iarf-cal-primary-btn" aria-label="${ utils.escapeHtml( __( 'Go to Course', 'iarf-network' ) ) }">${ __(
				'Course',
				'iarf-network'
			) } <span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span></a>`;
		}
	} else if (
		( mainEventData.online_link ||
			utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ) &&
		[ 'online', 'hybrid' ].includes( mainEventData.location_type )
	) {
		interactiveButtons += `<button class="iarf-cal-zoom-btn iarf-cal-action-btn iarf-cal-primary-btn" data-online-link="${ utils.escapeHtml( mainEventData.online_link || '' ) }" data-requires-sign-in="${ utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ? 'true' : 'false' }" data-course-link="${ utils.escapeHtml(
			mainEventData.course_link || ''
		) }" data-login-not-required="${
			utils.isEnabledFlag( mainEventData.login_not_required )
				? 'true'
				: 'false'
		}" data-event-id="${ event.id }" title="${ utils.escapeHtml( __( 'Join online session', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--video" aria-hidden="true"></span> ${ __(
			'Join',
			'iarf-network'
		) }</button>`;
	}

	const allEventsBtn =
		! state.embedded && window.iarf_cal_data.default_page_url
			? `<div class="iarf-cal-detail-buttons-row"><a href="${ utils.escapeHtml(
					window.iarf_cal_data.default_page_url
				) }" class="iarf-cal-action-btn iarf-cal-all-events-btn"><span class="iarf-cal-icon iarf-cal-icon--arrow-left" aria-hidden="true"></span> ${ __(
					'All Events',
					'iarf-network'
				) }</a></div>`
			: '';

	// Timezone Widget
	const timeOptions = state.designOptions.time_options || [];
	const switchLinkText =
		state.displayTimezone === 'event_local'
			? __( 'your local time', 'iarf-network' )
			: __( 'their local time', 'iarf-network' );
	const switchLinkTz =
		state.displayTimezone === 'event_local'
			? 'browser_detected'
			: 'event_local';
	const chooseLinkHtml = `<a href="#" class="iarf-cal-open-tz-modal iarf-cal-link-btn">${ __(
		'choose any timezone',
		'iarf-network'
	) }</a>`;
	const switchLinkHtml = `<a href="#" class="iarf-cal-tz-switch-link iarf-cal-link-btn" data-tz-switch-to="${ switchLinkTz }">${ switchLinkText }</a>`;
	const timezoneWidgetHtml = `
        <div class="iarf-cal-timezone-widget-area">
            <div class="iarf-cal-timezone-info" style="display: none;">
                <span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span>
                <p id="iarf-cal-tz-infotext">${ sprintf(
					/* translators: %s: the time zone currently used for display, in bold. */
					__( 'Displaying times in %s.', 'iarf-network' ),
					`<strong class="iarf-cal-tz-current-name-info">...</strong>`
				) } ${ sprintf(
					/* translators: 1: link that switches between the visitor's and the event's local time, 2: link that opens the time zone chooser. */
					__(
						'You can view this event in %1$s or %2$s.',
						'iarf-network'
					),
					switchLinkHtml,
					chooseLinkHtml
				) }</p>
                <button class="iarf-cal-timezone-info-close" title="${ utils.escapeHtml( __( 'Dismiss', 'iarf-network' ) ) }">&times;</button>
            </div>
            <div class="iarf-cal-timezone-widget">${
				timeOptions.includes( 'utc' )
					? `<button class="iarf-cal-timezone-btn iarf-cal-tz-utc" title="${ utils.escapeHtml( __( 'Show in UTC', 'iarf-network' ) ) }">UTC</button>`
					: ''
			}</div>
        </div>`;

	// Hero Section
	const heroTitleContent = `${
		utils.isEnabledFlag( event.highlighted )
			? '<span class="iarf-cal-icon iarf-cal-icon--star" aria-hidden="true"></span> '
			: ''
	}${
		event.recurrence_id
			? `<span class="iarf-cal-icon iarf-cal-icon--sync" aria-hidden="true" title="${ utils.escapeHtml( __( 'Recurring Event', 'iarf-network' ) ) }"></span> `
			: ''
	}${ utils.escapeHtml( mainEventData.title ) }`;
	const imagePosition = utils.normalizeImagePosition(
		mainEventData.image_position || 'center center'
	);
	const coverPositionY = utils.getImagePositionY( imagePosition );
	const canPositionCover =
		mainEventData.image_url && window.iarf_cal_data?.can_moderate;
	const coverPositionControls = canPositionCover
		? `<div class="iarf-cal-cover-position-controls" aria-label="${ utils.escapeHtml( __( 'Cover image position controls', 'iarf-network' ) ) }">
                <button type="button" class="iarf-cal-cover-reposition-btn" title="${ utils.escapeHtml( __( 'Reposition cover image', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--arrows-alt-v" aria-hidden="true"></span> ${ __(
					'Reposition Cover',
					'iarf-network'
				) }</button>
                <div class="iarf-cal-cover-position-actions" hidden>
                    <button type="button" class="iarf-cal-cover-position-save">${ __(
						'Save',
						'iarf-network'
					) }</button>
                    <button type="button" class="iarf-cal-cover-position-cancel">${ __(
						'Cancel',
						'iarf-network'
					) }</button>
                    <span class="iarf-cal-cover-position-instruction">${ __(
						'Drag image to reposition',
						'iarf-network'
					) }</span>
                </div>
            </div>`
		: '';
	const organiserNames = getOrganiserNames( mainEventData );
	const locationType =
		typeof mainEventData.location_type === 'string'
			? mainEventData.location_type
			: '';
	const locationTypeLabels = {
		physical: _x( 'Physical', 'event location type', 'iarf-network' ),
		online: _x( 'Online', 'event location type', 'iarf-network' ),
		hybrid: _x( 'Hybrid', 'event location type', 'iarf-network' ),
	};
	const locationTypeFallback =
		locationType.charAt( 0 ).toUpperCase() + locationType.slice( 1 );
	let locationTypeLabel = '';
	if ( locationType ) {
		locationTypeLabel =
			locationTypeLabels[ locationType.toLowerCase() ] ||
			locationTypeFallback;
	}
	const coverDetailItems = [];
	const buildCoverDetailItem = ( label, valueHtml, extraClass = '' ) =>
		`<div class="iarf-cal-cover-detail-item ${ extraClass }"><span class="iarf-cal-cover-detail-label">${ utils.escapeHtml(
			label
		) }</span><span class="iarf-cal-cover-detail-value">${ valueHtml }</span></div>`;

	if ( organiserNames.length ) {
		coverDetailItems.push(
			buildCoverDetailItem(
				_n(
					'Organiser',
					'Organisers',
					organiserNames.length,
					'iarf-network'
				),
				`<span class="iarf-cal-cover-organiser-list">${ organiserNames
					.map(
						( organiserName ) =>
							`<span class="iarf-cal-cover-organiser">${ utils.escapeHtml(
								organiserName
							) }</span>`
					)
					.join( '' ) }</span>`,
				'iarf-cal-cover-detail-organisers'
			)
		);
	}
	if ( mainEventData.country ) {
		coverDetailItems.push(
			buildCoverDetailItem(
				__( 'Country', 'iarf-network' ),
				utils.escapeHtml( mainEventData.country )
			)
		);
	}
	if ( locationTypeLabel ) {
		coverDetailItems.push(
			buildCoverDetailItem(
				__( 'Type', 'iarf-network' ),
				utils.escapeHtml( locationTypeLabel )
			)
		);
	}
	if ( mainEventData.category_name ) {
		coverDetailItems.push(
			buildCoverDetailItem(
				__( 'Category', 'iarf-network' ),
				utils.escapeHtml( mainEventData.category_name )
			)
		);
	}
	const coverDetailsHtml = coverDetailItems.length
		? `<div class="iarf-cal-detail-hero-cover-details" aria-label="${ utils.escapeHtml( __( 'Event details', 'iarf-network' ) ) }">${ coverDetailItems.join( '' ) }</div>`
		: '';
	const showCoverDateRibbon =
		!! mainEventData.start_date &&
		allSessions.length === 0 &&
		! ( mainEventData.recurrence_id && mainEventData.recurrence_type );
	const coverDateRibbonParts = showCoverDateRibbon
		? formatCoverDateRibbonParts(
				mainEventData.start_date,
				mainEventData.end_date,
				state.displayTimezone,
				mainEventData.event_timezone,
				{ allDay: isAllDay }
			)
		: null;
	const coverDateRibbonHtml = renderCoverDateRibbon( coverDateRibbonParts );
	const heroWrapperClasses = [
		'iarf-cal-detail-hero-wrapper',
		coverDateRibbonHtml ? 'has-date-ribbon' : '',
		coverDateRibbonParts?.isRange ? 'has-date-range-ribbon' : '',
	]
		.filter( Boolean )
		.join( ' ' );
	const heroWrapperHtml = `
        <div class="${ heroWrapperClasses }" data-image-position="${ utils.escapeHtml(
			imagePosition
		) }" data-image-position-y="${ coverPositionY }">
				<div class="iarf-cal-detail-hero">
					${
						mainEventData.image_url
							? utils.renderEventImage(
									mainEventData,
									'hero',
									mainEventData.title,
									{
										className: 'iarf-cal-detail-hero-image',
										loading: 'eager',
										fetchPriority: 'high',
										style: `object-position: ${ imagePosition };`,
										useSrcset: true,
									}
								)
							: `<div class="iarf-cal-detail-hero-image no-image"></div>`
					}
                ${ coverPositionControls }
                ${ coverDetailsHtml }
                ${ coverDateRibbonHtml }
                <div class="iarf-cal-detail-hero-actions">${ interactiveButtons }</div>
            </div>
        </div>
        <div class="iarf-cal-detail-intro">
            <h1 class="iarf-cal-detail-hero-title">${ heroTitleContent }</h1>
        </div>`;

	// Date & Time Section
	let dateTimeSectionHtml = '';
	if ( allSessions.length > 0 ) {
		const sessionListHtml = allSessions
			.map( ( s ) => {
				// Safety check: ensure session object and start_date exist
				if ( ! s || ! s.start_date ) {
					return '';
				}

				const s_start = formatDateTimeInTimezone(
					s.start_date,
					state.displayTimezone,
					s.event_timezone,
					{ allDay: utils.isEnabledFlag( s.all_day ) }
				);
				const s_end =
					s.end_date && s.end_date !== s.start_date
						? formatDateTimeInTimezone(
								s.end_date,
								state.displayTimezone,
								s.event_timezone,
								{ allDay: utils.isEnabledFlag( s.all_day ) }
							)
						: null;

				let timeString = s_start.isAllDay
					? s_start.date
					: sprintf(
							/* translators: 1: date, 2: time. */
							__( '%1$s at %2$s', 'iarf-network' ),
							s_start.date,
							s_start.time
						);
				if ( s_end ) {
					if ( s_start.isAllDay ) {
						timeString +=
							s_start.isoDate === s_end.isoDate
								? ''
								: ` - ${ s_end.date }`;
					} else {
						timeString +=
							s_start.isoDate === s_end.isoDate
								? ` - ${ s_end.time }`
								: ` - ${ sprintf(
										/* translators: 1: date, 2: time. */
										__( '%1$s at %2$s', 'iarf-network' ),
										s_end.date,
										s_end.time
									) }`;
					}
				}
				if ( ! s_start.isAllDay ) {
					timeString = sprintf(
						/* translators: 1: date or time, 2: time zone. */
						__( '%1$s (%2$s)', 'iarf-network' ),
						timeString,
						s_start.timezone
					);
				}

				// Safety for title
				const rawTitle = s.title || '';
				const sessionTitle = rawTitle.startsWith(
					mainEventData.title + ': '
				)
					? rawTitle.substring( mainEventData.title.length + 2 )
					: rawTitle;

				return `<li class="iarf-cal-session-list-item ${
					utils.isSameId( s.id, event.id ) ? 'current-session' : ''
				}"><div class="iarf-cal-session-item-title">${ utils.escapeHtml(
					sessionTitle
				) }</div><div class="iarf-cal-session-item-time"><span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span> ${ timeString }</div></li>`;
			} )
			.join( '' );

		dateTimeSectionHtml = `<div class="iarf-cal-detail-section"><h3>${ __(
			'Date & Time',
			'iarf-network'
		) }</h3><div class="iarf-cal-sessions-info-box view-mode"><div class="iarf-cal-form-notice"><span class="iarf-cal-icon iarf-cal-icon--info-circle" aria-hidden="true"></span><span>${ __(
			'To accommodate members from different parts of the globe, this event will be repeated.',
			'iarf-network'
		) }</span></div><ul class="iarf-cal-session-list">${ sessionListHtml }</ul></div></div>`;
	} else if ( ! showCoverDateRibbon ) {
		const displayStart = formatDateTimeInTimezone(
			event.start_date,
			state.displayTimezone,
			event.event_timezone,
			{ allDay: isAllDay }
		);
		const displayEnd =
			event.end_date && event.end_date !== event.start_date
				? formatDateTimeInTimezone(
						event.end_date,
						state.displayTimezone,
						event.event_timezone,
						{ allDay: isAllDay }
					)
				: null;
		let timeString = displayStart.isAllDay
			? displayStart.date
			: sprintf(
					/* translators: 1: date, 2: time. */
					__( '%1$s at %2$s', 'iarf-network' ),
					displayStart.date,
					displayStart.time
				);
		if ( displayEnd ) {
			if ( displayStart.isAllDay ) {
				timeString +=
					displayStart.isoDate === displayEnd.isoDate
						? ''
						: ` - ${ displayEnd.date }`;
			} else {
				timeString +=
					displayStart.isoDate === displayEnd.isoDate
						? ` - ${ displayEnd.time }`
						: ` - ${ sprintf(
								/* translators: 1: date, 2: time. */
								__( '%1$s at %2$s', 'iarf-network' ),
								displayEnd.date,
								displayEnd.time
							) }`;
			}
		}
		if ( ! displayStart.isAllDay ) {
			timeString = sprintf(
				/* translators: 1: date or time, 2: time zone. */
				__( '%1$s (%2$s)', 'iarf-network' ),
				timeString,
				displayStart.timezone
			);
		}
		const recurrenceNotice =
			event.recurrence_id && event.recurrence_type
				? `<p class="iarf-cal-recurrence-notice"><span class="iarf-cal-icon iarf-cal-icon--sync" aria-hidden="true"></span> ${ __(
						'This is a recurring event. Please check the calendar for all occurrences.',
						'iarf-network'
					) }</p>`
				: '';
		dateTimeSectionHtml = `<div class="iarf-cal-detail-section"><h3>${
			displayStart.isAllDay
				? __( 'Date', 'iarf-network' )
				: __( 'Date & Time', 'iarf-network' )
		}</h3><p class="iarf-cal-formatted-date">${ timeString }</p>${ recurrenceNotice }</div>`;
	}

	// Other sections
	const worshipCatalogueSection =
		renderWorshipCatalogueSection( mainEventData );
	const descriptionSection = `<div class="iarf-cal-detail-section"><h3>${ __(
		'Description',
		'iarf-network'
	) }</h3><div class="iarf-cal-detail-description">${ utils.sanitizeHtml(
		mainEventData.description
	) }</div></div>`;

	const publicContributors = Array.isArray( mainEventData.contributors )
		? mainEventData.contributors.filter(
				( contributor ) => contributor?.name
			)
		: [];
	const contributorsSection = publicContributors.length
		? `<div class="iarf-cal-detail-section iarf-cal-contact-section"><h3>${ utils.escapeHtml(
				__( 'Instructors & Contributors', 'iarf-network' )
			) }</h3><div class="iarf-cal-contributor-profiles">${ publicContributors
				.map( ( contributor ) => {
					const avatar = contributor.photo_url
						? `<div class="iarf-cal-contact-avatar"><img src="${ utils.escapeHtml(
								contributor.photo_url
							) }" alt="${ utils.escapeHtml(
								contributor.name
							) }" class="avatar avatar-150 photo"></div>`
						: '';
					const name = contributor.profile_url
						? `<h4 class="iarf-cal-contact-name"><a href="${ utils.escapeHtml(
								contributor.profile_url
							) }" target="_blank" rel="noopener">${ utils.escapeHtml(
								contributor.name
							) }</a></h4>`
						: `<h4 class="iarf-cal-contact-name">${ utils.escapeHtml(
								contributor.name
							) }</h4>`;
					const role = `<div class="iarf-cal-contributor-role">${ utils.escapeHtml(
						utils.formatContributorRole( contributor.role )
					) }</div>`;
					const bio = contributor.bio
						? `<div class="iarf-cal-contact-bio">${ utils.sanitizeHtml(
								contributor.bio
							) }</div>`
						: '';
					return `<div class="iarf-cal-contact-profile">${ avatar }<div class="iarf-cal-contact-info">${ name }${ role }${ bio }</div></div>`;
				} )
				.join( '' ) }</div></div>`
		: '';

	// An explicit Calendar contact remains separate from LMS contributors.
	let contactSection = '';
	let showContact = false;
	let contactName = '';
	let contactAvatarHtml = '';
	let contactBioText = '';
	let contactUrl = '';
	const contactHeader = sprintf(
		/* translators: %s: name of the network. */
		__( '%s Contact', 'iarf-network' ),
		window.iarf_cal_data?.network_name || __( 'Network', 'iarf-network' )
	);

	if ( mainEventData.contact_is_bp_user && mainEventData.contact_bp_url ) {
		showContact = true;
		contactName = mainEventData.contact_display_name || '';
		contactBioText = mainEventData.contact_bio || '';
		contactAvatarHtml = mainEventData.contact_avatar || '';
		contactUrl = mainEventData.contact_bp_url || '';
	}

	if ( showContact && contactName ) {
		const avatarDiv = contactAvatarHtml
			? `<div class="iarf-cal-contact-avatar">${ contactAvatarHtml }</div>`
			: '';
		const nameHeading = contactUrl
			? `<h4 class="iarf-cal-contact-name"><a href="${ utils.escapeHtml(
					contactUrl
				) }" target="_blank">${ utils.escapeHtml(
					contactName
				) }</a></h4>`
			: `<h4 class="iarf-cal-contact-name">${ utils.escapeHtml(
					contactName
				) }</h4>`;
		const bioDiv = contactBioText
			? `<div class="iarf-cal-contact-bio"><p>${ utils
					.escapeHtml( contactBioText )
					.replace( /\n\n+/g, '</p><p>' )
					.replace( /\n/g, '<br>' ) }</p></div>`
			: '';
		contactSection = `<div class="iarf-cal-detail-section iarf-cal-contact-section"><h3>${ utils.escapeHtml(
			contactHeader
		) }</h3><div class="iarf-cal-contact-profile">${ avatarDiv }<div class="iarf-cal-contact-info">${ nameHeading }${ bioDiv }</div></div></div>`;
	}

	const regLinkVal =
		mainEventData.registration_link || mainEventData.course_link;
	const showRegSection =
		( utils.isEnabledFlag( mainEventData.requires_registration ) &&
			regLinkVal ) ||
		mainEventData.course_link;
	let registrationDeadlineHtml = '';
	if ( mainEventData.registration_deadline ) {
		const deadline = formatDateTimeInTimezone(
			mainEventData.registration_deadline,
			state.displayTimezone,
			mainEventData.event_timezone
		);
		let deadlineSentence;
		if ( deadline.time && deadline.timezone ) {
			deadlineSentence = sprintf(
				/* translators: 1: date of the registration deadline, 2: time of day, 3: time zone name. */
				__(
					'The registration deadline is %1$s at %2$s (%3$s).',
					'iarf-network'
				),
				deadline.date,
				deadline.time,
				deadline.timezone
			);
		} else if ( deadline.time ) {
			deadlineSentence = sprintf(
				/* translators: 1: date of the registration deadline, 2: time of day. */
				__(
					'The registration deadline is %1$s at %2$s.',
					'iarf-network'
				),
				deadline.date,
				deadline.time
			);
		} else {
			deadlineSentence = sprintf(
				/* translators: %s: date of the registration deadline. */
				__( 'The registration deadline is %s.', 'iarf-network' ),
				deadline.date
			);
		}
		registrationDeadlineHtml = `<p class="iarf-cal-registration-deadline">${ deadlineSentence }</p>`;
	}
	const registrationSection = showRegSection
		? `<div class="iarf-cal-detail-section"><h3>${ __(
				'Registration',
				'iarf-network'
			) }</h3><p>${ sprintf(
				/* translators: 1: opening link tag for the registration link, 2: closing link tag. */
				__(
					'You can register for the event %1$shere%2$s.',
					'iarf-network'
				),
				`<a href="${ utils.escapeHtml(
					regLinkVal
				) }" target="_blank" rel="noopener">`,
				'</a>'
			) }</p>${ registrationDeadlineHtml }</div>`
		: '';

	const onlinePendingSection =
		utils.isEnabledFlag( mainEventData.online_link_pending ) &&
		! mainEventData.online_link &&
		[ 'online', 'hybrid' ].includes( mainEventData.location_type )
			? `<div class="iarf-cal-detail-section"><h3>${ __(
					'Online Access',
					'iarf-network'
				) }</h3><p>${ __(
					'The online link will be added later.',
					'iarf-network'
				) }</p></div>`
			: '';
	const videoSection = mainEventData.video_url
		? `<div class="iarf-cal-detail-section"><h3>${ __(
				'Video',
				'iarf-network'
			) }</h3><div class="iarf-cal-detail-video">${
				mainEventData.video_type === 'youtube'
					? videoField( mainEventData.video_url )
					: `<video controls><source src="${ utils.escapeHtml(
							mainEventData.video_url
						) }" type="video/mp4"></video>`
			}</div></div>`
		: '';
	const tagsSection =
		mainEventData.tags && mainEventData.tags.length > 0
			? `<div class="iarf-cal-detail-section"><h3>${ __(
					'Tags',
					'iarf-network'
				) }</h3><div class="iarf-cal-detail-tags">${ mainEventData.tags
					.map(
						( tag ) =>
							`<span class="iarf-cal-tag">${ utils.escapeHtml(
								tag
							) }</span>`
					)
					.join( '' ) }</div></div>`
			: '';
	const readMoreSection = mainEventData.read_more_link
		? `<div class="iarf-cal-detail-section"><h3>${ __(
				'More Information',
				'iarf-network'
			) }</h3><div class="iarf-cal-detail-actions"><button class="iarf-cal-read-more iarf-cal-open-url" data-open-url="${ utils.escapeHtml(
				mainEventData.read_more_link
			) }">${ __(
				'Read More',
				'iarf-network'
			) } <span class="iarf-cal-icon iarf-cal-icon--external-link" aria-hidden="true"></span></button></div></div>`
		: '';
	const sourceEditSection = mainEventData.source_edit_url
		? `<div class="iarf-cal-detail-section"><div class="iarf-cal-detail-actions"><a class="iarf-cal-read-more" href="${ utils.escapeHtml(
				mainEventData.source_edit_url
			) }">${ __(
				'Edit Course',
				'iarf-network'
			) } <span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span></a></div></div>`
		: '';

	const modal = document.querySelector( '#iarf-cal-event-modal' );
	if ( modal ) {
		modal.querySelector( '.iarf-cal-modal-body' ).innerHTML = `
            <div class="iarf-cal-event-details ${
				isArchived ? 'archived' : ''
			}" data-event-id="${ event.id }">
                <div class="iarf-cal-detail-header-actions">
                    ${ timezoneWidgetHtml }
                    ${ allEventsBtn }
                </div>
                ${ heroWrapperHtml }
                <div class="iarf-cal-detail-body-content">
                    ${ dateTimeSectionHtml }
                    ${ attendanceBox( mainEventData ) }
                    ${ descriptionSection }
					${ worshipCatalogueSection }
					${ contributorsSection }
                    ${ contactSection }
                    ${ registrationSection }
                    ${ onlinePendingSection }
                    ${ videoSection }
                    ${ tagsSection }
                    ${ readMoreSection }
					${ sourceEditSection }
                </div>
            </div>`;
		ui.openModal( modal );
		fillAttendance( modal );

		// Manually update timezone widget inside the newly rendered modal
		const tzNameInfo = modal.querySelector(
			'.iarf-cal-tz-current-name-info'
		);
		if ( tzNameInfo ) {
			tzNameInfo.textContent = formatTimezoneName(
				state.displayTimezone
			);
		}
		if ( sessionStorage.getItem( 'iarf-cal-tz-info-closed' ) !== 'true' ) {
			const tzInfo = modal.querySelector( '.iarf-cal-timezone-info' );
			if ( tzInfo ) {
				tzInfo.style.display = 'flex';
			}
		}
	}
}
