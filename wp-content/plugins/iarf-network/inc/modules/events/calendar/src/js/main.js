import state from './modules/state';
import * as api from './modules/api';
import * as ui from './modules/ui';
import * as utils from './modules/utils';
import {
	formatCoverDateRibbonParts,
	formatDateTimeInTimezone,
	formatTimezoneName,
} from './modules/timezone';
import * as listView from './modules/views/list';
import * as cardsView from './modules/views/cards';
import {
	fetchFullEvent,
	show as showEventDetails,
} from './modules/event-details';
import { fillAttendance } from './modules/attendance';
import { createWorshipListPager } from './modules/worship-list';
import { __, sprintf } from './modules/i18n';
import { runJoin } from './modules/join';
import { startVideo } from './modules/video-start';
import {
	buildEventQuery,
	dateToIsoDate,
	inclusiveEndDate,
	isoDateToDate,
	mergeWorshipState,
	paginateEvents,
	sanitizeWorshipFilters,
	worshipEmptyMessage,
} from './modules/worship-query';

const getOrganiserTypeLabel = ( organiserType ) => {
	const types = window.iarf_cal_data?.organiser_types || [];
	const match = types.find( ( type ) => type.slug === organiserType );
	if ( match?.name ) {
		return utils.decodeEntities( match.name );
	}

	return ( organiserType || 'other' )
		.replace( /[_-]/g, ' ' )
		.replace( /\b\w/g, ( char ) => char.toUpperCase() );
};

/**
 * Main application controller.
 */
