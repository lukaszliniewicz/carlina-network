import state from '../state';
import * as utils from '../utils';
import { formatDateTimeInTimezone } from '../timezone';
import { __, _n, sprintf } from '../i18n';
import { notificationsAllowed, worshipEmptyMessage } from '../worship-query';

function renderListItem( event ) {
	const isParent = event.event_type === 'parent';
	const isEmbeddedWorship = state.embedded && state.preset === 'worship';
	const mainEventData = event;

	const isHighlighted = utils.isEnabledFlag( mainEventData.highlighted );
	const isArchived = mainEventData.status === 'archived';
	const recurringIcon = mainEventData.recurrence_id
		? `<span class="iarf-cal-icon iarf-cal-icon--sync" aria-hidden="true" title="${ utils.escapeHtml( __( 'Recurring Event', 'iarf-network' ) ) }"></span> `
		: '';
	const titleContent = `${ recurringIcon }${ utils.escapeHtml(
		mainEventData.title
	) }`;
	const isOverrideLink =
		utils.isEnabledFlag( mainEventData.use_override_link ) &&
		mainEventData.override_link;

	let titleRenderContent;
	let viewDetailsButtonHtml;
	let titleTagAttributes = `class="iarf-cal-list-title iarf-cal-list-title-link"`;

	if ( isOverrideLink ) {
		const url = utils.escapeHtml( mainEventData.override_link );
		titleRenderContent = `<a href="${ url }" target="_blank" rel="noopener noreferrer">${ titleContent }</a>`;
		viewDetailsButtonHtml = state.designOptions.title_link_only
			? ''
			: `<a href="${ url }" target="_blank" rel="noopener noreferrer" class="iarf-cal-read-more" title="${ utils.escapeHtml(
					__( 'Go to external page', 'iarf-network' )
				) }"><span class="iarf-cal-icon iarf-cal-icon--external-link-alt" aria-hidden="true"></span></a>`;
		titleTagAttributes += ` title="${ utils.escapeHtml(
			__( 'Go to external page', 'iarf-network' )
		) }"`;
	} else if ( state.designOptions.title_link_only ) {
		titleRenderContent = `<a href="${ utils.escapeHtml(
			mainEventData.event_url
		) }">${ titleContent }</a>`;
		viewDetailsButtonHtml = '';
		titleTagAttributes += ` title="${ utils.escapeHtml(
			__( 'Click to view details', 'iarf-network' )
		) }"`;
	} else {
		titleRenderContent = isEmbeddedWorship
			? `<button type="button" class="iarf-cal-list-title-button" data-event-id="${ utils.escapeHtml(
					mainEventData.id
				) }">${ titleContent }</button>`
			: titleContent;
		viewDetailsButtonHtml = `<button class="iarf-cal-read-more" data-event-id="${
			mainEventData.id
		}" title="${ utils.escapeHtml( __( 'View Details', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--arrow-right" aria-hidden="true"></span></button>`;
		titleTagAttributes += ` title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"`;
	}

	// Admin Actions (Icons only to save space)
	let adminActions = '';
	if ( mainEventData.source_edit_url ) {
		adminActions += `<a class="iarf-cal-edit-btn" href="${ utils.escapeHtml(
			mainEventData.source_edit_url
		) }" title="${ utils.escapeHtml( __( 'Edit Course', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span></a>`;
	}
	if ( mainEventData.can_edit ) {
		adminActions += `<button class="iarf-cal-edit-btn" data-event-id="${
			mainEventData.id
		}" title="${ utils.escapeHtml( __( 'Edit Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--edit" aria-hidden="true"></span></button>`;
		if ( window.iarf_cal_data.can_moderate ) {
			adminActions += `<button class="iarf-cal-delete-btn" data-event-id="${
				mainEventData.id
			}" title="${ utils.escapeHtml( __( 'Delete Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--trash" aria-hidden="true"></span></button>`;
		}
	}

	const organiserNames = Array.isArray( mainEventData.organisers )
		? utils.normalizeSeparatedList( mainEventData.organisers )
		: utils.normalizeSeparatedList( mainEventData.organiser_detail );
	const organiserMetaHtml = organiserNames.length
		? `<span class="iarf-cal-organiser-inline-list"><span class="iarf-cal-icon iarf-cal-icon--users" aria-hidden="true"></span> ${ organiserNames
				.map( ( organiserName ) =>
					isEmbeddedWorship
						? `<span>${ utils.escapeHtml( organiserName ) }</span>`
						: `<span class="clickable" data-filter-type="organiser" data-filter-value="${ utils.escapeHtml(
								organiserName
							) }" title="${ utils.escapeHtml( __( 'Click to filter by this organiser', 'iarf-network' ) ) }">${ utils.escapeHtml( organiserName ) }</span>`
				)
				.join( '' ) }</span>`
		: '';
	const contributorSummary = utils.getContributorSummary(
		mainEventData.contributors
	);
	const contributorMetaHtml = contributorSummary
		? `<span class="iarf-cal-contributor-inline-list"><span class="iarf-cal-icon iarf-cal-icon--user-tie" aria-hidden="true"></span> ${ utils.escapeHtml(
				contributorSummary.label
			) }: ${ contributorSummary.names.map( utils.escapeHtml ).join( ', ' ) }</span>`
		: '';

	// Date & Time Logic
	let dayContent = '';
	let monthContent = '';
	let timeString = '';
	let sessionsDisplayHtml = '';
	const isAllDay = utils.isEnabledFlag( event.all_day );

	const startDate = formatDateTimeInTimezone(
		event.start_date,
		state.displayTimezone,
		event.event_timezone,
		{ allDay: isAllDay }
	);
	const displayTimezone = isEmbeddedWorship
		? startDate.timezoneShort || startDate.timezone
		: startDate.timezone;
	const endDate =
		event.end_date && event.end_date !== event.start_date
			? formatDateTimeInTimezone(
					event.end_date,
					state.displayTimezone,
					event.event_timezone,
					{ allDay: isAllDay }
				)
			: null;

	if (
		isParent &&
		mainEventData.sessions &&
		mainEventData.sessions.length > 0
	) {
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
		const firstSessionDate = sessionDates[ 0 ];
		const lastSessionDate = sessionDates[ sessionDates.length - 1 ];

		if ( uniqueDays.length > 1 ) {
			dayContent = `${ firstSessionDate.dayOfMonth }-${ lastSessionDate.dayOfMonth }`;
			monthContent = firstSessionDate.monthShort;
			if ( firstSessionDate.month !== lastSessionDate.month ) {
				monthContent += `/${ lastSessionDate.monthShort }`;
			}
		} else {
			dayContent = firstSessionDate.dayOfMonth;
			monthContent = firstSessionDate.monthShort;
		}

		timeString = sprintf(
			/* translators: %d: number of sessions in a multi-session event. */
			_n(
				'%d session',
				'%d sessions',
				mainEventData.sessions.length,
				'iarf-network'
			),
			mainEventData.sessions.length
		);

		// Compact Sessions List
		const sessionsList = mainEventData.sessions
			.slice( 0, 2 )
			.map( ( session ) => {
				const sessionAllDay = utils.isEnabledFlag( session.all_day );
				const displayStart = formatDateTimeInTimezone(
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
				let sessionDateText = displayStart.isAllDay
					? displayStart.date
					: sprintf(
							/* translators: 1: date, 2: time. */
							__( '%1$s at %2$s', 'iarf-network' ),
							displayStart.date,
							displayStart.time
						);
				if ( ! displayStart.isAllDay ) {
					sessionDateText = sprintf(
						/* translators: 1: date or time, 2: time zone. */
						__( '%1$s (%2$s)', 'iarf-network' ),
						sessionDateText,
						displayStart.timezone
					);
				}
				return `<div class="iarf-cal-session-entry">
                <span class="iarf-cal-session-title">${ utils.escapeHtml(
					sessionTitle
				) }</span>:
                <span class="iarf-cal-meta-item time">${ sessionDateText }</span>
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
		sessionsDisplayHtml = `<div class="iarf-cal-sessions-display">${ sessionsList }${ moreSessions }</div>`;
	} else if ( endDate && startDate.isoDate !== endDate.isoDate ) {
		dayContent = `${ startDate.dayOfMonth }-${ endDate.dayOfMonth }`;
		monthContent = startDate.monthShort;
		if ( startDate.month !== endDate.month ) {
			monthContent += `/${ endDate.monthShort }`;
		}
		timeString = startDate.isAllDay
			? `${ startDate.date } - ${ endDate.date }`
			: sprintf(
					/* translators: 1: date or time, 2: time zone. */
					__( '%1$s (%2$s)', 'iarf-network' ),
					startDate.time,
					displayTimezone
				);
	} else {
		dayContent = startDate.dayOfMonth;
		monthContent = startDate.monthShort;
		timeString = startDate.isAllDay
			? startDate.date
			: sprintf(
					/* translators: 1: date or time, 2: time zone. */
					__( '%1$s (%2$s)', 'iarf-network' ),
					startDate.time,
					displayTimezone
				);
	}

	let locationMeta;
	if ( mainEventData.location_type === 'hybrid' ) {
		locationMeta = `
            <span><span class="iarf-cal-icon iarf-cal-icon--map-marker-alt" aria-hidden="true"></span> ${
				utils.escapeHtml( mainEventData.location_detail ) ||
				__( 'Physical', 'iarf-network' )
			}</span>
            <span><span class="iarf-cal-icon iarf-cal-icon--globe" aria-hidden="true"></span> ${ __(
				'Hybrid',
				'iarf-network'
			) }</span>`;
	} else {
		locationMeta = `<span><span class="iarf-cal-icon iarf-cal-icon--${
			mainEventData.location_type === 'online'
				? 'globe'
				: 'map-marker-alt'
		}" aria-hidden="true"></span> ${
			mainEventData.location_type === 'online'
				? __( 'Online', 'iarf-network' )
				: utils.escapeHtml( mainEventData.location_detail ) ||
					__( 'Physical', 'iarf-network' )
		}</span>`;
	}

	const hasReg =
		utils.isEnabledFlag( mainEventData.requires_registration ) &&
		mainEventData.registration_link;
	const hasCourse = !! mainEventData.course_link;
	let joinBtnHtml = '';

	if ( hasReg || hasCourse ) {
		let regUrl = hasReg
			? mainEventData.registration_link
			: mainEventData.course_link;
		let btnIcon = 'pencil-alt';
		let btnTitle = __( 'Register for this event', 'iarf-network' );
		if ( mainEventData.is_enrolled ) {
			btnIcon = 'graduation-cap';
			btnTitle = __( 'Go to Course', 'iarf-network' );
			regUrl = mainEventData.course_link || regUrl;
		}
		joinBtnHtml = `<a href="${ utils.escapeHtml(
			regUrl
		) }" target="_blank" rel="noopener" class="iarf-cal-zoom-btn" title="${ utils.escapeHtml(
			btnTitle
		) }"><span class="iarf-cal-icon iarf-cal-icon--${ btnIcon }" aria-hidden="true"></span></a>`;
	} else if (
		( mainEventData.online_link ||
			utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ) &&
		[ 'online', 'hybrid' ].includes( mainEventData.location_type )
	) {
		joinBtnHtml = `<button class="iarf-cal-zoom-btn" data-online-link="${ utils.escapeHtml( mainEventData.online_link || '' ) }" data-requires-sign-in="${ utils.isEnabledFlag( mainEventData.join_requires_sign_in ) ? 'true' : 'false' }" data-course-link="${ utils.escapeHtml(
			mainEventData.course_link || ''
		) }" data-login-not-required="${
			utils.isEnabledFlag( mainEventData.login_not_required )
				? 'true'
				: 'false'
		}" data-event-id="${ mainEventData.id }" title="${ utils.escapeHtml( __( 'Join online session', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--video" aria-hidden="true"></span></button>`;
	}

	let regTargetUrl = '';
	if ( hasReg ) {
		regTargetUrl = mainEventData.registration_link;
	} else if ( hasCourse ) {
		regTargetUrl = mainEventData.course_link;
	}
	const courseButtonHtml =
		mainEventData.category_name &&
		mainEventData.category_name.toLowerCase().includes( 'course' ) &&
		mainEventData.course_link &&
		regTargetUrl !== mainEventData.course_link
			? `<button class="iarf-cal-read-more iarf-cal-open-url" data-open-url="${ utils.escapeHtml(
					mainEventData.course_link
				) }" title="${ utils.escapeHtml( __( 'Course Page', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--graduation-cap" aria-hidden="true"></span></button>`
			: '';

	// Thumbnail generation
	let imageHtml = '';
	if ( ! isEmbeddedWorship && mainEventData.image_url ) {
		imageHtml = `<div class="iarf-cal-list-thumb iarf-cal-clickable-image" title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }">${ utils.renderEventImage( mainEventData, 'list', '' ) }</div>`;
	} else if ( ! isEmbeddedWorship ) {
		imageHtml = `<div class="iarf-cal-list-thumb no-image iarf-cal-clickable-image" title="${ utils.escapeHtml( __( 'Click to view details', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--image" aria-hidden="true"></span></div>`;
	}

	return `
        <div class="iarf-cal-list-item ${
			isHighlighted ? 'highlighted' : ''
		} ${ isArchived ? 'archived' : '' }" data-event-id="${ mainEventData.id }">
            <div class="iarf-cal-list-date-block"${ isEmbeddedWorship ? ` aria-label="${ utils.escapeHtml( startDate.date ) }"` : '' }>
                <span class="month">${ monthContent }</span>
                <span class="day">${ dayContent }</span>
                ${ isEmbeddedWorship ? `<span class="year">${ utils.escapeHtml( startDate.year ) }</span>` : '' }
            </div>

            ${ imageHtml }

            <div class="iarf-cal-list-details">
                <div class="iarf-cal-list-meta">
                    <span class="time"><span class="iarf-cal-icon iarf-cal-icon--clock" aria-hidden="true"></span> ${ timeString }</span>
                    ${ locationMeta }
                    ${ organiserMetaHtml }
					${ contributorMetaHtml }
                    ${
						! isEmbeddedWorship && mainEventData.category_name
							? `<span class="clickable" data-filter-type="category" data-filter-value="${
									mainEventData.category_id
								}" title="${ utils.escapeHtml( __( 'Click to filter by this category', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--tags" aria-hidden="true"></span> ${ utils.escapeHtml(
									mainEventData.category_name
								) }</span>`
							: ''
					}
                </div>
                <h3 ${ titleTagAttributes }>${ titleRenderContent }</h3>
                ${ sessionsDisplayHtml }
            </div>

            <div class="iarf-cal-list-actions">
                <div class="iarf-cal-list-icon-actions">
                    ${ joinBtnHtml }
                    ${ courseButtonHtml }
                    ${ viewDetailsButtonHtml }
                    ${
						notificationsAllowed( {
							embedded: state.embedded,
							preset: state.preset,
						} )
							? utils.renderReminderControl( `<button class="iarf-cal-notification-btn" data-event-id="${
									mainEventData.id
								}" title="${ utils.escapeHtml( __( 'Set notification', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span></button>`, '', '' )
							: ''
					}
                    <button class="iarf-cal-share-btn" data-event-id="${
						mainEventData.id
					}" title="${ utils.escapeHtml( __( 'Share or Export Event', 'iarf-network' ) ) }"><span class="iarf-cal-icon iarf-cal-icon--share" aria-hidden="true"></span></button>
                    ${ utils.renderSaveEventButton( mainEventData.id, '', false ) }
                    ${ adminActions }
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

	const isEmbeddedWorship = state.embedded && state.preset === 'worship';
	if (
		isEmbeddedWorship &&
		! state.events.length &&
		! state.worship.listHasMore
	) {
		contentEl.innerHTML = '';
		return;
	}
	let listHtml = '';
	if ( isEmbeddedWorship ) {
		const shownSentence = sprintf(
			/* translators: %d: number of services shown. */
			_n(
				'%d service shown',
				'%d services shown',
				state.events.length,
				'iarf-network'
			),
			state.events.length
		);
		const locatedSentence = state.worship.state.date
			? sprintf(
					/* translators: 1: result count sentence, 2: date the list starts from. */
					__( '%1$s from %2$s', 'iarf-network' ),
					shownSentence,
					utils.escapeHtml( state.worship.state.date )
				)
			: shownSentence;
		const summarySentence = sprintf(
			/* translators: %s: the list summary sentence that ends with a full stop. */
			__( '%s.', 'iarf-network' ),
			locatedSentence
		);
		const summary = state.worship.listHasMore
			? `${ summarySentence } ${ __(
					'More dates available.',
					'iarf-network'
				) }`
			: summarySentence;
		listHtml = `<p class="iarf-cal-worship-list-summary" role="status">${ summary }</p>`;
	}
	listHtml += '<div class="iarf-cal-list">';

	const customCardContent = document.getElementById(
		'iarf-cal-custom-card-content'
	)?.innerHTML;
	if ( customCardContent && customCardContent.trim() !== '' ) {
		listHtml += `<div class="iarf-cal-list-item iarf-cal-custom-card" style="display:block; text-align:center;">${ customCardContent }</div>`;
	}

	if ( state.events.length === 0 && ! isEmbeddedWorship ) {
		listHtml += `<p>${ utils.escapeHtml(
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
		if ( ! isEmbeddedWorship && highlightedEventIndex > 0 ) {
			const [ highlightedEvent ] = eventsToRender.splice(
				highlightedEventIndex,
				1
			);
			eventsToRender.unshift( highlightedEvent );
		}
		listHtml += eventsToRender
			.map( ( event ) => renderListItem( event ) )
			.join( '' );
	}

	if (
		state.filters.upcoming &&
		! state.atts.hide_menu &&
		! state.atts.show_past_events &&
		! state.embedded
	) {
		listHtml += `
            <div class="iarf-cal-load-past">
                <button class="iarf-cal-load-past-btn"><span class="iarf-cal-icon iarf-cal-icon--history" aria-hidden="true"></span> ${ __(
					'Load Past Events',
					'iarf-network'
				) }</button>
            </div>
        `;
	}

	listHtml += '</div>';
	if ( isEmbeddedWorship && state.worship.listHasMore ) {
		listHtml += `<div class="iarf-cal-worship-list-more"><button type="button" class="iarf-cal-load-more-worship-btn">${ __(
			'Load more services',
			'iarf-network'
		) }</button></div>`;
	}
	contentEl.innerHTML = listHtml;
}

export function append( pastEvents, isInitialLoad = false ) {
	const contentEl = state.container.querySelector( '.iarf-cal-content' );
	if ( ! contentEl ) {
		return;
	}

	const listContainer = contentEl.querySelector( '.iarf-cal-list' );
	if ( ! listContainer ) {
		return;
	}

	if ( isInitialLoad && pastEvents.length > 0 ) {
		const separatorHtml = `
            <div class="iarf-cal-past-events-separator" style="width: 100%; text-align: left; margin: 20px 0;">
                <h3 style="margin-bottom: 20px;">${ __( 'Past Events', 'iarf-network' ) }</h3>
            </div>
        `;
		listContainer.insertAdjacentHTML( 'beforeend', separatorHtml );
	}

	const existingLoadMore = listContainer.querySelector(
		'.iarf-cal-load-more-past'
	);
	if ( existingLoadMore ) {
		existingLoadMore.remove();
	}

	const pastEventsHtml = pastEvents
		.map( ( event ) => renderListItem( event ) )
		.join( '' );
	listContainer.insertAdjacentHTML( 'beforeend', pastEventsHtml );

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
		listContainer.insertAdjacentHTML( 'beforeend', loadMoreHtml );
	}
}
