import state from '../state';
import * as utils from '../utils';
import { formatDateTimeInTimezone } from '../timezone';
import { __, _n, sprintf } from '../i18n';
import { notificationsAllowed, worshipEmptyMessage } from '../worship-query';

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

function renderCard( event, options = {} ) {
	const isCarousel = options.isCarousel || false;
	const isParent = event.event_type === 'parent';
	const mainEventData = isParent ? event : event;

	const isHighlighted = utils.isEnabledFlag( mainEventData.highlighted );
	const isArchived = mainEventData.status === 'archived';
	const recurringIcon = mainEventData.recurrence_id
		? `<span class="iarf-cal-icon iarf-cal-icon--sync" aria-hidden="true" title="${ utils.escapeHtml( __( 'Recurring Event', 'iarf-network' ) ) }"></span> `
		: '';
	const titleContent = `${
		isHighlighted
			? '<span class="iarf-cal-icon iarf-cal-icon--star" aria-hidden="true"></span> '
			: ''
	}${ recurringIcon }${ utils.escapeHtml( mainEventData.title ) }`;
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
		titleRenderContent = `<a href="${ utils.escapeHtml(
			mainEventData.event_url
		) }">${ titleContent }</a>`;
		viewDetailsButtonHtml = '';
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"`;
	} else {
		titleRenderContent = titleContent;
		viewDetailsButtonHtml = `<button class="iarf-cal-read-more" data-event-id="${
			mainEventData.id
		}">${ __(
			'View Details',
			'iarf-network'
		) } <span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></button>`;
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"`;
	}

	const organiserNames = Array.isArray( mainEventData.organisers )
		? utils.normalizeSeparatedList( mainEventData.organisers )
		: utils.normalizeSeparatedList( mainEventData.organiser_detail );
	const organiserMetaHtml = organiserNames.length
		? `<span class="iarf-cal-meta-item iarf-cal-organiser-inline-list"><span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span> ${ organiserNames
				.map(
					( organiserName ) =>
						`<span class="clickable" data-filter-type="organiser" data-filter-value="${ utils.escapeHtml(
							organiserName
						) }" title="${ utils.escapeHtml( __( 'Click to filter by this organiser', 'iarf-network' ) ) }">${ utils.escapeHtml( organiserName ) }</span>`
				)
				.join( '' ) }</span>`
		: '';
	const contributorSummary = utils.getContributorSummary(
		mainEventData.contributors
	);
	const contributorMetaHtml = contributorSummary
		? `<span class="iarf-cal-meta-item iarf-cal-contributor-inline-list"><span class="iarf-cal-icon iarf-cal-icon--user-tie" aria-hidden="true"></span> ${ utils.escapeHtml(
				contributorSummary.label
			) }: ${ contributorSummary.names
				.map( utils.escapeHtml )
				.join( ', ' ) }</span>`
		: '';

	const cardClass = isCarousel
		? 'iarf-cal-card iarf-cal-carousel-cell'
		: 'iarf-cal-card';
	const notificationHtml = notificationsAllowed( {
		embedded: state.embedded,
		preset: state.preset,
	} )
		? utils.renderReminderControl( `<button class="iarf-cal-notification-btn" data-event-id="${
				mainEventData.id
			}" title="${ utils.escapeHtml( __( 'Set notification', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
				'Notify',
				'iarf-network'
			) }</button>`, '', __( 'Notify', 'iarf-network' ) )
		: '';
	let topActions = `
        ${ notificationHtml }
        <button class="iarf-cal-share-btn" data-event-id="${
			mainEventData.id
		}" title="${ utils.escapeHtml( __( 'Share or Export Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--share" aria-hidden="true"></span> ${ __(
			'Share / Export',
			'iarf-network'
		) }</button>
        ${ utils.renderSaveEventButton( mainEventData.id ) }`;
	if ( mainEventData.source_edit_url ) {
		topActions += `<a class="iarf-cal-edit-btn" href="${ utils.escapeHtml(
			mainEventData.source_edit_url
		) }" title="${ utils.escapeHtml( __( 'Edit Course', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span> ${ __(
			'Edit Course',
			'iarf-network'
		) }</a>`;
	}
	if ( mainEventData.can_edit ) {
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

	const displayStart = formatDateTimeInTimezone(
		event.start_date,
		state.displayTimezone,
		event.event_timezone,
		{ allDay: utils.isEnabledFlag( event.all_day ) }
	);
	// The time zone banner above the calendar names the zone once for every card.
	const timeString = displayStart.isAllDay
		? displayStart.date
		: displayStart.time;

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

	let regTargetUrl = '';
	if ( hasReg ) {
		regTargetUrl = mainEventData.registration_link;
	} else if ( hasCourse ) {
		regTargetUrl = mainEventData.course_link;
	}
	const courseButtonHtml =
		mainEventData.category_kind === 'course' &&
		mainEventData.course_link &&
		regTargetUrl !== mainEventData.course_link
			? `<button class="iarf-cal-read-more iarf-cal-open-url" data-open-url="${ utils.escapeHtml(
					mainEventData.course_link
				) }">${ __(
					'Go to course',
					'iarf-network'
				) } <span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span></button>`
			: '';
	const sessionCount =
		isParent && mainEventData.sessions ? mainEventData.sessions.length : 0;
	let sessionsListHtml = '';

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

	return `
        <div class="${ cardClass } ${ isHighlighted ? 'highlighted' : '' } ${
			isArchived ? 'archived' : ''
		}" data-event-id="${ mainEventData.id }">
            <div class="iarf-cal-card-top-actions">${ topActions }</div>
            <div class="iarf-cal-card-image iarf-cal-clickable-image ${
				! mainEventData.image_url ? 'no-image' : ''
			}" title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }">
                ${
					mainEventData.image_url
						? utils.renderEventImage(
								mainEventData,
								'card',
								mainEventData.title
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
                    ${ organiserMetaHtml }
					${ contributorMetaHtml }
                </div>
                ${ sessionsListHtml }
                <div class="iarf-cal-card-description">${ utils.truncateText(
					mainEventData.description,
					100
				) }</div>
                <div class="iarf-cal-card-footer">
                    <div class="iarf-cal-card-footer-actions">
                        ${ viewDetailsButtonHtml }
                        ${ courseButtonHtml }
                    </div>
                </div>
            </div>
        </div>
    `;
}

export function render() {
	const contentEl = state.container.querySelector( '.iarf-cal-content' );
	if ( ! contentEl ) {
		return;
	}

	let cardsHtml = '<div class="iarf-cal-cards">';

	const customCardContent = document.getElementById(
		'iarf-cal-custom-card-content'
	)?.innerHTML;
	if ( customCardContent && customCardContent.trim() !== '' ) {
		cardsHtml += `<div class="iarf-cal-card iarf-cal-custom-card">${ customCardContent }</div>`;
	}

	if ( state.events.length === 0 ) {
		cardsHtml += `<p>${ utils.escapeHtml(
			worshipEmptyMessage( {
				embedded: state.embedded,
				preset: state.preset,
			} )
		) }</p>`;
	} else {
		const eventsToRender = [ ...state.events ];
		const highlightedEventIndex = eventsToRender.findIndex( ( e ) =>
			utils.isEnabledFlag( e.highlighted )
		);
		if ( highlightedEventIndex > 0 ) {
			const [ highlightedEvent ] = eventsToRender.splice(
				highlightedEventIndex,
				1
			);
			eventsToRender.unshift( highlightedEvent );
		}
		cardsHtml += eventsToRender
			.map( ( event ) => renderCard( event ) )
			.join( '' );
	}

	if (
		state.filters.upcoming &&
		! state.atts.hide_menu &&
		! state.atts.show_past_events &&
		! state.embedded
	) {
		cardsHtml += `
            <div class="iarf-cal-load-past">
                <button class="iarf-cal-load-past-btn"><span class="iarf-cal-icon iarf-cal-icon--history" aria-hidden="true"></span> ${ __(
					'Load Past Events',
					'iarf-network'
				) }</button>
            </div>
        `;
	}

	cardsHtml += '</div>';
	contentEl.innerHTML = cardsHtml;
}

export function append( pastEvents, isInitialLoad = false ) {
	const contentEl = state.container.querySelector( '.iarf-cal-content' );
	if ( ! contentEl ) {
		return;
	}

	let pastCardsContainer = contentEl.querySelector( '.iarf-cal-past-cards' );

	if ( isInitialLoad && pastEvents.length > 0 ) {
		// The separator is inserted into the main content area, not the flex container.
		const separatorHtml = `
            <div class="iarf-cal-past-events-separator" style="width: 100%; text-align: left; margin: 20px 0;">
                <h3 style="margin-bottom: 20px;">${ __( 'Past Events', 'iarf-network' ) }</h3>
            </div>
        `;
		contentEl.insertAdjacentHTML( 'beforeend', separatorHtml );

		// A new container for past event cards is created and added.
		const pastContainerHtml =
			'<div class="iarf-cal-cards iarf-cal-past-cards"></div>';
		contentEl.insertAdjacentHTML( 'beforeend', pastContainerHtml );
		pastCardsContainer = contentEl.querySelector( '.iarf-cal-past-cards' );
	}

	if ( ! pastCardsContainer ) {
		return;
	}

	// Remove existing load more button from within the past events container
	const existingLoadMore = pastCardsContainer.querySelector(
		'.iarf-cal-load-more-past'
	);
	if ( existingLoadMore ) {
		existingLoadMore.remove();
	}

	const pastEventsHtml = pastEvents
		.map( ( event ) => renderCard( event ) )
		.join( '' );
	pastCardsContainer.insertAdjacentHTML( 'beforeend', pastEventsHtml );

	const perPage = state.atts.past_events_per_page || 6;
	if ( pastEvents.length >= perPage ) {
		const loadMoreHtml = `
            <div class="iarf-cal-load-more-past" style="width: 100%; text-align: center; margin: 20px 0;">
                <button class="iarf-cal-load-more-past-btn"><span class="iarf-cal-icon iarf-cal-icon--history" aria-hidden="true"></span> ${ __(
					'Load More Past Events',
					'iarf-network'
				) }</button>
            </div>
        `;
		pastCardsContainer.insertAdjacentHTML( 'beforeend', loadMoreHtml );
	}
}