const App = {
	coverDragState: null,
	initialized: false,
	initializing: false,
	eventsBound: false,
	mountedContainer: null,
	publicHandle: null,
	lastEmittedState: '',
	viewRenderId: 0,
	calendarViewModule: null,
	worshipListPager: null,

	/**
	 * Initialize the single native Calendar instance.
	 *
	 * Standalone pages keep the previous auto-init path. Embedded worship passes
	 * an explicit container and options, and runs only after its tab loads.
	 *
	 * @param {Element|null} container Native or wrapper container.
	 * @param {Object}       options   Embedded mount options.
	 * @return {Object|null} Public handle.
	 */
	async init( container = null, options = {} ) {
		if ( this.initialized ) {
			return this.publicHandle;
		}
		if ( this.initializing ) {
			return this.publicHandle;
		}
		this.initializing = true;

		if ( options.config ) {
			this.applyRuntimeConfig( options.config );
		}

		state.pastEventsPage = 1;
		state.isLoadingPastEvents = false;

		if ( ! container ) {
			const singleEventContainer = document.querySelector(
				'.iarf-cal-individual-event'
			);
			if ( singleEventContainer ) {
				this.initSingleEventPage( singleEventContainer );
				this.parseAtts();
				this.applyWorshipOptions( options );
				this.initTimezoneWidget();
				this.formatStaticEventDetails();
				this.checkAutoSubscribe();
				this.initialized = true;
				this.initializing = false;
				return null;
			}
		}

		const mainContainer =
			container ||
			document.querySelector(
				'.iarf-cal-container:not([data-iarf-cal-defer-init])'
			);
		if ( ! mainContainer ) {
			this.initializing = false;
			return null;
		}

		state.container = mainContainer;
		this.mountedContainer = mainContainer;
		mainContainer.removeAttribute( 'data-iarf-cal-defer-init' );

		this.parseAtts();
		this.applyWorshipOptions( options );
		if ( this.shouldLoadTaxonomies() ) {
			this.loadTaxonomies();
		}
		this.initTimezoneWidget();
		this.bindEvents();
		this.updateViewButtons();

		if ( state.currentMode === 'carousel' ) {
			this.renderView();
		} else {
			this.loadEvents();
		}

		this.checkAutoSubscribe();
		this.initialized = true;
		this.initializing = false;
		this.lastEmittedState = JSON.stringify( this.getWorshipState() );

		this.publicHandle = {
			container: mainContainer,
			setWorshipFilters: ( filters ) => this.setWorshipFilters( filters ),
			setWorshipState: ( patch ) => this.setWorshipState( patch ),
			getWorshipState: () => this.getWorshipState(),
			refresh: () => this.loadEvents(),
		};
		return this.publicHandle;
	},

	autoInit() {
		if ( this.initialized || this.initializing ) {
			return;
		}
		this.signInInsteadOfReminders();
		const singleEventContainer = document.querySelector(
			'.iarf-cal-individual-event'
		);
		if ( singleEventContainer ) {
			this.init();
			return;
		}
		if (
			document.querySelector(
				'.iarf-cal-container:not([data-iarf-cal-defer-init])'
			)
		) {
			this.init();
		}
	},

	/**
	 * Merge an embed payload's runtime config without staff/private fields.
	 *
	 * @param {Object} config Payload config.
	 */
	applyRuntimeConfig( config ) {
		if ( ! config || typeof config !== 'object' ) {
			return;
		}
		const allowed = [
			'rest_url',
			'rest_nonce',
			'is_logged_in',
			'login_url',
			'default_page_url',
			'timezones',
			'design_options',
			'event_page_size',
			'personal_calendar_url',
			'saved_event_url',
			'attendance_url',
			'personal_calendar_page_url',
			'saved_event_ids',
			'organiser_types',
			'locale',
			'i18n',
		];
		const next = {};
		allowed.forEach( ( key ) => {
			if ( Object.prototype.hasOwnProperty.call( config, key ) ) {
				next[ key ] = config[ key ];
			}
		} );
		// The locale catalogue is registered with wp.i18n below; it is not
		// runtime data for the app and must not reach window.iarf_cal_data.
		const localeData = next.i18n;
		delete next.i18n;
		window.iarf_cal_data = {
			...( window.iarf_cal_data || {} ),
			...next,
		};
		if ( Array.isArray( next.timezones ) ) {
			state.timezones = next.timezones;
		}
		if ( typeof next.locale === 'string' && next.locale ) {
			state.locale = next.locale;
		}
		if (
			localeData &&
			typeof localeData === 'object' &&
			typeof window.wp?.i18n?.setLocaleData === 'function'
		) {
			window.wp.i18n.setLocaleData( localeData, 'iarf-network' );
		}
		if ( next.design_options && typeof next.design_options === 'object' ) {
			state.designOptions = {
				...state.designOptions,
				...next.design_options,
			};
		}
	},

	/**
	 * Apply the public preset and embedded scope.
	 *
	 * @param {Object} options Mount options.
	 */
	applyWorshipOptions( options = {} ) {
		const attsPreset =
			state.atts.preset === 'worship' || state.atts.preset === 'general'
				? state.atts.preset
				: '';
		const optionPreset =
			options.preset === 'worship' || options.preset === 'general'
				? options.preset
				: '';

		state.preset = optionPreset || attsPreset;
		state.embedded = Boolean( options.embedded || state.atts.embedded );
		state.worship.preset = state.preset;
		state.worship.embedded = state.embedded;

		if ( options.filters ) {
			state.worship.filters = sanitizeWorshipFilters( options.filters );
		} else if ( options.config?.filters ) {
			state.worship.filters = sanitizeWorshipFilters(
				options.config.filters
			);
		}

		const hasState =
			options.state &&
			typeof options.state === 'object' &&
			Object.keys( options.state ).length > 0;
		const configState = options.config?.state;
		if ( hasState ) {
			state.worship.state = mergeWorshipState(
				state.worship.state,
				options.state,
				state.timezones
			);
			this.applyWorshipStateToView();
		} else if ( configState && typeof configState === 'object' ) {
			state.worship.state = mergeWorshipState(
				state.worship.state,
				configState,
				state.timezones
			);
			this.applyWorshipStateToView();
		} else if ( state.embedded ) {
			state.worship.state.mode =
				state.currentView === 'calendar' ? 'calendar' : 'list';
			state.worship.state.timezone =
				state.displayTimezone || 'browser_detected';
		}
	},

	applyWorshipStateToView() {
		state.currentView =
			state.worship.state.mode === 'calendar' ? 'calendar' : 'list';
		state.displayTimezone =
			state.worship.state.timezone || 'browser_detected';
		const date = isoDateToDate( state.worship.state.date );
		if ( date ) {
			state.currentMonth = date;
			state.currentMonthAnchor = `${ state.worship.state.date.slice( 0, 7 ) }-01`;
		}
	},

	updateViewButtons() {
		state.container
			?.querySelectorAll( '.iarf-cal-view-btn' )
			.forEach( ( btn ) => {
				const selected = btn.dataset.view === state.currentView;
				btn.classList.toggle( 'active', selected );
				btn.setAttribute( 'aria-pressed', String( selected ) );
			} );
	},

	shouldLoadTaxonomies() {
		return ! ( state.embedded && state.preset === 'worship' );
	},

	/**
	 * Current URL-compatible worship state.
	 *
	 * @return {Object} {date, mode, timezone}
	 */
	getWorshipState() {
		const date =
			state.currentView === 'list'
				? state.worship.state.date || ''
				: state.worship.state.date ||
					state.currentMonthAnchor ||
					dateToIsoDate( state.currentMonth ) ||
					'';
		return {
			date,
			mode: state.currentView === 'calendar' ? 'calendar' : 'list',
			timezone: state.displayTimezone || 'browser_detected',
		};
	},

	/**
	 * Replace the shared, unprefixed filter set. The structural preset is never
	 * accepted from the caller.
	 *
	 * @param {Object} filters Shared filters.
	 * @return {Object} Sanitized filters.
	 */
	setWorshipFilters( filters ) {
		const next = sanitizeWorshipFilters( filters );
		if (
			JSON.stringify( next ) === JSON.stringify( state.worship.filters )
		) {
			return state.worship.filters;
		}
		state.worship.filters = next;
		if ( this.initialized ) {
			this.loadEvents();
		}
		return state.worship.filters;
	},

	/**
	 * Apply date/mode/timezone from the shared URL.
	 *
	 * @param {Object} patch Partial worship state.
	 * @return {Object} Current worship state.
	 */
	setWorshipState( patch = {} ) {
		const next = mergeWorshipState(
			state.worship.state,
			patch,
			state.timezones
		);
		const previousMode = state.currentView;
		const previousDate = state.worship.state.date;
		const previousTimezone = state.displayTimezone;

		state.worship.state = next;
		const desiredView = next.mode === 'calendar' ? 'calendar' : 'list';

		if ( ! this.initialized ) {
			state.currentView = desiredView;
			state.displayTimezone = next.timezone;
			const date = isoDateToDate( next.date );
			if ( date ) {
				state.currentMonth = date;
				state.currentMonthAnchor = `${ next.date.slice( 0, 7 ) }-01`;
			}
			return this.getWorshipState();
		}

		const modeChanged = previousMode !== desiredView;
		const timezoneChanged = previousTimezone !== next.timezone;
		const dateChanged = previousDate !== next.date;

		state.currentView = desiredView;
		state.displayTimezone = next.timezone;
		if ( modeChanged || dateChanged ) {
			const date = isoDateToDate( next.date ) || new Date();
			state.currentMonth = date;
			state.currentMonthAnchor = next.date
				? `${ next.date.slice( 0, 7 ) }-01`
				: '';
		}
		if ( modeChanged ) {
			this.updateViewButtons();
		}
		if ( timezoneChanged ) {
			this.initTimezoneWidget();
		}

		if ( modeChanged || dateChanged ) {
			this.loadEvents();
		} else if ( timezoneChanged ) {
			// An explicit local-day boundary depends on the selected timezone.
			// The default upcoming list can reuse its already fetched UTC data.
			if ( desiredView === 'list' && next.date ) {
				this.loadEvents();
			} else {
				this.renderView();
			}
		}

		this.lastEmittedState = JSON.stringify( this.getWorshipState() );
		return this.getWorshipState();
	},

	/**
	 * Emit a user-driven native state change on the calendar container.
	 */
	emitWorshipState() {
		if ( ! state.container ) {
			return;
		}
		const detail = this.getWorshipState();
		const key = JSON.stringify( detail );
		if ( key === this.lastEmittedState ) {
			return;
		}
		this.lastEmittedState = key;
		state.container.dispatchEvent(
			new CustomEvent( 'iarf:calendar-state', {
				detail,
				bubbles: true,
			} )
		);
	},

	/**
	 * Open the worship list from one day, keeping filters and time zone. The
	 * Calendar toggle then returns to that day's month.
	 *
	 * @param {string} date Civil date, YYYY-MM-DD.
	 */
	openDayList( date ) {
		if (
			! ( state.embedded && state.preset === 'worship' ) ||
			! /^\d{4}-\d{2}-\d{2}$/.test( date || '' )
		) {
			return;
		}
		state.worship.state.date = date;
		state.currentMonth = isoDateToDate( date ) || state.currentMonth;
		state.currentMonthAnchor = `${ date.slice( 0, 7 ) }-01`;
		this.switchView( 'list' );
	},

	handleCalendarDatesSet( event ) {
		const date = event?.detail?.date;
		if ( ! /^\d{4}-\d{2}-\d{2}$/.test( date || '' ) ) {
			return;
		}
		state.worship.state.date = date;
		this.emitWorshipState();
	},

	/**
	 * Replace the reminder and subscribe buttons for a visitor who is not signed in.
	 * Both need an account, so one link to sign in takes the place of the two; it comes back to this page.
	 */
	signInInsteadOfReminders() {
		if ( ! window.iarf_cal_data || window.iarf_cal_data.is_logged_in ) {
			return;
		}
		const buttons = document.querySelectorAll(
			'#iarf-cal-reminders-btn-widget, #iarf-cal-subscribe-btn-widget'
		);
		buttons[ 0 ]?.insertAdjacentHTML(
			'beforebegin',
			utils.renderSignInForRemindersLink( buttons[ 0 ].className )
		);
		buttons.forEach( ( button ) => button.remove() );
	},

	checkAutoSubscribe() {
		// A guest cannot subscribe, so the automatic prompt would only lead to sign-in.
		if ( state.embedded || ! window.iarf_cal_data?.is_logged_in ) {
			return;
		}
		if (
			window.iarf_cal_data &&
			window.iarf_cal_data.auto_open_subscribe
		) {
			setTimeout( () => {
				this.updateSubscribeModalTimezoneInfo();
				ui.openModal( '#iarf-cal-subscribe-modal' );
			}, 500 );
		}
	},

	updateSubscribeModalTimezoneInfo() {
		const info = document.getElementById(
			'iarf-cal-detected-timezone-info'
		);
		if ( ! info ) {
			return;
		}

		if ( ! state.detectedTimezone ) {
			try {
				state.detectedTimezone =
					Intl.DateTimeFormat().resolvedOptions().timeZone;
			} catch {
				state.detectedTimezone = 'UTC';
			}
		}

		const friendlyName = state.detectedTimezone.replace( /_/g, ' ' );
		info.textContent = friendlyName;

		const select = document.getElementById( 'iarf-cal-subscribe-timezone' );
		if ( select ) {
			const detectedOption = select.querySelector(
				'option[value="browser_detected"]'
			);
			if ( detectedOption ) {
				detectedOption.textContent = sprintf(
					/* translators: %s: time zone name detected from the visitor's browser. */
					__( 'My Local Time (%s)', 'iarf-network' ),
					friendlyName
				);
			}
		}
	},

	getSubscribeLink( button ) {
		// The link never carries an address, so an old link that still has one loses it when it is copied.
		const url = new URL( window.location.href );
		url.searchParams.set( 'iarf_cal_subscribe', '1' );
		url.searchParams.delete( 'email' );

		navigator.clipboard.writeText( url.toString() ).then( () => {
			const originalHtml = button.innerHTML;
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--check" aria-hidden="true"></span> ${ __(
				'Copied!',
				'iarf-network'
			) }`;
			setTimeout( () => ( button.innerHTML = originalHtml ), 2000 );
		} );
	},

	async loadTaxonomies() {
		try {
			[ state.allCategories, state.allOrganisers ] = await Promise.all( [
				api.getCategories(),
				api.getOrganisers(),
			] );
		} catch ( error ) {
			console.error( 'Could not load taxonomies for filters.', error );
		}
	},

	initSingleEventPage( container ) {
		state.container = container;

		// Hydrate state with event data from DOM
		const detailsEl = container.querySelector( '.iarf-cal-event-details' );
		if ( detailsEl && detailsEl.dataset.eventJson ) {
			try {
				const eventData = JSON.parse( detailsEl.dataset.eventJson );
				state.events = [ eventData ];
			} catch ( e ) {
				console.error( 'Error parsing event JSON for single view', e );
			}
		}

		this.loadTaxonomies();
		this.initTimezoneWidget();
		this.bindEvents();
		this.formatStaticEventDetails();
		fillAttendance( container );
	},

	parseAtts() {
		try {
			state.atts = JSON.parse( state.container.dataset.atts || '{}' );
		} catch {
			state.atts = {};
		}

		state.currentView = state.atts.view || 'cards';
		state.currentMode = state.atts.mode || 'normal';

		if ( state.atts.category ) {
			state.filters.categories = [ state.atts.category ];
		}
		if ( state.atts.organiser ) {
			state.filters.organisers = [ state.atts.organiser ];
		}
		if ( state.atts.working_group ) {
			state.filters.working_group = state.atts.working_group;
		}
	},

	bindEvents() {
		if ( this.eventsBound ) {
			return;
		}
		this.eventsBound = true;
		document.body.addEventListener(
			'click',
			this.handleGlobalClick.bind( this )
		);
		document.body.addEventListener( 'mousedown', ( event ) => {
			this.pressTarget = event.target;
		} );
		document.body.addEventListener(
			'submit',
			this.handleGlobalSubmit.bind( this )
		);
		document.body.addEventListener(
			'input',
			this.handleGlobalInput.bind( this )
		);
		document.body.addEventListener(
			'pointerdown',
			this.handleCoverPointerDown.bind( this )
		);
		document.addEventListener(
			'pointermove',
			this.handleCoverPointerMove.bind( this )
		);
		document.addEventListener(
			'pointerup',
			this.handleCoverPointerEnd.bind( this )
		);
		document.addEventListener(
			'pointercancel',
			this.handleCoverPointerEnd.bind( this )
		);
		document.addEventListener( 'iarf-cal-events-updated', () =>
			this.loadEvents()
		);
		document.addEventListener(
			'iarf-cal-taxonomies-updated',
			this.handleTaxonomiesUpdated.bind( this )
		);
		document.addEventListener( 'iarf-cal-dates-set', ( event ) =>
			this.handleCalendarDatesSet( event )
		);
		document.addEventListener( 'iarf-cal-open-day-list', ( event ) =>
			this.openDayList( event?.detail?.date )
		);
	},

	handleGlobalSubmit( e ) {
		const form = e.target;
		if ( form.id === 'iarf-cal-search-form' ) {
			e.preventDefault();
			this.applySearch();
		}
		if ( form.id === 'iarf-cal-subscribe-form' ) {
			e.preventDefault();
			this.submitSubscription( form );
		}
		if ( form.id === 'iarf-cal-reminders-form' ) {
			e.preventDefault();
			this.submitReminderSubscription( form );
		}
		if ( form.id === 'iarf-cal-notification-form' ) {
			e.preventDefault();
			this.submitNotification( form );
		}
	},

	handleGlobalInput: utils.debounce( function ( e ) {
		const target = e.target;
		if ( target.id === 'iarf-cal-timezone-search' ) {
			const searchTerm = target.value.toLowerCase();
			const options = document.querySelectorAll(
				'#iarf-cal-timezone-modal .iarf-cal-timezone-option'
			);

			options.forEach( ( option ) => {
				const text = option.textContent.toLowerCase();
				option.style.display = text.includes( searchTerm )
					? 'block'
					: 'none';
			} );
		}
	}, 250 ),

	handleGlobalClick( e ) {
		const target = e.target;
		const self = this;

		// Modal openers
		const modalTriggers = {
			'#iarf-cal-add-event': () => this.openEventForm(),
			'#iarf-cal-manage-taxonomies': () => this.openTaxonomyModal(),
			'button.iarf-cal-edit-btn': ( el ) =>
				this.openEventForm(
					el.closest( '[data-event-id]' ).dataset.eventId
				),
			'#iarf-cal-search-btn': () =>
				ui.openModal( '#iarf-cal-search-modal' ),
			'#iarf-cal-organiser-filter-btn': () =>
				this.openFilterModal( 'organisers' ),
			'#iarf-cal-category-filter-btn': () =>
				this.openFilterModal( 'categories' ),
			'#iarf-cal-subscribe-btn-widget': () => {
				this.updateSubscribeModalTimezoneInfo();
				ui.openModal( '#iarf-cal-subscribe-modal' );
			},
			'#iarf-cal-reminders-btn-widget': () =>
				ui.openModal( '#iarf-cal-reminders-modal' ),
			'.iarf-cal-open-tz-modal': () =>
				ui.openModal( '#iarf-cal-timezone-modal' ),
			'.iarf-cal-notification-btn': ( el ) =>
				self.openNotificationModal(
					el.closest( '[data-event-id]' ).dataset.eventId
				),
			'.iarf-cal-share-btn': ( el ) =>
				self.openShareModal(
					el.closest( '[data-event-id]' ).dataset.eventId
				),
		};

		for ( const selector in modalTriggers ) {
			const el = target.closest( selector );
			if ( el ) {
				e.preventDefault();
				modalTriggers[ selector ]( el );
				return;
			}
		}

		// Other actions
		const collapsibleHeader = target.closest(
			'.iarf-cal-collapsible-header'
		);
		const removeFilterBtn = target.closest( '.iarf-cal-remove-filter' );
		const selectAllBtn = target.closest( '.iarf-cal-select-all' );
		const deselectAllBtn = target.closest( '.iarf-cal-deselect-all' );
		const timezoneInfoClose = target.closest(
			'.iarf-cal-timezone-info-close'
		);
		const timezoneOption = target.closest(
			'#iarf-cal-timezone-modal .iarf-cal-timezone-option'
		);
		const heroImage = target.closest( '.iarf-cal-detail-hero-image' );
		const coverRepositionBtn = target.closest(
			'.iarf-cal-cover-reposition-btn'
		);
		const coverPositionSave = target.closest(
			'.iarf-cal-cover-position-save'
		);
		const coverPositionCancel = target.closest(
			'.iarf-cal-cover-position-cancel'
		);
		const inlineFilter = target.closest(
			'.clickable[data-filter-type][data-filter-value]'
		);
		const openUrlBtn = target.closest( '[data-open-url]' );
		const directLink = target.closest( 'a[href]' );
		const saveEventButton = target.closest( '.iarf-cal-save-btn' );

		if ( saveEventButton ) {
			e.preventDefault();
			e.stopPropagation();
			this.toggleSavedEvent( saveEventButton );
		} else if ( timezoneInfoClose ) {
			timezoneInfoClose.closest(
				'.iarf-cal-timezone-info'
			).style.display = 'none';
			sessionStorage.setItem( 'iarf-cal-tz-info-closed', 'true' );
		} else if ( timezoneOption ) {
			this.setDisplayTimezone( timezoneOption.dataset.timezone );
			ui.closeModal( '#iarf-cal-timezone-modal' );
		} else if ( target.closest( '#iarf-cal-get-subscribe-link-btn' ) ) {
			this.getSubscribeLink(
				target.closest( '#iarf-cal-get-subscribe-link-btn' )
			);
		} else if ( target.closest( '.iarf-cal-retry-btn' ) ) {
			e.preventDefault();
			const retry = target.closest( '.iarf-cal-retry-btn' ).dataset.retry;
			if ( retry === 'more' ) {
				this.loadMoreWorshipEvents();
			} else {
				this.loadEvents();
			}
		} else if ( target.closest( '.iarf-cal-load-more-worship-btn' ) ) {
			e.preventDefault();
			this.loadMoreWorshipEvents();
		} else if ( target.closest( '.iarf-cal-view-btn' ) ) {
			this.switchView(
				target.closest( '.iarf-cal-view-btn' ).dataset.view
			);
		} else if ( target.closest( '.iarf-cal-tz-switch-link' ) ) {
			this.setDisplayTimezone(
				target.closest( '.iarf-cal-tz-switch-link' ).dataset.tzSwitchTo
			);
		} else if ( target.closest( '.iarf-cal-tz-utc' ) ) {
			this.setDisplayTimezone( 'UTC' );
		} else if (
			target.closest( '.iarf-cal-modal-close' ) ||
			target.closest( '.iarf-cal-cancel-btn' )
		) {
			ui.dismissModal( target.closest( '.iarf-cal-modal' ) );
		} else if (
			target.matches( '.iarf-cal-modal' ) &&
			this.pressTarget === target &&
			! target.querySelector( 'form' )
		) {
			// A click on the backdrop closes a window without a form. A form stays open, so that a
			// click beside it cannot lose what was typed. The press must start on the backdrop too,
			// so that a text selection ending outside the window does not close it.
			ui.dismissModal( target );
		} else if ( inlineFilter ) {
			this.applyInlineFilter( inlineFilter );
		} else if ( coverRepositionBtn ) {
			e.preventDefault();
			this.startCoverReposition( coverRepositionBtn );
		} else if ( coverPositionSave ) {
			e.preventDefault();
			this.saveCoverPosition( coverPositionSave );
		} else if ( coverPositionCancel ) {
			e.preventDefault();
			this.cancelCoverReposition( coverPositionCancel );
		} else if ( openUrlBtn ) {
			e.preventDefault();
			this.openExternalUrl( openUrlBtn.dataset.openUrl );
		} else if (
			target.closest( '.iarf-cal-zoom-btn' ) &&
			target.closest( '.iarf-cal-zoom-btn' ).tagName === 'BUTTON'
		) {
			this.handleZoomClick( target.closest( '.iarf-cal-zoom-btn' ) );
		} else if (
			! directLink &&
			target.closest(
				'.iarf-cal-read-more, .iarf-cal-event-title, .iarf-cal-card-title, .iarf-cal-list-title-button, .iarf-cal-clickable-image'
			)
		) {
			this.handleEventClick( e );
		} else if ( target.closest( '.iarf-cal-load-past-btn' ) ) {
			this.loadPastEvents();
		} else if ( target.closest( '.iarf-cal-load-more-past-btn' ) ) {
			this.loadMorePastEvents();
		} else if ( target.closest( '#iarf-cal-apply-search' ) ) {
			e.preventDefault();
			this.applySearch();
		} else if ( target.closest( '#iarf-cal-apply-organiser-filter' ) ) {
			this.applyFilter( 'organisers', '#iarf-cal-organiser-checkboxes' );
		} else if ( target.closest( '#iarf-cal-apply-category-filter' ) ) {
			this.applyFilter( 'categories', '#iarf-cal-category-checkboxes' );
		} else if ( target.closest( '#iarf-cal-clear-filters' ) ) {
			this.clearAllFilters();
		} else if ( target.closest( '.iarf-cal-delete-btn' ) ) {
			this.deleteEvent(
				target.closest( '[data-event-id]' ).dataset.eventId
			);
		} else if ( collapsibleHeader ) {
			this.toggleCollapsible( collapsibleHeader );
		} else if ( removeFilterBtn ) {
			this.removeFilter(
				removeFilterBtn.dataset.filterType,
				removeFilterBtn.dataset.filterValue
			);
		} else if ( selectAllBtn ) {
			e.preventDefault();
			document
				.querySelectorAll(
					selectAllBtn.dataset.target + ' input[type="checkbox"]'
				)
				.forEach( ( cb ) => ( cb.checked = true ) );
		} else if ( deselectAllBtn ) {
			e.preventDefault();
			document
				.querySelectorAll(
					deselectAllBtn.dataset.target + ' input[type="checkbox"]'
				)
				.forEach( ( cb ) => ( cb.checked = false ) );
		} else if ( target.closest( '#iarf-cal-copy-share-url' ) ) {
			this.copyShareUrl( target.closest( '#iarf-cal-copy-share-url' ) );
		} else if ( heroImage ) {
			e.preventDefault();
			if (
				heroImage.closest(
					'.iarf-cal-detail-hero-wrapper.is-repositioning'
				)
			) {
				return;
			}
			if ( heroImage.tagName === 'IMG' ) {
				ui.openLightbox( heroImage.src, heroImage.alt );
			} else {
				const imgEl = heroImage.querySelector( 'img' );
				if ( imgEl ) {
					ui.openLightbox( imgEl.src, imgEl.alt );
				} else if ( heroImage.classList.contains( 'no-image' ) ) {
					// If it's a no-image placeholder, check for background image (unlikely but safe)
					const style = window.getComputedStyle( heroImage );
					const bg = style.backgroundImage;
					if ( bg && bg !== 'none' ) {
						const src = bg.replace(
							/url\(['"]?(.*?)['"]?\)/i,
							'$1'
						);
						ui.openLightbox(
							src,
							__( 'Event Image', 'iarf-network' )
						);
					}
				}
			}
		}
	},

	async toggleSavedEvent( button ) {
		if ( button.disabled ) {
			return;
		}
		const eventId = Number(
			button.dataset.eventId ||
				button.closest( '[data-event-id]' )?.dataset.eventId
		);
		if ( ! eventId ) {
			return;
		}
		const currentlySaved = utils.isSavedEvent( eventId );
		button.disabled = true;
		try {
			const result = await api.setEventSaved( eventId, currentlySaved );
			const saved = Boolean( result.saved );
			utils.updateSavedEventState( eventId, saved );
			ui.showToast(
				saved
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
			button.disabled = false;
		}
	},

	getCoverRepositionContext( element ) {
		const eventEl = element.closest( '[data-event-id]' );
		const wrapper = element.closest( '.iarf-cal-detail-hero-wrapper' );
		const image = wrapper?.querySelector( '.iarf-cal-detail-hero-image' );
		const repositionButton = wrapper?.querySelector(
			'.iarf-cal-cover-reposition-btn'
		);
		const actions = wrapper?.querySelector(
			'.iarf-cal-cover-position-actions'
		);

		return { eventEl, wrapper, image, repositionButton, actions };
	},

	startCoverReposition( button ) {
		const context = this.getCoverRepositionContext( button );
		if (
			! context.wrapper ||
			! context.image ||
			context.image.tagName !== 'IMG'
		) {
			return;
		}

		const initialPosition = utils.normalizeImagePosition(
			context.wrapper.dataset.imagePosition ||
				context.image.style.objectPosition
		);
		const initialY = utils.getImagePositionY( initialPosition );
		context.wrapper.dataset.initialImagePosition = initialPosition;
		context.wrapper.dataset.imagePosition = initialPosition;
		context.wrapper.dataset.imagePositionY = String( initialY );
		context.wrapper.classList.add( 'is-repositioning' );
		context.image.style.cursor = 'grab';

		if ( context.repositionButton ) {
			context.repositionButton.hidden = true;
		}
		if ( context.actions ) {
			context.actions.hidden = false;
		}
	},

	cancelCoverReposition( button ) {
		const context = this.getCoverRepositionContext( button );
		if ( ! context.wrapper || ! context.image ) {
			return;
		}

		const initialPosition = utils.normalizeImagePosition(
			context.wrapper.dataset.initialImagePosition ||
				context.wrapper.dataset.imagePosition
		);
		context.image.style.objectPosition = initialPosition;
		context.wrapper.dataset.imagePosition = initialPosition;
		context.wrapper.dataset.imagePositionY = String(
			utils.getImagePositionY( initialPosition )
		);
		this.stopCoverReposition( context );
	},

	stopCoverReposition( context ) {
		context.wrapper?.classList.remove( 'is-repositioning' );
		if ( context.image ) {
			context.image.style.cursor = '';
		}
		if ( context.repositionButton ) {
			context.repositionButton.hidden = false;
		}
		if ( context.actions ) {
			context.actions.hidden = true;
		}
		this.coverDragState = null;
	},

	handleCoverPointerDown( event ) {
		const image = event.target.closest( '.iarf-cal-detail-hero-image' );
		const wrapper = image?.closest(
			'.iarf-cal-detail-hero-wrapper.is-repositioning'
		);

		if ( ! wrapper || image.tagName !== 'IMG' ) {
			return;
		}

		event.preventDefault();
		this.coverDragState = {
			wrapper,
			image,
			startY: event.clientY,
			currentY: utils.getImagePositionY(
				wrapper.dataset.imagePosition || image.style.objectPosition
			),
		};
		image.style.cursor = 'grabbing';
		if ( image.setPointerCapture ) {
			image.setPointerCapture( event.pointerId );
		}
	},

	handleCoverPointerMove( event ) {
		if ( ! this.coverDragState ) {
			return;
		}

		event.preventDefault();
		const dragState = this.coverDragState;
		const deltaY = dragState.startY - event.clientY;
		const nextY = Math.max(
			0,
			Math.min( 100, dragState.currentY + deltaY * 0.2 )
		);
		const imagePosition = `50% ${ Math.round( nextY ) }%`;

		dragState.image.style.objectPosition = imagePosition;
		dragState.wrapper.dataset.imagePosition = imagePosition;
		dragState.wrapper.dataset.imagePositionY = String(
			Math.round( nextY )
		);
		dragState.currentY = nextY;
		dragState.startY = event.clientY;
	},

	handleCoverPointerEnd() {
		if ( ! this.coverDragState ) {
			return;
		}

		this.coverDragState.image.style.cursor = 'grab';
		this.coverDragState = null;
	},

	async saveCoverPosition( button ) {
		const context = this.getCoverRepositionContext( button );
		const eventId = context.eventEl?.dataset.eventId;
		const imagePosition = utils.normalizeImagePosition(
			context.wrapper?.dataset.imagePosition
		);

		if ( ! eventId || ! context.wrapper || ! imagePosition ) {
			return;
		}

		const actionButtons = context.actions?.querySelectorAll( 'button' );
		actionButtons?.forEach( ( actionButton ) => {
			actionButton.disabled = true;
		} );
		const originalText = button.textContent;
		button.textContent = __( 'Saving...', 'iarf-network' );

		try {
			await api.updateEvent( eventId, { image_position: imagePosition } );

			if ( context.image ) {
				context.image.style.objectPosition = imagePosition;
			}
			if ( context.wrapper ) {
				context.wrapper.dataset.imagePosition = imagePosition;
				context.wrapper.dataset.initialImagePosition = imagePosition;
				context.wrapper.dataset.imagePositionY = String(
					utils.getImagePositionY( imagePosition )
				);
			}

			const cachedEvent = state.events.find( ( eventItem ) =>
				utils.isSameId( eventItem.id, eventId )
			);
			if ( cachedEvent ) {
				cachedEvent.image_position = imagePosition;
			}

			ui.showToast(
				__( 'Cover image position saved.', 'iarf-network' ),
				'success'
			);
			this.stopCoverReposition( context );
		} catch ( error ) {
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__(
						'Could not save cover image position: %s',
						'iarf-network'
					),
					error.message
				),
				'error'
			);
		} finally {
			actionButtons?.forEach( ( actionButton ) => {
				actionButton.disabled = false;
			} );
			button.textContent = originalText;
		}
	},

	openExternalUrl( url ) {
		const safeUrl = utils.normalizeSafeUrl( url );
		if ( ! safeUrl ) {
			return;
		}
		const openedWindow = window.open( safeUrl, '_blank', 'noopener' );
		if ( openedWindow ) {
			openedWindow.opener = null;
		}
	},

	handleEventClick( e ) {
		const eventTrigger = e.target.closest( '[data-event-id]' );
		if ( eventTrigger ) {
			e.preventDefault();
			const eventId = eventTrigger.dataset.eventId;
			const event = state.events.find( ( ev ) =>
				utils.isSameId( ev.id, eventId )
			);
			const isEmbeddedWorship =
				state.embedded && state.preset === 'worship';
			if (
				window.innerWidth <= 768 &&
				event?.event_url &&
				! isEmbeddedWorship
			) {
				window.location.href = event.event_url;
			} else {
				showEventDetails( eventId );
			}
		}
	},
	loadPastEvents() {
		state.filters.upcoming = false;
		this.loadEvents();
	},

	applySearch() {
		if ( state.embedded && state.preset === 'worship' ) {
			return;
		}
		const searchInput = document.querySelector( '#iarf-cal-search-input' );
		const includePastInput = document.querySelector(
			'#iarf-cal-search-include-past'
		);

		state.filters.search = searchInput ? searchInput.value.trim() : '';
		// null leaves the flag out of the request, so the server returns past and upcoming events.
		state.filters.upcoming =
			includePastInput && includePastInput.checked ? null : true;
		this.loadEvents();
		ui.closeModal( '#iarf-cal-search-modal' );
	},

	applyFilter( filterType, checkboxContainerSelector ) {
		if ( state.embedded && state.preset === 'worship' ) {
			return;
		}
		const checkboxes = document.querySelectorAll(
			`${ checkboxContainerSelector } input:checked`
		);
		state.filters[ filterType ] = Array.from( checkboxes ).map(
			( cb ) => cb.value
		);
		this.loadEvents();
		const checkboxContainer = document.querySelector(
			checkboxContainerSelector
		);
		if ( checkboxContainer ) {
			ui.closeModal( checkboxContainer.closest( '.iarf-cal-modal' ) );
		}
	},

	openFilterModal( filterType ) {
		const modalSelector =
			filterType === 'organisers'
				? '#iarf-cal-organiser-filter-modal'
				: '#iarf-cal-category-filter-modal';
		this.syncFilterCheckboxes();
		ui.openModal( modalSelector );
	},

	syncFilterCheckboxes() {
		this.syncFilterCheckboxGroup(
			'#iarf-cal-organiser-checkboxes',
			state.filters.organisers
		);
		this.syncFilterCheckboxGroup(
			'#iarf-cal-category-checkboxes',
			state.filters.categories
		);
	},

	syncFilterCheckboxGroup( selector, values ) {
		const activeValues = new Set( ( values || [] ).map( String ) );
		document
			.querySelectorAll( `${ selector } input[type="checkbox"]` )
			.forEach( ( cb ) => {
				cb.checked = activeValues.has( String( cb.value ) );
			} );
	},

	renderFilterCheckboxes() {
		const categoryContainer = document.querySelector(
			'#iarf-cal-category-checkboxes'
		);
		if ( categoryContainer ) {
			categoryContainer.innerHTML = state.allCategories
				.map(
					( category ) => `
                <label class="iarf-cal-checkbox-item">
                    <input type="checkbox" name="categories[]" value="${ utils.escapeHtml(
						category.id
					) }">
                    <span>${ utils.escapeHtml( category.category_name ) }</span>
                </label>
            `
				)
				.join( '' );
		}

		const organiserContainer = document.querySelector(
			'#iarf-cal-organiser-checkboxes'
		);
		if ( organiserContainer ) {
			let currentType = '';
			let html = '';

			state.allOrganisers.forEach( ( organiser ) => {
				const organiserType = organiser.organiser_type || 'other';
				if ( organiserType !== currentType ) {
					if ( currentType !== '' ) {
						html += '</div>';
					}
					const typeLabel = getOrganiserTypeLabel( organiserType );
					html += `<div class="iarf-cal-checkbox-section"><h4>${ utils.escapeHtml(
						typeLabel
					) }</h4>`;
					currentType = organiserType;
				}

				html += `
                    <label class="iarf-cal-checkbox-item">
                        <input type="checkbox" name="organisers[]" value="${ utils.escapeHtml(
							organiser.organiser_name
						) }">
                        <span>${ utils.escapeHtml(
							organiser.organiser_name
						) }</span>
                    </label>
                `;
			} );

			if ( currentType !== '' ) {
				html += '</div>';
			}
			organiserContainer.innerHTML = html;
		}

		this.syncFilterCheckboxes();
	},

	applyInlineFilter( filterEl ) {
		if ( state.embedded && state.preset === 'worship' ) {
			return;
		}
		const filterMap = {
			category: 'categories',
			organiser: 'organisers',
		};
		const filterType = filterMap[ filterEl.dataset.filterType ];
		const value = filterEl.dataset.filterValue;
		if ( ! filterType || ! value ) {
			return;
		}

		if (
			! state.filters[ filterType ].some(
				( item ) => String( item ) === String( value )
			)
		) {
			state.filters[ filterType ] = [
				...state.filters[ filterType ],
				value,
			];
		}

		this.syncFilterCheckboxes();
		this.loadEvents();
	},

	clearAllFilters() {
		state.filters.categories = [];
		state.filters.organisers = [];
		state.filters.search = '';
		state.filters.upcoming = true;
		document
			.querySelectorAll(
				'#iarf-cal-organiser-checkboxes input, #iarf-cal-category-checkboxes input'
			)
			.forEach( ( cb ) => ( cb.checked = false ) );
		this.loadEvents();
	},

	removeFilter( type, value ) {
		if ( type === 'search' ) {
			state.filters.search = '';
			state.filters.upcoming = true; // Reset to default when search is cleared
			const searchInput = document.getElementById(
				'iarf-cal-search-input'
			);
			if ( searchInput ) {
				searchInput.value = '';
			}
		} else if ( type === 'categories' || type === 'organisers' ) {
			state.filters[ type ] = state.filters[ type ].filter(
				( item ) => ! utils.isSameId( item, value )
			);
			// Uncheck corresponding checkbox
			const checkbox = document.querySelector(
				`input[value="${ value }"]`
			);
			if ( checkbox ) {
				checkbox.checked = false;
			}
		}
		this.loadEvents();
	},

	/**
	 * The cached event for a modal. A lean worship-grid item lacks the share
	 * and calendar links, so it is fetched in full first: the grid can turn a
	 * fetched event lean again when it re-renders (a time-zone change from the
	 * open details modal does).
	 *
	 * @param {string|number} eventId Event ID.
	 * @return {Promise<Object|undefined|false>} The event, undefined when it is
	 * not cached, false when the fetch failed (the toast is already shown).
	 */
	async eventForModal( eventId ) {
		const event = state.events.find( ( e ) =>
			utils.isSameId( e.id, eventId )
		);
		if ( ! event?._iarfCalGridLean ) {
			return event;
		}
		try {
			return await fetchFullEvent( eventId );
		} catch ( error ) {
			console.error( 'Error fetching event details:', error );
			ui.showToast(
				__( 'Could not load event details.', 'iarf-network' ),
				'error'
			);
			return false;
		}
	},

	async openNotificationModal( eventId ) {
		const event = await this.eventForModal( eventId );
		if ( false === event ) {
			return;
		}
		if ( ! event ) {
			return ui.showToast(
				__( 'Could not find event details.', 'iarf-network' ),
				'error'
			);
		}
		if ( ! event.start_date ) {
			return ui.showToast(
				__( 'Notifications require an event date.', 'iarf-network' ),
				'error'
			);
		}

		const modal = document.querySelector( '#iarf-cal-notification-modal' );
		modal.querySelector( '#iarf-cal-notification-event-id' ).value =
			event.id;
		modal.querySelector(
			'#iarf-cal-notification-event-title'
		).textContent = utils.decodeEntities( event.title );

		ui.openModal( modal );
	},

	async openTaxonomyModal() {
		try {
			const { init } = await import(
				/* webpackChunkName: "taxonomy" */ './modules/taxonomy'
			);
			init(); // init will only run once.
			ui.openModal( '#iarf-cal-taxonomy-modal' );
			// The taxonomy module's switchTab function handles loading, trigger a click.
			document
				.querySelector( '.iarf-cal-tab[data-tab="categories"]' )
				.click();
		} catch ( error ) {
			console.error( 'Error loading taxonomy module', error );
			ui.showToast(
				__( 'Could not load the management module.', 'iarf-network' ),
				'error'
			);
		}
	},

	async openShareModal( eventId ) {
		const event = await this.eventForModal( eventId );
		if ( ! event ) {
			return;
		}

		const modal = document.querySelector( '#iarf-cal-share-modal' );
		const url = event.event_url;
		const title = utils.decodeEntities( event.title );

		modal.querySelector( '#iarf-cal-share-url' ).value = url;
		modal.querySelector( '.iarf-cal-modal-title' ).textContent = sprintf(
			/* translators: %s: title of the event being shared. */
			__( 'Share: %s', 'iarf-network' ),
			title
		);
		const googleCalendarLink = modal.querySelector(
			'#iarf-cal-share-gcal'
		);
		const icsLink = modal.querySelector( '#iarf-cal-share-ics' );
		googleCalendarLink.href = event.google_calendar_url || '#';
		googleCalendarLink.style.display = event.google_calendar_url
			? ''
			: 'none';
		icsLink.href = event.ics_url || '#';
		icsLink.style.display = event.ics_url ? '' : 'none';
		modal.querySelector( '#iarf-cal-share-email' ).href =
			`mailto:?subject=${ encodeURIComponent(
				title
			) }&body=${ encodeURIComponent(
				sprintf(
					/* translators: %s: URL of the event being shared. */
					__( 'Check out this event: %s', 'iarf-network' ),
					url
				)
			) }`;
		modal.querySelector( '#iarf-cal-share-facebook' ).href =
			`https://www.facebook.com/sharer/sharer.php?u=${ encodeURIComponent( url ) }`;
		modal.querySelector( '#iarf-cal-share-twitter' ).href =
			`https://twitter.com/intent/tweet?url=${ encodeURIComponent(
				url
			) }&text=${ encodeURIComponent( title ) }`;
		modal.querySelector( '#iarf-cal-share-linkedin' ).href =
			`https://www.linkedin.com/shareArticle?mini=true&url=${ encodeURIComponent(
				url
			) }&title=${ encodeURIComponent( title ) }`;

		ui.openModal( modal );
	},

	copyShareUrl( button ) {
		const urlInput = document.querySelector( '#iarf-cal-share-url' );
		navigator.clipboard.writeText( urlInput.value ).then( () => {
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--check" aria-hidden="true"></span> ${ __(
				'Copied!',
				'iarf-network'
			) }`;
			setTimeout(
				() =>
					( button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--copy" aria-hidden="true"></span> ${ __(
						'Copy',
						'iarf-network'
					) }` ),
				2000
			);
		} );
	},

	async handleTaxonomiesUpdated() {
		await this.loadTaxonomies();
		this.renderFilterCheckboxes();
		try {
			const { updateTaxonomyDropdowns } = await import(
				/* webpackChunkName: "event-form" */ './modules/event-form'
			);
			updateTaxonomyDropdowns();
		} catch ( error ) {
			console.error( 'Could not refresh event form taxonomies.', error );
		}
	},

	requireNotificationLogin() {
		if ( window.iarf_cal_data.is_logged_in ) {
			return false;
		}
		ui.showToast(
			__(
				'Please sign in to manage calendar notifications.',
				'iarf-network'
			),
			'error'
		);
		const loginUrl = utils.normalizeSafeUrl(
			window.iarf_cal_data.login_url
		);
		if ( loginUrl ) {
			window.setTimeout( () => window.location.assign( loginUrl ), 700 );
		}
		return true;
	},

	async submitSubscription( form ) {
		if ( this.requireNotificationLogin() ) {
			return;
		}

		const button = form.querySelector( '#iarf-cal-submit-subscription' );
		const body = {
			categories: Array.from(
				form.querySelectorAll(
					'[name="subscribe_categories[]"]:checked'
				)
			).map( ( el ) => el.value ),
			organisers: Array.from(
				form.querySelectorAll(
					'[name="subscribe_organisers[]"]:checked'
				)
			).map( ( el ) => el.value ),
			timezone: form.querySelector( '#iarf-cal-subscribe-timezone' )
				.value,
		};

		if ( body.categories.length === 0 && body.organisers.length === 0 ) {
			return ui.showToast(
				__(
					'Please select at least one category or organiser.',
					'iarf-network'
				),
				'error'
			);
		}
		button.disabled = true;
		button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __(
			'Subscribing...',
			'iarf-network'
		) }`;

		try {
			const data = await api.createSubscription( body );
			ui.showToast( data.message, 'success' );
			ui.closeModal( form.closest( '.iarf-cal-modal' ) );
		} catch ( error ) {
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__( 'Error: %s', 'iarf-network' ),
					error.message
				),
				'error'
			);
		} finally {
			button.disabled = false;
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--envelope" aria-hidden="true"></span> ${ __(
				'Subscribe',
				'iarf-network'
			) }`;
		}
	},

	async submitReminderSubscription( form ) {
		if ( this.requireNotificationLogin() ) {
			return;
		}

		const button = form.querySelector( '#iarf-cal-submit-reminders' );
		const body = {
			categories: Array.from(
				form.querySelectorAll(
					'[name="reminders_categories[]"]:checked'
				)
			).map( ( el ) => el.value ),
			organisers: Array.from(
				form.querySelectorAll(
					'[name="reminders_organisers[]"]:checked'
				)
			).map( ( el ) => el.value ),
			remind_before: form.querySelector( '#iarf-cal-reminders-before' )
				.value,
		};

		if ( body.categories.length === 0 && body.organisers.length === 0 ) {
			return ui.showToast(
				__(
					'Please select at least one category or organiser.',
					'iarf-network'
				),
				'error'
			);
		}
		button.disabled = true;
		button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __(
			'Saving...',
			'iarf-network'
		) }`;

		try {
			const data = await api.createReminderSubscription( body );
			ui.showToast( data.message, 'success' );
			ui.closeModal( form.closest( '.iarf-cal-modal' ) );
		} catch ( error ) {
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__( 'Error: %s', 'iarf-network' ),
					error.message
				),
				'error'
			);
		} finally {
			button.disabled = false;
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
				'Set Reminders',
				'iarf-network'
			) }`;
		}
	},

	async submitNotification( form ) {
		if ( this.requireNotificationLogin() ) {
			return;
		}

		const button = form.querySelector( '#iarf-cal-submit-notification' );
		const eventId = form.querySelector(
			'#iarf-cal-notification-event-id'
		).value;
		const body = {
			remind_before: form.querySelector( '#iarf-cal-remind-before' )
				.value,
			user_timezone: state.detectedTimezone,
		};

		button.disabled = true;
		button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __(
			'Setting...',
			'iarf-network'
		) }`;

		try {
			const data = await api.createNotification( eventId, body );
			ui.showToast( data.message, 'success' );
			ui.closeModal( form.closest( '.iarf-cal-modal' ) );
		} catch ( error ) {
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__( 'Error: %s', 'iarf-network' ),
					error.message
				),
				'error'
			);
		} finally {
			button.disabled = false;
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ __(
				'Set Notification',
				'iarf-network'
			) }`;
		}
	},

	handleZoomClick( button ) {
		runJoin( button, {
			open: ( url ) => this.openExternalUrl( url ),
			signIn: () =>
				this.openLoginRequiredModal( button.dataset.courseLink ),
		} );
	},

	openLoginRequiredModal( courseLink ) {
		const modal = document.querySelector(
			'#iarf-cal-login-required-modal'
		);
		const courseInfo = modal.querySelector(
			'#iarf-cal-login-modal-course-info'
		);
		const courseBtn = modal.querySelector(
			'#iarf-cal-login-modal-course-btn'
		);
		if ( courseLink ) {
			courseBtn.dataset.openUrl = courseLink;
			courseInfo.style.display = 'block';
		} else {
			delete courseBtn.dataset.openUrl;
			courseInfo.style.display = 'none';
		}
		ui.openModal( modal );
	},

	async openEventForm( eventId = 0 ) {
		try {
			const { init, open } = await import(
				/* webpackChunkName: "event-form" */ './modules/event-form'
			);
			init(); // init will only run once.
			open( eventId );
		} catch ( error ) {
			console.error( 'Error loading event form module', error );
			ui.showToast(
				__( 'Could not load the event form.', 'iarf-network' ),
				'error'
			);
		}
	},

	async deleteEvent( eventId ) {
		// Read the edit-context guard before offering irreversible deletion.
		// Managed and linked series need the dedicated occurrence workflow.
		try {
			const event = await api.getEvent( eventId, 'edit' );
			if (
				event?.worship_series_locked ||
				event?.worship_series_managed ||
				( event?.recurrence_id &&
					Array.isArray( event.worship_links ) &&
					event.worship_links.length )
			) {
				this.openEventForm( eventId );
				return;
			}
		} catch ( error ) {
			ui.showToast(
				__(
					'Could not verify the event before deletion. Reload the Calendar and try again.',
					'iarf-network'
				),
				'error'
			);
			return;
		}
		if (
			! confirm(
				__(
					'Are you sure you want to delete this event? This action cannot be undone.',
					'iarf-network'
				)
			)
		) {
			return;
		}

		try {
			// Permanent delete: the confirmation above says it cannot be undone.
			await api.deleteEvent( eventId, '', false, true );
			ui.showToast(
				__( 'Event deleted successfully!', 'iarf-network' ),
				'success'
			);
			if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
				window.location.href =
					window.iarf_cal_data.default_page_url || '/';
			} else {
				this.loadEvents();
			}
		} catch ( error ) {
			ui.showToast(
				sprintf(
					/* translators: %s: error message returned by the calendar request. */
					__( 'Error: %s', 'iarf-network' ),
					error.message
				),
				'error'
			);
		}
	},

	toggleCollapsible( header ) {
		const content = header.nextElementSibling;
		const isExpanded = header.getAttribute( 'aria-expanded' ) === 'true';
		content.style.display = isExpanded ? 'none' : 'block';
		header.setAttribute( 'aria-expanded', ! isExpanded );
	},

	updateActiveFilters() {
		const container = document.getElementById( 'iarf-cal-active-filters' );
		if ( ! container ) {
			return;
		}

		const list = container.querySelector( '.iarf-cal-active-filters-list' );
		const tags = [];

		if ( state.filters.search ) {
			tags.push(
				`<span class="iarf-cal-active-filter-tag">${ sprintf(
					/* translators: %s: search term that is filtering the list. */
					__( 'Search: "%s"', 'iarf-network' ),
					utils.escapeHtml( state.filters.search )
				) } <span class="iarf-cal-remove-filter" data-filter-type="search">&times;</span></span>`
			);
		}

		state.filters.categories.forEach( ( catId ) => {
			const category = state.allCategories.find( ( c ) =>
				utils.isSameId( c.id, catId )
			);
			const name = category
				? category.category_name
				: sprintf(
						/* translators: %s: category ID when its name is not loaded. */
						__( 'ID: %s', 'iarf-network' ),
						catId
					);
			tags.push(
				`<span class="iarf-cal-active-filter-tag">${ sprintf(
					/* translators: %s: category name. */
					__( 'Category: %s', 'iarf-network' ),
					utils.escapeHtml( name )
				) } <span class="iarf-cal-remove-filter" data-filter-type="categories" data-filter-value="${ catId }">&times;</span></span>`
			);
		} );

		state.filters.organisers.forEach( ( orgName ) => {
			tags.push(
				`<span class="iarf-cal-active-filter-tag">${ sprintf(
					/* translators: %s: organiser name. */
					__( 'Organiser: %s', 'iarf-network' ),
					utils.escapeHtml( orgName )
				) } <span class="iarf-cal-remove-filter" data-filter-type="organisers" data-filter-value="${ utils.escapeHtml(
					orgName
				) }">&times;</span></span>`
			);
		} );

		list.innerHTML = tags.join( '' );
		container.style.display = tags.length ? 'block' : 'none';
	},

	isWorshipList() {
		return (
			state.embedded &&
			state.preset === 'worship' &&
			state.currentView === 'list'
		);
	},

	async loadEvents() {
		const requestId = ++state.eventLoadRequestId;
		this.viewRenderId += 1;
		this.calendarViewModule?.destroy();
		this.worshipListPager = null;
		state.worship.listHasMore = false;
		if ( state.eventLoadController ) {
			state.eventLoadController.abort();
		}
		const controller = new AbortController();
		state.eventLoadController = controller;

		this.updateActiveFilters();
		this.setEmbeddedStatus( '' );
		const loadingEl = state.container.querySelector( '.iarf-cal-loading' );
		const contentEl = state.container.querySelector( '.iarf-cal-content' );

		if ( contentEl ) {
			contentEl.style.minHeight = `${ Math.max( contentEl.getBoundingClientRect().height, state.embedded ? 112 : 0 ) }px`;
			contentEl.setAttribute( 'aria-busy', 'true' );
			contentEl.inert = true;
		}
		state.pastEventsPage = 1; // Reset past events page on new load
		state.isLoadingPastEvents = false;

		// If calendar view, let the render function handle its own data fetching.
		if ( state.currentView === 'calendar' ) {
			if ( contentEl ) {
				contentEl.innerHTML = '';
				contentEl.style.minHeight = '';
				contentEl.classList.remove( 'is-initial-loading' );
				contentEl.removeAttribute( 'aria-busy' );
				contentEl.inert = false;
			}
			loadingEl?.classList.remove( 'active' );
			this.renderView();
			return;
		}

		if ( loadingEl ) {
			loadingEl.classList.add( 'active' );
		}

		try {
			const configuredPageSize =
				parseInt( window.iarf_cal_data?.event_page_size, 10 ) || 50;
			const requestedNumber = parseInt( state.atts.number, 10 );
			const perPage =
				requestedNumber > 0
					? Math.min( requestedNumber, 100 )
					: configuredPageSize;

			const filters = buildEventQuery( {
				preset: state.preset,
				embedded: state.embedded,
				worship: state.worship,
				native: state.filters,
				extra: {
					per_page: perPage,
					upcoming: state.filters.upcoming,
					...( this.isWorshipList() && state.worship.state.date
						? {
								upcoming: null,
								start_date_after: inclusiveEndDate(
									state.worship.state.date
								),
							}
						: {} ),
				},
			} );

			const includePast =
				state.atts.show_past_events &&
				state.currentMode !== 'carousel' &&
				state.filters.upcoming &&
				state.preset !== 'worship';

			const isWorshipList = this.isWorshipList();
			if ( isWorshipList ) {
				const startDate = state.worship.state.date;
				const timezone = state.displayTimezone;
				this.worshipListPager = createWorshipListPager(
					( pageFilters ) =>
						api.getEvents( pageFilters, {
							signal: controller.signal,
						} ),
					filters,
					{
						isCurrent: () =>
							requestId === state.eventLoadRequestId &&
							! controller.signal.aborted,
						acceptEvent: ( event ) =>
							! startDate ||
							formatDateTimeInTimezone(
								event.start_date,
								timezone,
								event.event_timezone,
								{ allDay: utils.isEnabledFlag( event.all_day ) }
							).isoDate >= startDate,
					}
				);
			}
			let upcomingRequest;
			if ( isWorshipList ) {
				upcomingRequest = this.worshipListPager.loadNext();
			} else if ( state.preset === 'worship' ) {
				upcomingRequest = paginateEvents(
					( pageFilters ) =>
						api.getEvents( pageFilters, {
							signal: controller.signal,
						} ),
					filters,
					{
						perPage,
						maxPages: 50,
						isCurrent: () =>
							requestId === state.eventLoadRequestId &&
							! controller.signal.aborted,
					}
				).then( ( result ) => {
					if (
						requestId === state.eventLoadRequestId &&
						! controller.signal.aborted
					) {
						state.worship.truncated = result.truncated;
					}
					return result.events;
				} );
			} else {
				upcomingRequest = api.getEvents( filters, {
					signal: controller.signal,
				} );
			}

			const requests = [ upcomingRequest ];
			if ( includePast ) {
				const pastQuery = buildEventQuery( {
					preset: state.preset,
					embedded: state.embedded,
					worship: state.worship,
					native: state.filters,
					extra: {
						upcoming: false,
						per_page: state.atts.past_events_per_page || 6,
						page: 1,
					},
				} );
				requests.push(
					api.getEvents( pastQuery, { signal: controller.signal } )
				);
			}
			const [ upcoming, past ] = await Promise.allSettled( requests );
			if (
				requestId !== state.eventLoadRequestId ||
				controller.signal.aborted
			) {
				return;
			}
			if ( upcoming.status === 'rejected' ) {
				throw upcoming.reason;
			}
			if ( isWorshipList ) {
				state.events = upcoming.value.events;
				state.worship.listHasMore = upcoming.value.hasMore;
				state.worship.truncated = false;
			} else {
				state.events = upcoming.value;
			}
			this.renderView();
			this.updateEmbeddedResultStatus();
			// Both initial sections are applied in the same turn, before paint.
			if ( past?.status === 'fulfilled' ) {
				this.appendPastEvents( past.value, true );
			} else if ( past?.status === 'rejected' ) {
				this.showPastEventsError();
			}
		} catch ( error ) {
			if (
				requestId !== state.eventLoadRequestId ||
				controller.signal.aborted ||
				error?.name === 'AbortError' ||
				error?.code === 'iarf_cal_stale'
			) {
				return;
			}
			state.events = [];
			if ( ! state.embedded ) {
				ui.showToast(
					sprintf(
						/* translators: %s: error message returned by the calendar request. */
						__( 'Error: %s', 'iarf-network' ),
						error.message
					),
					'error'
				);
			}
			if ( contentEl ) {
				contentEl.innerHTML = state.embedded
					? ''
					: `<p>${ __( 'Could not load events.', 'iarf-network' ) }</p>`;
			}
			this.setEmbeddedStatus(
				__(
					'Could not load calendar events. Please try again.',
					'iarf-network'
				),
				true
			);
		} finally {
			if ( requestId === state.eventLoadRequestId ) {
				loadingEl?.classList.remove( 'active' );
				contentEl?.classList.remove( 'is-initial-loading' );
				contentEl?.removeAttribute( 'aria-busy' );
				if ( contentEl ) {
					contentEl.inert = false;
				}
				state.isLoadingPastEvents = false;
				if ( contentEl ) {
					contentEl.style.minHeight = '';
				}
			}
		}
	},

	getEmptyMessage() {
		return worshipEmptyMessage( {
			embedded: state.embedded,
			preset: state.preset,
		} );
	},

	setEmbeddedStatus( message, isError = false, retry = 'all' ) {
		if ( state.embedded ) {
			ui.setEmbeddedStatus( state.container, message, isError, retry );
		}
	},

	updateEmbeddedResultStatus() {
		let message = '';
		if ( ! state.events.length ) {
			message = state.worship.listHasMore
				? __(
						'More dates are available. Load more services to continue.',
						'iarf-network'
					)
				: this.getEmptyMessage();
		} else if ( state.worship.truncated ) {
			message = __(
				'Only part of this result set is shown. Narrow the filters to see all matching dates.',
				'iarf-network'
			);
		}
		this.setEmbeddedStatus( message );
	},

	async loadMoreWorshipEvents() {
		if (
			! this.isWorshipList() ||
			! this.worshipListPager ||
			! state.worship.listHasMore
		) {
			return;
		}
		const button = state.container.querySelector(
			'.iarf-cal-load-more-worship-btn'
		);
		if ( button?.disabled ) {
			return;
		}
		const pager = this.worshipListPager;
		const previousCount = state.events.length;
		this.setEmbeddedStatus( '' );
		if ( button ) {
			button.disabled = true;
			button.textContent = __( 'Loading services...', 'iarf-network' );
		}
		try {
			const result = await pager.loadNext();
			if ( pager !== this.worshipListPager || ! this.isWorshipList() ) {
				return;
			}
			state.events = result.events;
			state.worship.listHasMore = result.hasMore;
			listView.render();
			this.updateEmbeddedResultStatus();
			const newItems = state.container.querySelectorAll(
				'.iarf-cal-list-item'
			);
			const firstNewTitle = newItems[ previousCount ]?.querySelector(
				'.iarf-cal-list-title-button, .iarf-cal-list-title a'
			);
			const nextButton = state.container.querySelector(
				'.iarf-cal-load-more-worship-btn'
			);
			( firstNewTitle || nextButton )?.focus( { preventScroll: true } );
		} catch ( error ) {
			if (
				pager !== this.worshipListPager ||
				error?.name === 'AbortError' ||
				error?.code === 'iarf_cal_stale'
			) {
				return;
			}
			this.setEmbeddedStatus(
				__(
					'Could not load more services. Please try again.',
					'iarf-network'
				),
				true,
				'more'
			);
		} finally {
			if ( pager === this.worshipListPager && button ) {
				button.disabled = false;
				button.textContent = __( 'Load more services', 'iarf-network' );
			}
		}
	},

	async loadMorePastEvents(
		isInitialLoad = state.pastEventsPage === 1,
		parentRequestId = state.eventLoadRequestId
	) {
		if ( state.isLoadingPastEvents ) {
			return;
		}
		state.isLoadingPastEvents = true;

		const button = document.querySelector( '.iarf-cal-load-more-past-btn' );
		if ( button ) {
			button.disabled = true;
			button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __(
				'Loading...',
				'iarf-network'
			) }`;
		}

		try {
			const perPage = state.atts.past_events_per_page || 6;
			const pastFilters = buildEventQuery( {
				preset: state.preset,
				embedded: state.embedded,
				worship: state.worship,
				native: state.filters,
				extra: {
					upcoming: false,
					per_page: perPage,
					page: state.pastEventsPage,
				},
			} );

			const pastEvents = await api.getEvents( pastFilters, {
				signal: state.eventLoadController?.signal,
			} );
			if ( parentRequestId !== state.eventLoadRequestId ) {
				return;
			}
			state.container.querySelector( '.iarf-cal-past-retry' )?.remove();
			this.appendPastEvents( pastEvents, isInitialLoad );
		} catch ( error ) {
			if ( parentRequestId !== state.eventLoadRequestId ) {
				return;
			}
			console.error( 'Could not load past events:', error );
			this.showPastEventsError();
		} finally {
			if ( parentRequestId === state.eventLoadRequestId ) {
				state.isLoadingPastEvents = false;
			}
		}
	},

	appendPastEvents( pastEvents, isInitialLoad ) {
		state.events.push( ...pastEvents );
		if ( state.currentView === 'cards' ) {
			cardsView.append( pastEvents, isInitialLoad );
		} else if ( state.currentView === 'list' ) {
			listView.append( pastEvents, isInitialLoad );
		}
		if ( pastEvents.length > 0 ) {
			state.pastEventsPage++;
		}
	},

	showPastEventsError() {
		let button = state.container.querySelector(
			'.iarf-cal-load-more-past-btn'
		);
		if ( ! button ) {
			state.container
				.querySelector( '.iarf-cal-content' )
				?.insertAdjacentHTML(
					'beforeend',
					`<div class="iarf-cal-past-retry"><button type="button" class="iarf-cal-load-more-past-btn">${ __(
						'Error loading past events. Try again.',
						'iarf-network'
					) }</button></div>`
				);
			button = state.container.querySelector(
				'.iarf-cal-load-more-past-btn'
			);
		}
		if ( button ) {
			button.disabled = false;
			button.textContent = __(
				'Error loading past events. Try again.',
				'iarf-network'
			);
		}
	},

	renderView() {
		const renderId = ++this.viewRenderId;
		if ( state.currentView !== 'calendar' ) {
			this.calendarViewModule?.destroy();
		}
		if ( state.currentMode === 'carousel' ) {
			import(
				/* webpackChunkName: "carousel-view" */ './modules/views/carousel'
			)
				.then( ( { render } ) => render() )
				.catch( ( error ) => {
					console.error( 'Error loading carousel view', error );
					ui.showToast(
						__(
							'Could not load the carousel view.',
							'iarf-network'
						),
						'error'
					);
				} );
			return;
		}
		switch ( state.currentView ) {
			case 'list':
				listView.render();
				break;
			case 'cards':
				cardsView.render();
				break;
			case 'calendar':
				import(
					/* webpackChunkName: "calendar-view" */ './modules/views/calendar'
				)
					.then( ( module ) => {
						this.calendarViewModule = module;
						if (
							renderId === this.viewRenderId &&
							state.currentView === 'calendar'
						) {
							module.render();
						}
					} )
					.catch( ( error ) => {
						if (
							renderId !== this.viewRenderId ||
							state.currentView !== 'calendar'
						) {
							return;
						}
						console.error( 'Error loading calendar view', error );
						this.setEmbeddedStatus(
							__(
								'Could not load the calendar view. Please try again.',
								'iarf-network'
							),
							true
						);
						if ( ! state.embedded ) {
							ui.showToast(
								__(
									'Could not load the calendar view.',
									'iarf-network'
								),
								'error'
							);
						}
					} );
				break;
		}
	},

	switchView( view ) {
		if ( state.currentView === view ) {
			return;
		}
		state.currentView = view;
		state.worship.state.mode = view === 'calendar' ? 'calendar' : 'list';
		this.updateViewButtons();
		this.loadEvents();
		this.emitWorshipState();
	},

	initTimezoneWidget() {
		document
			.querySelectorAll(
				'.iarf-cal-tz-current-name-info, .iarf-cal-embedded-tz-name'
			)
			.forEach( ( el ) => {
				el.textContent = formatTimezoneName( state.displayTimezone );
			} );
		if ( state.embedded ) {
			document
				.querySelectorAll( '.iarf-cal-tz-switch-link' )
				.forEach( ( link ) => {
					if ( state.displayTimezone === 'event_local' ) {
						link.textContent = __(
							'View visitor time',
							'iarf-network'
						);
						link.dataset.tzSwitchTo = 'browser_detected';
					} else {
						link.textContent = __(
							'View original time',
							'iarf-network'
						);
						link.dataset.tzSwitchTo = 'event_local';
					}
				} );
		}
		if ( sessionStorage.getItem( 'iarf-cal-tz-info-closed' ) !== 'true' ) {
			document
				.querySelectorAll(
					'.iarf-cal-container .iarf-cal-timezone-info'
				)
				.forEach( ( el ) => ( el.style.display = 'flex' ) );
		}
	},

	setDisplayTimezone( newTimezone ) {
		state.displayTimezone = newTimezone;
		state.worship.state.timezone = newTimezone;
		this.initTimezoneWidget();

		document
			.querySelectorAll(
				'.iarf-cal-tz-switch-link'
			)
			.forEach( ( link ) => {
				if ( newTimezone === 'event_local' ) {
					link.textContent = state.embedded
						? __( 'View visitor time', 'iarf-network' )
						: __( 'your local time', 'iarf-network' );
					link.dataset.tzSwitchTo = 'browser_detected';
				} else {
					link.textContent = state.embedded
						? __( 'View original time', 'iarf-network' )
						: __( 'their local time', 'iarf-network' );
					link.dataset.tzSwitchTo = 'event_local';
				}
			} );

		if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
			this.formatStaticEventDetails();
		} else if ( this.isWorshipList() && state.worship.state.date ) {
			this.loadEvents();
		} else {
			this.renderView();
		}

		const eventModal = document.querySelector( '#iarf-cal-event-modal' );
		if ( eventModal && eventModal.style.display === 'flex' ) {
			const eventDetailsEl =
				eventModal.querySelector( '[data-event-id]' );
			if ( eventDetailsEl ) {
				showEventDetails( eventDetailsEl.dataset.eventId );
			}
		}
		this.emitWorshipState();
	},

	formatStaticEventDetails() {
		const container = state.container;
		if ( ! container ) {
			return;
		}

		// Helper to update a specific element
		const updateElement = ( el, startUtc, endUtc, timezone, allDay ) => {
			if ( ! startUtc ) {
				return;
			}
			const displayStart = formatDateTimeInTimezone(
				startUtc,
				state.displayTimezone,
				timezone,
				{ allDay }
			);
			let timeString = displayStart.isAllDay
				? displayStart.date
				: sprintf(
						/* translators: 1: date, 2: time. */
						__( '%1$s at %2$s', 'iarf-network' ),
						displayStart.date,
						displayStart.time
					);

			if ( endUtc ) {
				const displayEnd = formatDateTimeInTimezone(
					endUtc,
					state.displayTimezone,
					timezone,
					{ allDay }
				);
				if ( displayStart.isAllDay ) {
					timeString +=
						displayStart.isoDate === displayEnd.isoDate
							? ''
							: ` - ${ displayEnd.date }`;
				} else if ( displayStart.isoDate === displayEnd.isoDate ) {
					timeString += ` - ${ displayEnd.time }`;
				} else {
					timeString += ` - ${ sprintf(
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
			el.textContent = timeString;
		};
		const updateCoverRibbon = (
			ribbon,
			startUtc,
			endUtc,
			timezone,
			allDay
		) => {
			if ( ! ribbon || ! startUtc ) {
				return;
			}

			const parts = formatCoverDateRibbonParts(
				startUtc,
				endUtc,
				state.displayTimezone,
				timezone,
				{ allDay }
			);
			const wrapper = ribbon.closest( '.iarf-cal-detail-hero-wrapper' );
			ribbon.classList.toggle( 'is-range', parts.isRange );
			ribbon.classList.toggle( 'is-all-day', parts.isAllDay );
			wrapper?.classList.toggle( 'has-date-range-ribbon', parts.isRange );

			const dayEl = ribbon.querySelector( '.date-day' );
			const monthEl = ribbon.querySelector( '.date-month' );
			const timeEl = ribbon.querySelector( '.date-time' );
			const zoneEl = ribbon.querySelector( '.date-zone' );

			if ( dayEl ) {
				dayEl.textContent = parts.day;
			}
			if ( monthEl ) {
				monthEl.textContent = parts.month;
			}
			if ( timeEl ) {
				timeEl.textContent = parts.time;
				timeEl.style.display = parts.time ? '' : 'none';
			}
			if ( zoneEl ) {
				zoneEl.textContent = parts.timezone;
				zoneEl.style.display = parts.timezone ? '' : 'none';
			}
		};

		// 1. Main Event Date
		const mainDateContainer = container.querySelector(
			'.iarf-cal-formatted-date'
		);
		if ( mainDateContainer ) {
			const wrapper = mainDateContainer.closest( '[data-event-id]' );
			updateElement(
				mainDateContainer,
				wrapper.dataset.startDateUtc,
				wrapper.dataset.endDateUtc,
				wrapper.dataset.eventTimezone,
				utils.isEnabledFlag( wrapper.dataset.allDay )
			);
		}

		const coverDateRibbon = container.querySelector(
			'.iarf-cal-cover-date-ribbon'
		);
		if ( coverDateRibbon ) {
			const wrapper = coverDateRibbon.closest( '[data-event-id]' );
			updateCoverRibbon(
				coverDateRibbon,
				wrapper.dataset.startDateUtc,
				wrapper.dataset.endDateUtc,
				wrapper.dataset.eventTimezone,
				utils.isEnabledFlag( wrapper.dataset.allDay )
			);
		}

		// 2. Sessions
		const sessionItems = container.querySelectorAll(
			'.iarf-cal-session-list-item'
		);
		sessionItems.forEach( ( item ) => {
			const dateSpan = item.querySelector(
				'.iarf-cal-formatted-session-date'
			);
			if ( dateSpan ) {
				updateElement(
					dateSpan,
					item.dataset.startDateUtc,
					item.dataset.endDateUtc,
					item.dataset.eventTimezone,
					utils.isEnabledFlag( item.dataset.allDay )
				);
			}
		} );

		// 3. Deadline
		const deadlineSpan = container.querySelector(
			'.iarf-cal-formatted-deadline'
		);
		if ( deadlineSpan ) {
			const wrapper = deadlineSpan.closest( '[data-event-id]' );
			// Deadline usually follows event timezone, but stored in UTC.
			// The span has data-deadline-utc.
			const utc = deadlineSpan.dataset.deadlineUtc;
			// For deadline, we use event timezone reference if available in wrapper
			const display = formatDateTimeInTimezone(
				utc,
				state.displayTimezone,
				wrapper.dataset.eventTimezone
			);
			deadlineSpan.textContent = sprintf(
				/* translators: 1: date of the registration deadline, 2: time of day, 3: time zone name. */
				__( '%1$s at %2$s (%3$s)', 'iarf-network' ),
				display.date,
				display.time,
				display.timezone
			);
		}
	},
};

