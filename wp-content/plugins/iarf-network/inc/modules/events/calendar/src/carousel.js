import './scss/carousel.scss';
import state from './js/modules/state';
import * as api from './js/modules/api';
import * as ui from './js/modules/ui';
import * as utils from './js/modules/utils';
import { render as renderCarousel } from './js/modules/views/carousel';
import { __ } from './js/modules/i18n';
import { runJoin } from './js/modules/join';

function parseAtts( container ) {
	try {
		return JSON.parse( container.dataset.atts || '{}' );
	} catch {
		return {};
	}
}

function applyShortcodeFilters( atts ) {
	state.filters = {
		categories: [],
		organisers: [],
		search: '',
		upcoming: true,
	};
	state.preset =
		atts.preset === 'worship' || atts.preset === 'general'
			? atts.preset
			: '';
	state.embedded = Boolean( atts.embedded );

	if ( atts.category ) {
		state.filters.categories = [ atts.category ];
	}
	if ( atts.organiser ) {
		state.filters.organisers = [ atts.organiser ];
	}
	if ( atts.working_group ) {
		state.filters.working_group = atts.working_group;
	}
}

function openEventPage( trigger ) {
	const card = trigger.closest( '[data-event-url]' );
	const url = card?.dataset.eventUrl;
	if ( url ) {
		window.location.href = url;
	}
}

function closeNotificationDialog( dialog ) {
	if ( typeof dialog.close === 'function' ) {
		dialog.close();
	} else {
		dialog.removeAttribute( 'open' );
	}
}

function ensureNotificationDialog( container ) {
	let dialog = container.querySelector(
		'.iarf-cal-light-notification-dialog'
	);
	if ( dialog ) {
		return dialog;
	}

	dialog = document.createElement( 'dialog' );
	dialog.className = 'iarf-cal-light-notification-dialog';
	dialog.innerHTML = `
		<form class="iarf-cal-light-notification-form">
			<div class="iarf-cal-light-dialog-header">
				<div>
					<p class="iarf-cal-light-dialog-eyebrow">${ __(
						'Event notification',
						'iarf-network'
					) }</p>
					<h2>${ __( 'Notify me about this event', 'iarf-network' ) }</h2>
				</div>
				<button type="button" class="iarf-cal-light-dialog-close" aria-label="${ utils.escapeHtml(
					__( 'Close notification dialog', 'iarf-network' )
				) }">&times;</button>
			</div>
			<p class="iarf-cal-light-notification-title"></p>
			<label>${ __( 'Notify me', 'iarf-network' ) }
				<select name="remind_before">
					<option value="60">${ __( '1 hour before', 'iarf-network' ) }</option>
					<option value="1440" selected>${ __( '1 day before', 'iarf-network' ) }</option>
					<option value="10080">${ __( '1 week before', 'iarf-network' ) }</option>
				</select>
			</label>
			<div class="iarf-cal-light-dialog-actions">
				<button type="button" class="iarf-cal-light-dialog-cancel">${ __(
					'Cancel',
					'iarf-network'
				) }</button>
				<button type="submit" class="iarf-cal-light-dialog-submit"><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
					'Set notification',
					'iarf-network'
				) }</button>
			</div>
		</form>
	`;
	container.appendChild( dialog );

	const close = () => closeNotificationDialog( dialog );
	dialog
		.querySelector( '.iarf-cal-light-dialog-close' )
		.addEventListener( 'click', close );
	dialog
		.querySelector( '.iarf-cal-light-dialog-cancel' )
		.addEventListener( 'click', close );
	dialog.addEventListener( 'click', ( event ) => {
		if ( event.target === dialog ) {
			close();
		}
	} );
	dialog
		.querySelector( '.iarf-cal-light-notification-form' )
		.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			const form = event.currentTarget;
			const submit = form.querySelector(
				'.iarf-cal-light-dialog-submit'
			);
			submit.disabled = true;
			try {
				const data = await api.createNotification(
					Number( dialog.dataset.eventId ),
					{
						remind_before: form.elements.remind_before.value,
						user_timezone: state.detectedTimezone,
					}
				);
				ui.showToast(
					data.message ||
						__( 'Your event notification is set.', 'iarf-network' )
				);
				close();
			} catch ( error ) {
				ui.showToast(
					error.message ||
						__( 'The notification could not be set.', 'iarf-network' ),
					'error'
				);
			} finally {
				submit.disabled = false;
			}
		} );

	return dialog;
}