function resolveCalendarContainer( container ) {
	let element = container;
	if ( typeof container === 'string' ) {
		try {
			element = document.querySelector( container );
		} catch {
			element = null;
		}
	}
	if ( ! element || typeof element.querySelector !== 'function' ) {
		return null;
	}
	return element.matches( '.iarf-cal-container' )
		? element
		: element.querySelector( '.iarf-cal-container' );
}

window.IARFCalendar = {
	formatDateTimeInTimezone,
	escapeHtml: utils.escapeHtml,
	showToast: ui.showToast,
	searchUsers: api.searchUsers,
	debounce: utils.debounce,

	/**
	 * Mount the single native Calendar. Repeated calls return the same handle.
	 *
	 * @param {Element|string} container Calendar root or containing mount.
	 * @param {Object}         options   {preset,embedded,filters,state,config}
	 * @return {Promise<Object|null>} Public handle.
	 */
	async mount( container, options = {} ) {
		if ( App.initialized ) {
			return App.publicHandle;
		}
		const target = resolveCalendarContainer( container );
		if ( ! target ) {
			return null;
		}
		let mountOptions = options;
		const payload =
			options && typeof options === 'object' && options.payload
				? options.payload
				: options;
		if (
			payload &&
			typeof payload === 'object' &&
			payload.config &&
			typeof payload.config === 'object' &&
			! payload.preset &&
			! payload.filters &&
			! payload.state
		) {
			mountOptions = {
				config: payload.config,
				preset: payload.config.preset,
				embedded: payload.config.embedded,
				filters: payload.config.filters,
				state: payload.config.state,
			};
		}
		return App.init( target, mountOptions );
	},

	setWorshipFilters( filters ) {
		return App.setWorshipFilters( filters );
	},

	setWorshipState( patch ) {
		return App.setWorshipState( patch );
	},

	getWorshipState() {
		return App.getWorshipState();
	},
};

document.addEventListener( 'click', startVideo );

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', () => App.autoInit() );
} else {
	App.autoInit();
}