function openNotificationDialog( container, eventId ) {
	const calendarEvent = state.events.find( ( item ) =>
		utils.isSameId( item.id, eventId )
	);
	if ( ! calendarEvent ) {
		ui.showToast(
			__( 'Could not find event details.', 'iarf-network' ),
			'error'
		);
		return;
	}
	if ( ! calendarEvent.start_date ) {
		ui.showToast(
			__( 'Notifications require an event date.', 'iarf-network' ),
			'error'
		);
		return;
	}

	const dialog = ensureNotificationDialog( container );
	const form = dialog.querySelector( 'form' );
	form.reset();
	dialog.dataset.eventId = calendarEvent.id;
	dialog.querySelector( '.iarf-cal-light-notification-title' ).textContent =
		utils.decodeEntities( calendarEvent.title );
	if ( typeof dialog.showModal === 'function' ) {
		dialog.showModal();
	} else {
		dialog.setAttribute( 'open', '' );
	}
}

function bindLightweightActions( container ) {
	container.addEventListener( 'click', async ( event ) => {
		const notificationButton = event.target.closest(
			'.iarf-cal-notification-btn'
		);
		if ( notificationButton ) {
			event.preventDefault();
			event.stopPropagation();
			openNotificationDialog(
				container,
				notificationButton.dataset.eventId
			);
			return;
		}

		const saveButton = event.target.closest( '.iarf-cal-save-btn' );
		if ( saveButton ) {
			event.preventDefault();
			event.stopPropagation();
			if ( saveButton.disabled ) {
				return;
			}
			const eventId = Number( saveButton.dataset.eventId );
			saveButton.disabled = true;
			try {
				const result = await api.setEventSaved(
					eventId,
					utils.isSavedEvent( eventId )
				);
				utils.updateSavedEventState( eventId, Boolean( result.saved ) );
				ui.showToast(
					result.saved
						? __( 'Saved to My Calendar.', 'iarf-network' )
						: __( 'Removed from My Calendar.', 'iarf-network' )
				);
			} catch ( error ) {
				ui.showToast(
					error.message ||
						__(
							'The My Calendar preference could not be updated.',
							'iarf-network'
						),
					'error'
				);
			} finally {
				saveButton.disabled = false;
			}
			return;
		}

		const openUrl = event.target.closest( '[data-open-url]' );
		if ( openUrl ) {
			event.preventDefault();
			window.open( openUrl.dataset.openUrl, '_blank', 'noopener' );
			return;
		}

		const joinButton = event.target.closest( 'button.iarf-cal-zoom-btn' );
		if ( joinButton ) {
			event.preventDefault();
			runJoin( joinButton, {
				open: ( url ) => window.open( url, '_blank', 'noopener' ),
				signIn: () => {
					const loginUrl = utils.normalizeSafeUrl(
						window.iarf_cal_data?.login_url
					);
					if ( loginUrl ) {
						window.location.assign( loginUrl );
					}
				},
			} );
			return;
		}

		const eventTrigger = event.target.closest(
			'.iarf-cal-read-more, .iarf-cal-card-title, .iarf-cal-clickable-image'
		);
		if ( eventTrigger && ! event.target.closest( 'a[href]' ) ) {
			event.preventDefault();
			openEventPage( eventTrigger );
		}
	} );
}

function initCarouselEmbed() {
	const container = document.querySelector(
		'.iarf-cal-container[data-iarf-cal-embed="carousel"]'
	);
	if ( ! container ) {
		return;
	}

	const atts = parseAtts( container );
	state.container = container;
	state.atts = atts;
	state.currentView = atts.view || 'cards';
	state.currentMode = 'carousel';
	state.displayTimezone = 'browser_detected';
	state.designOptions = {
		...( state.designOptions || {} ),
		...window.iarf_cal_data?.design_options,
		carousel_light: true,
	};

	applyShortcodeFilters( atts );
	bindLightweightActions( container );
	renderCarousel();
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initCarouselEmbed );
} else {
	initCarouselEmbed();
}
