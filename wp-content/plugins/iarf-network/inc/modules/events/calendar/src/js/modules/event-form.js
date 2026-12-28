import * as api from './api';
import * as ui from './ui';
import * as utils from './utils';
import { __, sprintf } from './i18n';
import state from './state';
import { configureWorshipSeriesEntry, openWorshipSeriesRevision, revisionSeriesContext } from './worship-series-form';
import {
	occurrenceEditorMode,
	showOccurrenceEditor,
} from './worship-occurrence-form';

export function updateTaxonomyDropdowns() {
	if ( ! formEl ) {
		return;
	}

	// Categories
	const categorySelect = formEl.querySelector( '#iarf-cal-category' );
	if ( categorySelect ) {
		const currentCategory = categorySelect.value;
		categorySelect.innerHTML = `<option value="">${ __( 'Select Category', 'iarf-network' ) }</option>`;
		state.allCategories.forEach( ( cat ) => {
			const option = document.createElement( 'option' );
			option.value = cat.id;
			option.textContent = utils.decodeEntities( cat.category_name );
			categorySelect.appendChild( option );
		} );
		if (
			Array.from( categorySelect.options ).some( ( opt ) =>
				utils.isSameId( opt.value, currentCategory )
			)
		) {
			categorySelect.value = currentCategory;
		}
	}

	// Organisers
	const typeSelect = formEl.querySelector( '#iarf-cal-organiser-type' );
	if ( typeSelect && window.iarf_cal_data.organiser_types ) {
		const currentType = typeSelect.value;
		typeSelect.innerHTML = `<option value="">${ __( 'Select Type', 'iarf-network' ) }</option>`;
		window.iarf_cal_data.organiser_types.forEach( ( t ) => {
			const opt = document.createElement( 'option' );
			opt.value = t.slug;
			opt.textContent = utils.decodeEntities( t.name );
			typeSelect.appendChild( opt );
		} );
		if (
			Array.from( typeSelect.options ).some(
				( opt ) => opt.value === currentType
			)
		) {
			typeSelect.value = currentType;
		}
	}
}

let sessionCounter = 0;
const mediaFrames = { image: null, video: null };
let formEl;
let isInitialized = false;

function getOrganiserNamesFromData( data ) {
	if ( Array.isArray( data.organisers ) && data.organisers.length > 0 ) {
		return utils.normalizeSeparatedList( data.organisers );
	}

	return utils.normalizeSeparatedList( data.organiser_detail );
}

function syncOrganiserDetailInput() {
	const select = formEl.querySelector( '#iarf-cal-organiser-select' );
	const input = formEl.querySelector( '#iarf-cal-organiser-input' );
	const detailInput = formEl.querySelector( '#iarf-cal-organiser-detail' );
	let names = [];

	if ( select && select.style.display !== 'none' ) {
		names = names.concat(
			Array.from( select.selectedOptions ).map(
				( option ) => option.value
			)
		);
	}

	if ( input && input.style.display !== 'none' ) {
		names = names.concat( utils.normalizeSeparatedList( input.value ) );
	}

	names = utils.normalizeSeparatedList( names );
	if ( detailInput ) {
		detailInput.value = names.join( ', ' );
	}

	if ( input ) {
		input.setCustomValidity( '' );
	}

	return names;
}

function setOrganiserSelection( names ) {
	const select = formEl.querySelector( '#iarf-cal-organiser-select' );
	const input = formEl.querySelector( '#iarf-cal-organiser-input' );
	const normalizedNames = utils.normalizeSeparatedList( names );

	if ( ! select || ! input ) {
		return;
	}

	const optionValues = new Set(
		Array.from( select.options ).map( ( option ) => option.value )
	);
	Array.from( select.options ).forEach( ( option ) => {
		option.selected = normalizedNames.includes( option.value );
	} );

	input.value = normalizedNames
		.filter( ( name ) => ! optionValues.has( name ) )
		.join( ', ' );

	syncOrganiserDetailInput();
}

function initTabs() {
	const tabs = Array.from(
		formEl.querySelectorAll( '.iarf-cal-form-nav [role="tab"]' )
	);
	const selectTab = ( tab, { focus = false } = {} ) => {
		tabs.forEach( ( item ) => {
			const selected = item === tab;
			item.setAttribute( 'aria-selected', String( selected ) );
			item.tabIndex = selected ? 0 : -1;
			item.closest( 'li' )?.classList.toggle( 'active', selected );
			formEl
				.querySelector( `#${ item.getAttribute( 'aria-controls' ) }` )
				?.classList.toggle( 'active', selected );
		} );
		if ( focus ) {
			tab.focus();
		}
	};

	tabs.forEach( ( tab, index ) => {
		tab.addEventListener( 'click', () => selectTab( tab ) );
		tab.addEventListener( 'keydown', ( event ) => {
			const last = tabs.length - 1;
			const next = {
				ArrowDown: index === last ? 0 : index + 1,
				ArrowRight: index === last ? 0 : index + 1,
				ArrowUp: index === 0 ? last : index - 1,
				ArrowLeft: index === 0 ? last : index - 1,
				Home: 0,
				End: last,
			}[ event.key ];
			if ( next === undefined ) {
				return;
			}
			event.preventDefault();
			selectTab( tabs[ next ], { focus: true } );
		} );
	} );
}

function isFieldApplicable( field ) {
	let parent = field.parentElement;
	while ( parent && parent !== formEl ) {
		// Ignore the tab panel's own display state (we want to validate inactive tabs)
		if ( parent.classList.contains( 'iarf-cal-form-panel' ) ) {
			parent = parent.parentElement;
			continue;
		}
		// If any other container is hidden by conditional logic, the field is not applicable
		if ( parent.style.display === 'none' ) {
			return false;
		}
		parent = parent.parentElement;
	}
	return true;
}

/**
 * Marks a step as needing attention: the mark on its tab, and the words that screen readers announce.
 * @param {HTMLElement} tab      The step's tab button.
 * @param {boolean}     hasError Whether the step has a field that needs attention.
 */
function setStepError( tab, hasError ) {
	tab.closest( 'li' )?.classList.toggle( 'has-error', hasError );
	const note = tab.querySelector( '.iarf-cal-tab-error-text' );
	if ( note ) {
		note.hidden = ! hasError;
	}
}

function validateForm() {
	let isValid = true;
	const navItems = formEl.querySelectorAll( '.iarf-cal-form-nav [role="tab"]' );
	navItems.forEach( ( tab ) => setStepError( tab, false ) );

	const requiredFields = formEl.querySelectorAll( '[required]' );
	let firstErrorTab = null;
	let firstErrorField = null;

	requiredFields.forEach( ( field ) => {
		if ( isFieldApplicable( field ) && ! field.checkValidity() ) {
			isValid = false;
			const panel = field.closest( '.iarf-cal-form-panel' );
			if ( panel ) {
				const tabId = panel.id;
				const navItem = formEl.querySelector(
					`.iarf-cal-form-nav [role="tab"][data-tab="${ tabId }"]`
				);
				if ( navItem ) {
					setStepError( navItem, true );
					if ( ! firstErrorTab ) {
						firstErrorTab = navItem;
						firstErrorField = field;
					}
				}
			}
		}
	} );

	const organiserType = formEl.querySelector( '#iarf-cal-organiser-type' );
	const organiserInput = formEl.querySelector( '#iarf-cal-organiser-input' );
	const organiserNames = syncOrganiserDetailInput();
	if ( organiserType?.value && organiserNames.length === 0 ) {
		isValid = false;
		if ( organiserInput ) {
			organiserInput.setCustomValidity(
				__( 'Select or enter at least one organiser.', 'iarf-network' )
			);
		}
		const panel = organiserType.closest( '.iarf-cal-form-panel' );
		if ( panel ) {
			const navItem = formEl.querySelector(
				`.iarf-cal-form-nav [role="tab"][data-tab="${ panel.id }"]`
			);
			if ( navItem ) {
				setStepError( navItem, true );
				if ( ! firstErrorTab ) {
					firstErrorTab = navItem;
					firstErrorField = organiserInput || organiserType;
				}
			}
		}
	}

	if ( firstErrorTab ) {
		firstErrorTab.click(); // Switch to the first tab with an error
		setTimeout( () => {
			if ( firstErrorField ) {
				firstErrorField.reportValidity();
			} // Show native browser tooltip
		}, 50 ); // Slight delay to allow tab to become visible
	}

	return isValid;
}

function addSession( sessionData ) {
	sessionCounter++;
	const index = sessionCounter;

	const sessionItem = document.createElement( 'div' );
	sessionItem.className = 'iarf-cal-session-item';
	sessionItem.dataset.index = index;

	sessionItem.innerHTML = `
        <input type="hidden" name="session_id" value="">
        <button type="button" class="iarf-cal-remove-session-btn" title="${ __( 'Remove Session', 'iarf-network' ) }">&times;</button>
        <div class="iarf-cal-form-group">
            <label for="iarf-cal-session-title-${ index }">${ __( 'Session Title *', 'iarf-network' ) }</label>
            <input type="text" id="iarf-cal-session-title-${ index }" name="session_title" required>
        </div>
        <div class="iarf-cal-form-row">
            <div class="iarf-cal-form-group">
                <label for="iarf-cal-session-start-date-${ index }">Start Date & Time *</label>
                <input type="datetime-local" id="iarf-cal-session-start-date-${ index }" name="session_start_date" required>
            </div>
            <div class="iarf-cal-form-group">
                <label for="iarf-cal-session-end-date-${ index }">End Date & Time</label>
                <input type="datetime-local" id="iarf-cal-session-end-date-${ index }" name="session_end_date">
            </div>
        </div>
    `;

	if ( sessionData ) {
		sessionItem.querySelector( '[name="session_id"]' ).value =
			sessionData.id || '';
		sessionItem.querySelector( '[name="session_title"]' ).value =
			sessionData.title;
		if ( sessionData.start_date_local ) {
			sessionItem.querySelector( '[name="session_start_date"]' ).value =
				sessionData.start_date_local.replace( ' ', 'T' );
		}
		if ( sessionData.end_date_local ) {
			sessionItem.querySelector( '[name="session_end_date"]' ).value =
				sessionData.end_date_local.replace( ' ', 'T' );
		}
	}

	formEl
		.querySelector( '#iarf-cal-sessions-container' )
		.appendChild( sessionItem );
}

/**
 * The language field exists only while event translations are switched on.
 * An event may carry a language the registry no longer offers; keep it as a
 * labelled option so an unrelated edit neither drops nor rejects it.
 *
 * @param {string|undefined} language Effective language from the API.
 */
function syncContentLanguage( language ) {
	const select = formEl.querySelector( '#iarf-cal-content-language' );
	if ( ! select ) {
		return;
	}
	select
		.querySelectorAll( 'option[data-unlisted]' )
		.forEach( ( option ) => option.remove() );
	const code = typeof language === 'string' ? language : '';
	if (
		code &&
		! Array.from( select.options ).some( ( option ) => option.value === code )
	) {
		const option = document.createElement( 'option' );
		option.value = code;
		option.textContent = `${ code } ${ __( '(not enabled)', 'iarf-network' ) }`;
		option.dataset.unlisted = '1';
		select.appendChild( option );
	}
	if ( code ) {
		select.value = code;
	}
	select.dataset.initial = code ? select.value : '';
}

function populateForm( data ) {
	beginPictureChoice();
	formEl.querySelector( '#iarf-cal-sessions-container' ).innerHTML = '';
	sessionCounter = 0;

	for ( const key in data ) {
		let el = formEl.querySelector( `[name="${ key }"]` );
		if ( ! el ) {
			el = formEl.querySelector(
				`#iarf-cal-${ key.replace( /_/g, '-' ) }`
			);
		}

		if ( el ) {
			if ( el.type === 'checkbox' ) {
				el.checked =
					data[ key ] === true ||
					data[ key ] === 'true' ||
					data[ key ] === 1 ||
					data[ key ] === '1';
			} else if ( el.type === 'radio' ) {
				const radioWithValue = formEl.querySelector(
					`[name="${ key }"][value="${ data[ key ] }"]`
				);
				if ( radioWithValue ) {
					radioWithValue.checked = true;
				}
			} else {
				el.value = utils.decodeEntities( data[ key ] );
			}
		}
	}

	formEl.querySelector( '#iarf-cal-event-id' ).value = data.id;
	// A course, a meeting or a series owns this event, and with it the question who is coming.
	formEl.dataset.managedEvent =
		data.source_type ||
		data.recurrence_id ||
		data.event_type === 'session'
			? '1'
			: '';
	syncContentLanguage( data.content_language );

	// Map old data structure to new Format Selector
	if (
		data.event_type === 'parent' &&
		data.sessions &&
		data.sessions.length > 0
	) {
		const formatRadio = formEl.querySelector(
			'input[name="event_format"][value="multisession"]'
		);
		if ( formatRadio ) {
			formatRadio.checked = true;
		}
		data.sessions.forEach( ( session ) => {
			addSession( session );
		} );
	} else if ( data.is_recurring || parseInt( data.is_recurring, 10 ) === 1 ) {
		const formatRadio = formEl.querySelector(
			'input[name="event_format"][value="recurring"]'
		);
		if ( formatRadio ) {
			formatRadio.checked = true;
		}
		if ( data.start_date_local ) {
			formEl.querySelector( '#iarf-cal-start-date' ).value =
				data.start_date_local.replace( ' ', 'T' );
		}
		if ( data.end_date_local ) {
			formEl.querySelector( '#iarf-cal-end-date' ).value =
				data.end_date_local.replace( ' ', 'T' );
		}
	} else {
		const formatRadio = formEl.querySelector(
			'input[name="event_format"][value="single"]'
		);
		if ( formatRadio ) {
			formatRadio.checked = true;
		}
		if ( data.start_date_local ) {
			formEl.querySelector( '#iarf-cal-start-date' ).value =
				data.start_date_local.replace( ' ', 'T' );
		}
		if ( data.end_date_local ) {
			formEl.querySelector( '#iarf-cal-end-date' ).value =
				data.end_date_local.replace( ' ', 'T' );
		}
	}

	if ( data.registration_deadline_local ) {
		formEl.querySelector( '#iarf-cal-registration-deadline' ).value =
			data.registration_deadline_local.replace( ' ', 'T' );
	}

	if (
		typeof tinymce !== 'undefined' &&
		tinymce.get( 'iarf-cal-description' )
	) {
		tinymce
			.get( 'iarf-cal-description' )
			.setContent( data.description || '' );
	}

	if ( data.image_url ) {
		formEl.querySelector(
			'#iarf-cal-image-preview'
		).innerHTML = `<img src="${ utils.escapeHtml(
			data.image_url
		) }" style="max-width: 200px; margin-top: 10px;">`;
	} else if ( data.image_id ) {
		// The read carries no URL for an attachment; the picture is kept on save.
		const note = document.createElement( 'p' );
		note.textContent = __( 'A picture is saved on this event.', 'iarf-network' );
		formEl.querySelector( '#iarf-cal-image-preview' ).replaceChildren( note );
	} else {
		formEl.querySelector( '#iarf-cal-image-preview' ).innerHTML = '';
	}

	if ( data.tags && Array.isArray( data.tags ) ) {
		formEl.querySelector( '#iarf-cal-tags' ).value = data.tags.join( ', ' );
	}

	if ( data.contact_user_id && data.contact_display_name ) {
		formEl.querySelector( '#iarf-cal-contact-search' ).value =
			data.contact_display_name;
	}

	// Trigger change events to update UI
	const formatRadio = formEl.querySelector(
		'input[name="event_format"]:checked'
	);
	if ( formatRadio ) {
		handleFormatChange( formatRadio.value );
	}

	const allDayInput = formEl.querySelector( '#iarf-cal-all-day' );
	if ( allDayInput ) {
		allDayInput.checked = utils.isEnabledFlag( data.all_day );
		handleAllDayChange( allDayInput.checked );
	}

	[
		'#iarf-cal-requires-registration',
		'#iarf-cal-use-override-link',
		'#iarf-cal-category',
		'#iarf-cal-organiser-type',
		'#iarf-cal-working-group',
	].forEach( ( selector ) => {
		const el = formEl.querySelector( selector );
		if ( el ) {
			el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );

	setDeadlineMode();

	const locationTypeEl = formEl.querySelector(
		`input[name="location_type"][value="${ data.location_type }"]`
	);
	if ( locationTypeEl ) {
		locationTypeEl.dispatchEvent(
			new Event( 'change', { bubbles: true } )
		);
	}

	setTimeout( () => {
		setOrganiserSelection( getOrganiserNamesFromData( data ) );
	}, 100 );
}

// Picture choices of the form. Each choice takes the next number. An upload that finishes after a
// later choice (another upload, a library pick, a reset or a populated form) leaves the form as it is.
let pendingPictures = 0;
let latestPictureChoice = 0;

function beginPictureChoice() {
	latestPictureChoice += 1;
	return latestPictureChoice;
}

function updatePictureStatus() {
	const busy = pendingPictures > 0;
	formEl.querySelector( '.iarf-cal-submit-btn' ).disabled = busy;
	formEl.querySelector( '#iarf-cal-picture-status' ).hidden = ! busy;
}

function openMediaLibrary( type ) {
	if ( typeof wp === 'undefined' || typeof wp.media === 'undefined' ) {
		ui.showToast( __( 'Media library is not available.', 'iarf-network' ), 'error' );
		return;
	}

	if ( mediaFrames[ type ] ) {
		mediaFrames[ type ].open();
		return;
	}

	const frameOptions = {
		title: type === 'image' ? __( 'Select Event Image', 'iarf-network' ) : __( 'Select Event Video', 'iarf-network' ),
		button: {
			text:
				type === 'image'
					? __( 'Use this image', 'iarf-network' )
					: __( 'Use this video', 'iarf-network' ),
		},
		library: { type },
		multiple: false,
	};
	if ( type === 'image' ) {
		// The picker lists the library only. New pictures go through uploadImage(), which keeps them
		// in protected storage until their event is public.
		frameOptions.uploader = false;
	}
	mediaFrames[ type ] = wp.media( frameOptions );
	if ( type === 'image' ) {
		mediaFrames[ type ].on( 'router:render:browse', ( router ) =>
			router.unset( 'upload' )
		);
	}

	mediaFrames[ type ].on( 'select', () => {
		const attachment = mediaFrames[ type ]
			.state()
			.get( 'selection' )
			.first()
			.toJSON();
		if ( type === 'image' ) {
			beginPictureChoice();
			formEl.querySelector( '#iarf-cal-image-id' ).value = attachment.id;
			formEl.querySelector( '#iarf-cal-image-url' ).value = '';
			formEl.querySelector(
				'#iarf-cal-image-preview'
			).innerHTML = `<img src="${
				attachment.sizes.medium
					? attachment.sizes.medium.url
					: attachment.url
			}" style="max-width: 200px; margin-top: 10px;">`;
		} else {
			formEl.querySelector( '#iarf-cal-video-id' ).value = attachment.id;
			formEl.querySelector( '#iarf-cal-video-url' ).value = '';
			formEl.querySelector( '#iarf-cal-video-type' ).value = 'file';
			formEl.querySelector(
				'#iarf-cal-video-preview'
			).innerHTML = `<p><span class="iarf-cal-icon iarf-cal-icon--check" aria-hidden="true"></span> Video selected: ${ utils.escapeHtml(
				attachment.filename
			) }</p>`;
		}
	} );

	mediaFrames[ type ].open();
}

async function uploadImage( file ) {
	const choice = beginPictureChoice();
	pendingPictures += 1;
	updatePictureStatus();
	try {
		const picture = await api.uploadEventPicture( file );
		if ( choice === latestPictureChoice ) {
			formEl.querySelector( '#iarf-cal-image-id' ).value =
				picture.attachment_id;
			formEl.querySelector( '#iarf-cal-image-url' ).value = '';
			const preview = document.createElement( 'img' );
			preview.alt = '';
			preview.style.cssText = 'max-width: 200px; margin-top: 10px;';
			preview.src = URL.createObjectURL( file );
			preview.addEventListener(
				'load',
				() => URL.revokeObjectURL( preview.src ),
				{ once: true }
			);
			formEl.querySelector( '#iarf-cal-image-preview' ).replaceChildren(
				preview
			);
		}
	} catch ( error ) {
		ui.showToast( error.message, 'error' );
	} finally {
		pendingPictures -= 1;
		updatePictureStatus();
	}
}

// The template list is asked for when the window first opens, and searched on the server once the person stops typing.
const TEMPLATE_SEARCH_DELAY = 300;
let templateListRequested = false;
let templateRequestId = 0;
let templateSearchTimer = 0;

function templateListParts() {
	const loader = document.querySelector(
		'#iarf-cal-form-modal .iarf-cal-form-template-loader'
	);
	if ( ! loader ) {
		return null;
	}
	return {
		search: loader.querySelector( '#iarf-cal-template-search' ),
		select: loader.querySelector( '#iarf-cal-template-select' ),
		status: loader.querySelector( '#iarf-cal-template-status' ),
		statusText: loader.querySelector( '#iarf-cal-template-status-text' ),
		retry: loader.querySelector( '#iarf-cal-template-retry' ),
	};
}

function templateOption( label, value ) {
	const option = document.createElement( 'option' );
	option.value = value;
	option.textContent = label;
	return option;
}

// The select shows one of: loading (disabled, with a Loading… line), the events found, or no events and a
// message. A failed list keeps the select disabled and offers Try again.
function renderTemplateList( parts, listState, items = [] ) {
	const placeholder =
		listState === 'loading'
			? __( 'Loading…', 'iarf-network' )
			: __( 'Select an event...', 'iarf-network' );
	parts.select.replaceChildren(
		templateOption( placeholder, '' ),
		...items.map( ( item ) =>
			templateOption( `${ item.title } (${ item.when })`, String( item.id ) )
		)
	);
	parts.select.disabled = listState !== 'ready';

	let message = '';
	if ( listState === 'failed' ) {
		message = __( 'The events could not be loaded.', 'iarf-network' );
	} else if ( listState === 'ready' && items.length === 0 ) {
		message = __( 'No events to show.', 'iarf-network' );
	}
	parts.statusText.textContent = message;
	parts.status.hidden = message === '';
	parts.retry.hidden = listState !== 'failed';
}

async function loadTemplateList( search = '' ) {
	const parts = templateListParts();
	if ( ! parts ) {
		return;
	}
	const requestId = ++templateRequestId;
	renderTemplateList( parts, 'loading' );
	try {
		const data = await api.getEventTemplates( search );
		if ( requestId === templateRequestId ) {
			renderTemplateList( parts, 'ready', data.items ?? [] );
		}
	} catch {
		// Only the newest request may change the list, so an older failure cannot replace a newer answer.
		if ( requestId === templateRequestId ) {
			renderTemplateList( parts, 'failed' );
		}
	}
}

function scheduleTemplateSearch( search ) {
	clearTimeout( templateSearchTimer );
	templateSearchTimer = setTimeout(
		() => loadTemplateList( search ),
		TEMPLATE_SEARCH_DELAY
	);
}

async function loadTemplate() {
	// The loader sits above the form element, outside it, so its controls are read from the modal.
	const loader = document.querySelector(
		'#iarf-cal-form-modal .iarf-cal-form-template-loader'
	);
	const templateId = loader.querySelector( '#iarf-cal-template-select' ).value;
	if ( ! templateId ) {
		ui.showToast( __( 'Please select an event to use as a template.', 'iarf-network' ), 'error' );
		return;
	}

	const button = loader.querySelector( '#iarf-cal-load-template-btn' );
	button.disabled = true;
	button.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __( 'Loading...', 'iarf-network' ) }`;

	try {
		const templateData = await api.getEvent( templateId, 'edit' );

		templateData.id = '';
		templateData.slug = '';
		templateData.start_date_local = '';
		templateData.end_date_local = '';
		templateData.registration_deadline_local = '';
		templateData.recurrence_id = null;
		// The copy belongs to whoever saves it, not to the course or meeting behind the template.
		templateData.source_type = '';
		// Session titles carry over; the ids and dates belong to the template event.
		templateData.sessions = ( templateData.sessions ?? [] ).map(
			( session ) => ( {
				...session,
				id: '',
				start_date_local: '',
				end_date_local: '',
			} )
		);

		populateForm( templateData );

		ui.showToast(
			__( 'Template loaded. Please review the details and provide new dates.', 'iarf-network' ),
			'success'
		);
	} catch ( error ) {
		ui.showToast( sprintf( __( 'Error loading template: %s', 'iarf-network' ), error.message ), 'error' );
	} finally {
		button.disabled = false;
		button.textContent = __( 'Load', 'iarf-network' );
	}
}

function isDeadlineCategorySelected() {
	const categorySelect = formEl.querySelector( '#iarf-cal-category' );
	const selectedOption =
		categorySelect?.options[ categorySelect.selectedIndex ];

	return selectedOption?.dataset.kind === 'deadline';
}

function datePart( value ) {
	return value ? String( value ).slice( 0, 10 ) : '';
}

function dateTimePart( value ) {
	if ( ! value ) {
		return '';
	}

	return String( value ).includes( 'T' )
		? String( value )
		: `${ datePart( value ) }T00:00`;
}

function updateStartDateRequirement() {
	const startDate = formEl.querySelector( '#iarf-cal-start-date' );
	const startLabel = formEl.querySelector(
		'label[for="iarf-cal-start-date"]'
	);
	const allDay = formEl.querySelector( '#iarf-cal-all-day' )?.checked;
	const format =
		formEl.querySelector( 'input[name="event_format"]:checked' )?.value ||
		'single';
	const isRequired =
		! isDeadlineCategorySelected() &&
		( format === 'single' || format === 'recurring' );

	if ( startDate ) {
		startDate.required = isRequired;
	}
	if ( startLabel ) {
		startLabel.textContent = allDay
			? isRequired
				? __( 'Date *', 'iarf-network' )
				: __( 'Date', 'iarf-network' )
			: isRequired
				? __( 'Start Date & Time *', 'iarf-network' )
				: __( 'Start Date & Time', 'iarf-network' );
	}
}

function handleAllDayChange( checked ) {
	const startDate = formEl.querySelector( '#iarf-cal-start-date' );
	const endDate = formEl.querySelector( '#iarf-cal-end-date' );
	const endLabel = formEl.querySelector( 'label[for="iarf-cal-end-date"]' );

	[ startDate, endDate ].forEach( ( input ) => {
		if ( ! input ) {
			return;
		}

		if ( checked ) {
			if ( input.type === 'datetime-local' ) {
				input.dataset.timedValue = input.value;
			}
			input.type = 'date';
			input.value = datePart( input.value );
		} else {
			const currentDate = datePart( input.value );
			const timedValue = input.dataset.timedValue || '';
			input.type = 'datetime-local';
			input.value =
				timedValue && datePart( timedValue ) === currentDate
					? timedValue
					: dateTimePart( currentDate );
		}
	} );

	updateStartDateRequirement();
	if ( endLabel ) {
		endLabel.innerHTML = checked
			? `${ __( 'End Date', 'iarf-network' ) } <span class="iarf-cal-optional">${ __( '(Optional)', 'iarf-network' ) }</span>`
			: `${ __( 'End Date & Time', 'iarf-network' ) } <span class="iarf-cal-optional">${ __( '(Optional)', 'iarf-network' ) }</span>`;
	}
}

function setDeadlineMode() {
	const isDeadline = isDeadlineCategorySelected();
	const eventId = formEl.querySelector( '#iarf-cal-event-id' )?.value;
	const description = formEl.querySelector( '#iarf-cal-description' );
	const timezone = formEl.querySelector( '#iarf-cal-event-timezone' );
	const organiserType = formEl.querySelector( '#iarf-cal-organiser-type' );
	const locationRadios = formEl.querySelectorAll(
		'input[name="location_type"]'
	);
	const allDay = formEl.querySelector( '#iarf-cal-all-day' );
	const registrationLink = formEl.querySelector(
		'#iarf-cal-registration-link'
	);
	const overrideLink = formEl.querySelector( '#iarf-cal-override-link' );

	formEl.classList.toggle( 'iarf-cal-deadline-mode', isDeadline );
	updateAttendanceChoice();

	if ( description ) {
		description.required = ! isDeadline;
	}
	if ( timezone ) {
		timezone.required = ! isDeadline;
	}
	if ( organiserType ) {
		organiserType.required = ! isDeadline;
	}
	updateStartDateRequirement();
	if ( registrationLink ) {
		const requiresRegistration = formEl.querySelector(
			'#iarf-cal-requires-registration'
		);
		registrationLink.required =
			! isDeadline && !! requiresRegistration?.checked;
	}
	if ( overrideLink ) {
		const useOverrideLink = formEl.querySelector(
			'#iarf-cal-use-override-link'
		);
		overrideLink.required = ! isDeadline && !! useOverrideLink?.checked;
	}
	locationRadios.forEach( ( radio ) => {
		radio.required = ! isDeadline;
		if ( isDeadline && ! eventId ) {
			radio.checked = false;
		}
	} );

	if ( isDeadline && ! eventId && allDay ) {
		allDay.checked = true;
		handleAllDayChange( true );
	}

	if ( isDeadline && ! eventId ) {
		handleLocationTypeChange( '' );
	} else {
		const selectedLocation = formEl.querySelector(
			'input[name="location_type"]:checked'
		);
		if ( selectedLocation ) {
			handleLocationTypeChange( selectedLocation.value );
		} else {
			handleLocationTypeChange( '' );
		}
	}

	updateOnlineLinkRequirement();
}

function handleCategoryChange() {
	const categorySelect = formEl.querySelector( '#iarf-cal-category' );
	const selectedOption =
		categorySelect.options[ categorySelect.selectedIndex ];
	const courseLinkGroup = formEl.querySelector(
		'#iarf-cal-course-link-group'
	);
	const courseLinkInput = formEl.querySelector( '#iarf-cal-course-link' );

	if ( selectedOption?.dataset.kind === 'course' ) {
		courseLinkGroup.style.display = 'block';
	} else {
		courseLinkGroup.style.display = 'none';
		courseLinkInput.value = '';
	}

	setDeadlineMode();
}

function handleOrganiserTypeChange( type ) {
	const detailGroup = formEl.querySelector(
		'#iarf-cal-organiser-detail-group'
	);
	const select = formEl.querySelector( '#iarf-cal-organiser-select' );
	const input = formEl.querySelector( '#iarf-cal-organiser-input' );
	const detailInput = formEl.querySelector( '#iarf-cal-organiser-detail' );

	select.style.display = 'none';
	input.style.display = 'none';
	detailGroup.style.display = 'none';
	select.required = false;
	input.required = false;
	select.innerHTML = '';
	input.value = '';
	if ( detailInput ) {
		detailInput.value = '';
	}

	if ( ! type ) {
		return;
	}

	detailGroup.style.display = 'block';
	const optionsToShow = state.allOrganisers.filter(
		( org ) => org.organiser_type === type
	);

	if ( optionsToShow.length > 0 ) {
		select.style.display = 'block';
		select.size = Math.min( Math.max( optionsToShow.length, 3 ), 6 );

		optionsToShow.forEach( ( org ) => {
			const opt = document.createElement( 'option' );
			opt.value = utils.decodeEntities( org.organiser_name );
			opt.textContent = utils.decodeEntities( org.organiser_name );
			select.appendChild( opt );
		} );
	}

	input.style.display = 'block';
	input.placeholder =
		optionsToShow.length > 0
			? __( 'Additional organisers, separated by commas', 'iarf-network' )
			: __( 'Organiser names, separated by commas', 'iarf-network' );
	syncOrganiserDetailInput();
}

function updateOnlineLinkRequirement() {
	const locationType = formEl.querySelector(
		'input[name="location_type"]:checked'
	)?.value;
	const onlineLink = formEl.querySelector( '#iarf-cal-online-link-input' );
	const pending = formEl.querySelector( '#iarf-cal-online-link-pending' );
	const requiresRegistration = formEl.querySelector(
		'#iarf-cal-requires-registration'
	);
	const requiredIndicator = formEl.querySelector(
		'#iarf-cal-online-link-required-indicator'
	);
	const optionalIndicator = formEl.querySelector(
		'#iarf-cal-online-link-optional-indicator'
	);

	if ( ! onlineLink ) {
		return;
	}

	const isOnlineLocation =
		locationType === 'online' || locationType === 'hybrid';
	const isDeadline = isDeadlineCategorySelected();
	const hasRegistrationPage = requiresRegistration
		? requiresRegistration.checked
		: false;
	const isPending = pending ? pending.checked : false;
	const isRequired =
		! isDeadline &&
		isOnlineLocation &&
		! hasRegistrationPage &&
		! isPending;

	onlineLink.required = isRequired;

	if ( requiredIndicator ) {
		requiredIndicator.style.display = isRequired ? '' : 'none';
	}
	if ( optionalIndicator ) {
		optionalIndicator.style.display = isRequired ? 'none' : '';
	}
}

function handleLocationTypeChange( type ) {
	const physical = formEl.querySelector( '#iarf-cal-physical-location' );
	const online = formEl.querySelector( '#iarf-cal-online-link' );
	const locationDetail = formEl.querySelector( '#iarf-cal-location-detail' );
	const country = formEl.querySelector( '#iarf-cal-country' );
	const onlineLink = formEl.querySelector( '#iarf-cal-online-link-input' );
	const isDeadline = isDeadlineCategorySelected();

	physical.style.display = 'none';
	online.style.display = 'none';
	locationDetail.required = false;
	country.required = false;
	if ( onlineLink ) {
		onlineLink.required = false;
	}

	if ( type === 'physical' || type === 'hybrid' ) {
		physical.style.display = 'block';
		locationDetail.required = ! isDeadline;
		country.required = ! isDeadline;
	}
	if ( type === 'online' || type === 'hybrid' ) {
		online.style.display = 'block';
	}

	updateOnlineLinkRequirement();
}

// Only a single event asks who is coming; nobody attends a deadline.
function asksAttendance() {
	const format = formEl.querySelector(
		'input[name="event_format"]:checked'
	)?.value;
	return format === 'single' && ! isDeadlineCategorySelected();
}

function updateAttendanceChoice() {
	const group = formEl.querySelector( '#iarf-cal-ask-attendance-group' );
	if ( group ) {
		group.hidden =
			! asksAttendance() || Boolean( formEl.dataset.managedEvent );
	}
}

function handleFormatChange( format ) {
	const singleRecurring = formEl.querySelector(
		'#iarf-cal-format-single-recurring'
	);
	const recurringOptions = formEl.querySelector(
		'#iarf-cal-format-recurring-options'
	);
	const multisessionOptions = formEl.querySelector(
		'#iarf-cal-format-multisession-options'
	);

	singleRecurring.style.display =
		format === 'single' || format === 'recurring' ? 'block' : 'none';
	recurringOptions.style.display = format === 'recurring' ? 'block' : 'none';
	multisessionOptions.style.display =
		format === 'multisession' ? 'block' : 'none';
	updateAttendanceChoice();

	updateStartDateRequirement();

	const endDateInput = formEl.querySelector(
		'#iarf-cal-recurrence-end-date'
	);
	const occurrencesInput = formEl.querySelector(
		'#iarf-cal-recurrence-occurrences'
	);
	const endTypeOnDateRadio = formEl.querySelector(
		'input[name="recurrence_end_type"][value="on_date"]'
	);

	if ( format === 'recurring' ) {
		if ( endTypeOnDateRadio && endTypeOnDateRadio.checked ) {
			if ( endDateInput ) {
				endDateInput.required = true;
				endDateInput.disabled = false;
			}
			if ( occurrencesInput ) {
				occurrencesInput.required = false;
				occurrencesInput.disabled = true;
			}
		} else {
			if ( endDateInput ) {
				endDateInput.required = false;
				endDateInput.disabled = true;
			}
			if ( occurrencesInput ) {
				occurrencesInput.required = true;
				occurrencesInput.disabled = false;
			}
		}
	} else {
		if ( endDateInput ) {
			endDateInput.required = false;
			endDateInput.disabled = true;
		}
		if ( occurrencesInput ) {
			occurrencesInput.required = false;
			occurrencesInput.disabled = true;
		}
	}

	if (
		format === 'multisession' &&
		formEl.querySelector( '#iarf-cal-sessions-container' ).children
			.length === 0
	) {
		addSession();
	}
}

async function searchUsers( input ) {
	const searchTerm = input.value;
	const container = input.closest( '.iarf-cal-user-search-container' );
	const suggestionsEl = container.querySelector(
		'.iarf-cal-user-suggestions'
	);

	if ( searchTerm.length < 2 ) {
		suggestionsEl.style.display = 'none';
		container.style.zIndex = '';
		container
			.closest( '.iarf-cal-form-group' )
			.classList.remove( 'has-suggestions' );
		return;
	}

	try {
		const users = await api.searchUsers( searchTerm );
		suggestionsEl.innerHTML = '';
		if ( users.length > 0 ) {
			suggestionsEl.innerHTML = users
				.map(
					( user ) => `
                    <div class="iarf-cal-user-suggestion" data-user-id="${
						user.ID
					}" data-user-name="${ utils.escapeHtml(
						user.display_name
					) }" data-user-email="${ utils.escapeHtml(
						user.user_email || ''
					) }">
                        ${ utils.escapeHtml(
							user.display_name
						) }${
							user.user_email
								? ` (${ utils.escapeHtml( user.user_email ) })`
								: ''
						}
                    </div>`
				)
				.join( '' );

			suggestionsEl.style.setProperty( 'display', 'block', 'important' );
			suggestionsEl.style.width = '100%';
			container.style.position = 'relative';
			container.style.zIndex = '1000';
			container
				.closest( '.iarf-cal-form-group' )
				.classList.add( 'has-suggestions' );
		} else {
			suggestionsEl.style.display = 'none';
			container.style.zIndex = '';
			container
				.closest( '.iarf-cal-form-group' )
				.classList.remove( 'has-suggestions' );
		}
	} catch ( error ) {
		console.error( 'Error searching users:', error );
	}
}

async function submit() {
	if ( ! validateForm() ) {
		return;
	}

	if (
		typeof tinymce !== 'undefined' &&
		tinymce.get( 'iarf-cal-description' )
	) {
		tinymce.triggerSave();
	}

	const eventId = formEl.querySelector( '#iarf-cal-event-id' ).value;

	const body = {};
	const formData = new FormData( formEl );
	for ( const [ key, value ] of formData.entries() ) {
		if ( key.endsWith( '[]' ) ) {
			const cleanKey = key.slice( 0, -2 );
			if ( ! body[ cleanKey ] ) {
				body[ cleanKey ] = [];
			}
			body[ cleanKey ].push( value );
		} else {
			body[ key ] = value;
		}
	}

	[
		'login_not_required',
		'requires_registration',
		'ask_attendance',
		'online_link_pending',
		'use_override_link',
		'all_day',
		'is_private',
	].forEach( ( key ) => {
		const input = formEl.querySelector( `[name="${ key }"]` );
		if ( input ) {
			body[ key ] = input.checked;
		}
	} );

	// An edit sends the language only when the editor changed it, so saving an
	// event never turns the site default into a stored value by accident.
	const languageSelect = formEl.querySelector( '#iarf-cal-content-language' );
	if (
		eventId &&
		languageSelect &&
		languageSelect.value === ( languageSelect.dataset.initial ?? '' )
	) {
		delete body.content_language;
	}

	// Map format selector back to API structure
	const format = formEl.querySelector(
		'input[name="event_format"]:checked'
	).value;
	body.is_recurring = format === 'recurring';
	body.has_sessions = format === 'multisession';
	if ( ! asksAttendance() ) {
		body.ask_attendance = false;
	}
	if ( eventId && ! body.is_recurring ) {
		// The recurrence fields describe a whole series. An edit that is not a
		// series sends none of them, so changing one date keeps the series rule.
		delete body.recurrence_type;
		delete body.recurrence_end_type;
		delete body.recurrence_end_date;
		delete body.recurrence_occurrences;
	}

	// Ensure organiser_detail is correctly set based on visible inputs
	body.organisers = syncOrganiserDetailInput();
	body.organiser_detail = body.organisers.join( ', ' );

	body.tags = formEl
		.querySelector( '#iarf-cal-tags' )
		.value.split( ',' )
		.map( ( tag ) => tag.trim() )
		.filter( Boolean );

	if ( body.has_sessions ) {
		body.sessions = [];
		formEl
			.querySelectorAll(
				'#iarf-cal-sessions-container .iarf-cal-session-item'
			)
			.forEach( ( item ) => {
				body.sessions.push( {
					id: item.querySelector( '[name="session_id"]' ).value,
					title: item.querySelector( '[name="session_title"]' ).value,
					start_date: item.querySelector(
						'[name="session_start_date"]'
					).value,
					end_date:
						item.querySelector( '[name="session_end_date"]' )
							.value ||
						item.querySelector( '[name="session_start_date"]' )
							.value,
				} );
			} );
	}

	const submitBtn = formEl.querySelector( '.iarf-cal-submit-btn' );
	submitBtn.disabled = true;
	submitBtn.innerHTML = `<span class="iarf-cal-icon iarf-cal-icon--spinner is-spinning" aria-hidden="true"></span> ${ __( 'Saving...', 'iarf-network' ) }`;

	try {
		const data = await ( eventId
			? api.updateEvent( eventId, body )
			: api.createEvent( body ) );
		if ( data.id ) {
			ui.showToast( __( 'Event saved successfully!', 'iarf-network' ), 'success' );
			ui.closeModal( '#iarf-cal-form-modal' );

			if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
				window.location.reload();
			} else {
				document.dispatchEvent(
					new CustomEvent( 'iarf-cal-events-updated' )
				);
			}
		} else {
			ui.showToast( data.message || __( 'Could not save event.', 'iarf-network' ), 'error' );
		}
	} catch ( error ) {
		ui.showToast( `Error: ${ error.message }`, 'error' );
	} finally {
		submitBtn.disabled = false;
		submitBtn.textContent = __( 'Save Event', 'iarf-network' );
	}
}

function resetForm() {
	beginPictureChoice();
	formEl.reset();
	const languageSelect = formEl.querySelector( '#iarf-cal-content-language' );
	if ( languageSelect ) {
		languageSelect
			.querySelectorAll( 'option[data-unlisted]' )
			.forEach( ( option ) => option.remove() );
		delete languageSelect.dataset.initial;
	}

	if (
		typeof tinymce !== 'undefined' &&
		tinymce.get( 'iarf-cal-description' )
	) {
		tinymce.get( 'iarf-cal-description' ).setContent( '' );
	}

	formEl.querySelector( '#iarf-cal-image-preview' ).innerHTML = '';
	formEl.querySelector( '#iarf-cal-video-preview' ).innerHTML = '';

	formEl
		.querySelectorAll( 'input[type="hidden"]' )
		.forEach( ( input ) => ( input.value = '' ) );

	[
		'#iarf-cal-requires-registration',
		'#iarf-cal-online-link-pending',
		'#iarf-cal-use-override-link',
		'#iarf-cal-all-day',
	].forEach( ( selector ) => {
		const el = formEl.querySelector( selector );
		if ( el ) {
			el.checked = false;
			el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );

	[ '#iarf-cal-organiser-type', '#iarf-cal-category' ].forEach(
		( selector ) => {
			const el = formEl.querySelector( selector );
			if ( el ) {
				el.selectedIndex = 0;
				el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
	);

	formEl.dataset.managedEvent = '';
	const singleFormatRadio = formEl.querySelector(
		'input[name="event_format"][value="single"]'
	);
	if ( singleFormatRadio ) {
		singleFormatRadio.checked = true;
		handleFormatChange( 'single' );
	}

	const allDayInput = formEl.querySelector( '#iarf-cal-all-day' );
	if ( allDayInput ) {
		handleAllDayChange( false );
	}

	const onlineRadio = formEl.querySelector(
		'input[name="location_type"][value="online"]'
	);
	if ( onlineRadio ) {
		onlineRadio.checked = true;
		onlineRadio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	formEl.querySelector( '#iarf-cal-sessions-container' ).innerHTML = '';
	sessionCounter = 0;

	const occInput = formEl.querySelector( '#iarf-cal-recurrence-occurrences' );
	if ( occInput ) {
		occInput.value = '10';
		occInput.disabled = true;
		occInput.required = false;
	}
	const endDateRec = formEl.querySelector( '#iarf-cal-recurrence-end-date' );
	if ( endDateRec ) {
		endDateRec.disabled = true;
		endDateRec.required = false;
	}

	formEl.querySelectorAll( '.iarf-cal-user-suggestions' ).forEach( ( el ) => {
		el.style.display = 'none';
		el.innerHTML = '';
	} );

	formEl.querySelector( '#iarf-cal-event-timezone' ).value =
		state.detectedTimezone;
	const workingGroupEl = formEl.querySelector( '#iarf-cal-working-group' );
	if ( workingGroupEl ) {
		workingGroupEl.value = state.filters.working_group || '';
		workingGroupEl.dispatchEvent(
			new Event( 'change', { bubbles: true } )
		);
	}

	// Reset tabs to first
	const firstTab = formEl.querySelector( '.iarf-cal-form-nav [role="tab"]' );
	if ( firstTab ) {
		firstTab.click();
	}
	formEl
		.querySelectorAll( '.iarf-cal-form-nav [role="tab"]' )
		.forEach( ( tab ) => setStepError( tab, false ) );

	setDeadlineMode();
}

function searchTimezones( input ) {
	const searchTerm = input.value.toLowerCase();
	const container = input.closest( '.iarf-cal-timezone-container' );
	const suggestionsEl = container.querySelector(
		'.iarf-cal-timezone-suggestions'
	);

	const timezones = state.timezones || [];
	let matches = timezones;

	if ( searchTerm.length > 0 ) {
		matches = timezones.filter( ( tz ) =>
			tz.toLowerCase().includes( searchTerm )
		);
	}

	suggestionsEl.innerHTML = '';
	if ( matches.length > 0 ) {
		suggestionsEl.innerHTML = matches
			.map( ( tz ) => {
				const displayTz = tz.replace( /_/g, ' ' );
				return `<div class="iarf-cal-timezone-suggestion" data-value="${ utils.escapeHtml(
					tz
				) }">${ utils.escapeHtml( displayTz ) }</div>`;
			} )
			.join( '' );
		suggestionsEl.style.display = 'block';
	} else {
		suggestionsEl.style.display = 'none';
	}
}

export function init() {
	ui.confirmBeforeClose( '#iarf-cal-form-modal' );
	if ( isInitialized ) {
		return;
	}
	formEl = document.getElementById( 'iarf-cal-event-form' );
	if ( ! formEl ) {
		return;
	}

	initTabs();
	updateTaxonomyDropdowns();

	formEl.addEventListener( 'submit', ( e ) => {
		e.preventDefault();
		if ( pendingPictures > 0 ) {
			return;
		}
		submit();
	} );

	// Cancel, the close control and Escape go through the window (main.js and ui.js), which asks
	// before closing a form that has changes.

	// Use event delegation for the entire modal content to catch clicks outside the form
	const modalContent = document.querySelector(
		'#iarf-cal-form-modal .iarf-cal-modal-content'
	);
	if ( modalContent ) {
		modalContent.addEventListener( 'click', ( e ) => {
			if ( e.target.closest( '#iarf-cal-load-template-btn' ) ) {
				e.preventDefault();
				loadTemplate();
			}
			if ( e.target.closest( '#iarf-cal-template-retry' ) ) {
				e.preventDefault();
				loadTemplateList( templateListParts()?.search.value.trim() ?? '' );
			}
		} );
		modalContent.addEventListener( 'input', ( e ) => {
			if ( e.target.id === 'iarf-cal-template-search' ) {
				scheduleTemplateSearch( e.target.value.trim() );
			}
		} );
	}

	formEl.addEventListener( 'change', ( e ) => {
		const file =
			e.target.id === 'iarf-cal-image-file' && e.target.files
				? e.target.files[ 0 ]
				: null;
		if ( ! file ) {
			return;
		}
		e.target.value = '';
		uploadImage( file );
	} );

	formEl.addEventListener( 'click', ( e ) => {
		if ( e.target.closest( '#iarf-cal-upload-image' ) ) {
			e.preventDefault();
			formEl.querySelector( '#iarf-cal-image-file' ).click();
		}
		if ( e.target.closest( '#iarf-cal-select-image' ) ) {
			e.preventDefault();
			openMediaLibrary( 'image' );
		}
		if ( e.target.closest( '#iarf-cal-select-video' ) ) {
			e.preventDefault();
			openMediaLibrary( 'video' );
		}
		if ( e.target.closest( '.iarf-cal-remove-session-btn' ) ) {
			if (
				formEl.querySelectorAll(
					'#iarf-cal-sessions-container .iarf-cal-session-item'
				).length > 1
			) {
				e.target.closest( '.iarf-cal-session-item' ).remove();
			} else {
				ui.showToast(
					__( 'An event must have at least one session.', 'iarf-network' ),
					'error'
				);
			}
		}
		if ( e.target.closest( '#iarf-cal-add-session-btn' ) ) {
			addSession();
		}

		if ( e.target.closest( '#iarf-cal-contact-clear' ) ) {
			formEl.querySelector( '#iarf-cal-contact-user-id' ).value = '';
			formEl.querySelector( '#iarf-cal-contact-search' ).value = '';
			const container = formEl.querySelector(
				'.iarf-cal-user-search-container'
			);
			container.querySelector( '.iarf-cal-user-suggestions' ).style.display =
				'none';
			container.style.zIndex = '';
			container
				.closest( '.iarf-cal-form-group' )
				.classList.remove( 'has-suggestions' );
		}

		if ( e.target.closest( '.iarf-cal-user-suggestion' ) ) {
			const suggestion = e.target.closest( '.iarf-cal-user-suggestion' );
			const userId = suggestion.dataset.userId;
			const userName = suggestion.dataset.userName;

			formEl.querySelector( '#iarf-cal-contact-user-id' ).value = userId;
			formEl.querySelector( '#iarf-cal-contact-search' ).value = userName;

			suggestion.parentElement.style.display = 'none';
			const container = suggestion.closest(
				'.iarf-cal-user-search-container'
			);
			if ( container ) {
				container.style.zIndex = '';
			}
			suggestion
				.closest( '.iarf-cal-form-group' )
				.classList.remove( 'has-suggestions' );
		}

		if ( e.target.closest( '.iarf-cal-timezone-suggestion' ) ) {
			const suggestion = e.target.closest(
				'.iarf-cal-timezone-suggestion'
			);
			const container = suggestion.closest(
				'.iarf-cal-timezone-container'
			);
			if ( container ) {
				container.querySelector( 'input' ).value =
					suggestion.dataset.value;
				container.querySelector(
					'.iarf-cal-timezone-suggestions'
				).style.display = 'none';
			}
		}

		if ( ! e.target.closest( '.iarf-cal-user-search-container' ) ) {
			formEl
				.querySelectorAll( '.iarf-cal-user-suggestions' )
				.forEach( ( el ) => {
					el.style.display = 'none';
					const container = el.closest(
						'.iarf-cal-user-search-container'
					);
					if ( container ) {
						container.style.zIndex = '';
					}
				} );
			formEl
				.querySelectorAll( '.iarf-cal-form-group.has-suggestions' )
				.forEach( ( el ) => el.classList.remove( 'has-suggestions' ) );
		}

		if ( ! e.target.closest( '.iarf-cal-timezone-container' ) ) {
			formEl
				.querySelectorAll( '.iarf-cal-timezone-suggestions' )
				.forEach( ( el ) => {
					el.style.display = 'none';
				} );
		}
	} );

	const contactSearchInput = formEl.querySelector(
		'#iarf-cal-contact-search'
	);
	if ( contactSearchInput ) {
		contactSearchInput.setAttribute( 'autocomplete', 'off' );
		// The person is kept only as chosen from the list: once the text changes, the saved id is cleared until a new choice.
		contactSearchInput.addEventListener( 'input', () => {
			formEl.querySelector( '#iarf-cal-contact-user-id' ).value = '';
		} );
		contactSearchInput.addEventListener(
			'input',
			utils.debounce( ( e ) => searchUsers( e.target ), 300 )
		);
		contactSearchInput.addEventListener( 'focus', ( e ) => {
			const container = e.target.closest(
				'.iarf-cal-user-search-container'
			);
			const suggestionsEl = container.querySelector(
				'.iarf-cal-user-suggestions'
			);
			if ( suggestionsEl.innerHTML.trim() !== '' ) {
				suggestionsEl.style.display = 'block';
				container.style.zIndex = '1000';
				container
					.closest( '.iarf-cal-form-group' )
					.classList.add( 'has-suggestions' );
			}
		} );
	}

	const tzInput = formEl.querySelector( '#iarf-cal-event-timezone' );
	if ( tzInput ) {
		tzInput.setAttribute( 'autocomplete', 'off' );
		tzInput.addEventListener(
			'input',
			utils.debounce( ( e ) => searchTimezones( e.target ), 200 )
		);
		tzInput.addEventListener( 'focus', ( e ) => {
			const container = e.target.closest(
				'.iarf-cal-timezone-container'
			);
			const suggestionsEl = container.querySelector(
				'.iarf-cal-timezone-suggestions'
			);
			if ( suggestionsEl.innerHTML.trim() !== '' ) {
				suggestionsEl.style.display = 'block';
			} else {
				searchTimezones( e.target );
			}
		} );
	}

	formEl.addEventListener( 'change', ( e ) => {
		const target = e.target;
		if ( target.id === 'iarf-cal-category' ) {
			handleCategoryChange();
		}
		if ( target.id === 'iarf-cal-organiser-type' ) {
			handleOrganiserTypeChange( target.value );
		}
		if ( target.id === 'iarf-cal-organiser-select' ) {
			syncOrganiserDetailInput();
		}
		if ( target.name === 'location_type' ) {
			handleLocationTypeChange( target.value );
		}
		if ( target.name === 'event_format' ) {
			handleFormatChange( target.value );
		}
		if ( target.id === 'iarf-cal-all-day' ) {
			handleAllDayChange( target.checked );
		}

		if ( target.name === 'recurrence_end_type' ) {
			const format = formEl.querySelector(
				'input[name="event_format"]:checked'
			)?.value;
			const isRecurring = format === 'recurring';
			const endDateGroup = formEl.querySelector(
				'#iarf-cal-recurrence-end-date-group'
			);
			const occurrencesGroup = formEl.querySelector(
				'#iarf-cal-recurrence-occurrences-group'
			);
			const endDateInput = formEl.querySelector(
				'#iarf-cal-recurrence-end-date'
			);
			const occurrencesInput = formEl.querySelector(
				'#iarf-cal-recurrence-occurrences'
			);

			if ( target.value === 'on_date' ) {
				if ( endDateGroup ) {
					endDateGroup.style.display = 'block';
				}
				if ( occurrencesGroup ) {
					occurrencesGroup.style.display = 'none';
				}
				if ( endDateInput ) {
					endDateInput.required = !! isRecurring;
					endDateInput.disabled = ! isRecurring;
				}
				if ( occurrencesInput ) {
					occurrencesInput.required = false;
					occurrencesInput.disabled = true;
				}
			} else {
				if ( endDateGroup ) {
					endDateGroup.style.display = 'none';
				}
				if ( occurrencesGroup ) {
					occurrencesGroup.style.display = 'block';
				}
				if ( endDateInput ) {
					endDateInput.required = false;
					endDateInput.disabled = true;
				}
				if ( occurrencesInput ) {
					occurrencesInput.required = !! isRecurring;
					occurrencesInput.disabled = ! isRecurring;
				}
			}
		}

		if ( target.id === 'iarf-cal-working-group' ) {
			const remindersSection = formEl.querySelector(
				'#iarf-cal-group-reminders-section'
			);
			if ( remindersSection ) {
				remindersSection.style.display = target.value
					? 'block'
					: 'none';
			}
		}

		if ( target.id === 'iarf-cal-requires-registration' ) {
			formEl.querySelector(
				'#iarf-cal-registration-fields'
			).style.display = target.checked ? 'block' : 'none';
			formEl.querySelector( '#iarf-cal-registration-link' ).required =
				target.checked && ! isDeadlineCategorySelected();
			updateOnlineLinkRequirement();
		}
		if ( target.id === 'iarf-cal-online-link-pending' ) {
			updateOnlineLinkRequirement();
		}
		if ( target.id === 'iarf-cal-use-override-link' ) {
			formEl.querySelector(
				'#iarf-cal-override-link-group'
			).style.display = target.checked ? 'block' : 'none';
			formEl.querySelector( '#iarf-cal-override-link' ).required =
				target.checked && ! isDeadlineCategorySelected();
		}
	} );

	const hiddenRecurringFields = formEl.querySelectorAll(
		'#iarf-cal-recurrence-occurrences, #iarf-cal-recurrence-end-date'
	);
	hiddenRecurringFields.forEach( ( el ) => {
		if ( el.offsetParent === null ) {
			el.disabled = true;
		}
	} );

	formEl.addEventListener( 'input', ( e ) => {
		if ( e.target.id === 'iarf-cal-organiser-input' ) {
			syncOrganiserDetailInput();
		}
	} );

	isInitialized = true;
}

export async function open( eventId = 0 ) {
	if ( formEl ) {
		formEl.setAttribute( 'novalidate', 'true' );
	}
	resetForm();
	const modal = document.querySelector( '#iarf-cal-form-modal' );
	const titleEl = modal.querySelector( '.iarf-cal-modal-title' );
	const templateLoader = modal.querySelector(
		'.iarf-cal-form-template-loader'
	);
	const occurrencePanel = modal.querySelector(
		'#iarf-cal-worship-occurrence-panel'
	);
	formEl.hidden = false;
	formEl.style.removeProperty( 'display' );
	templateLoader.hidden = false;
	templateLoader.style.removeProperty( 'display' );
	if ( ! templateListRequested ) {
		templateListRequested = true;
		loadTemplateList( '' );
	}
	if ( occurrencePanel ) {
		occurrencePanel.hidden = true;
	}
	configureWorshipSeriesEntry( modal, ! eventId, {
		error: ( error ) => ui.showToast( error.message, 'error' ),
		open: () => {
			titleEl.textContent = __( 'Schedule worship services', 'iarf-network' );
			formEl.hidden = true;
			formEl.style.display = 'none';
			templateLoader.hidden = true;
			templateLoader.style.display = 'none';
		},
		back: () => {
			titleEl.textContent = __( 'Add Event', 'iarf-network' );
			modal.querySelector( '#iarf-cal-worship-series-panel' ).hidden = true;
			modal.querySelector( '#iarf-cal-worship-series-entry' ).hidden = false;
			formEl.hidden = false;
			formEl.style.removeProperty( 'display' );
			templateLoader.hidden = false;
			templateLoader.style.removeProperty( 'display' );
		},
		saved: ( receipt ) => {
			ui.showToast( sprintf( __( '%s worship occurrences saved.', 'iarf-network' ), receipt.event_count ), 'success' );
			ui.closeModal( modal );
			if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
				window.location.reload();
			} else {
				document.dispatchEvent( new CustomEvent( 'iarf-cal-events-updated' ) );
			}
		},
	} );

	if ( eventId ) {
		titleEl.textContent = __( 'Edit Event', 'iarf-network' );
		try {
			const eventData = await api.getEvent( eventId, 'edit' );
			const mode = occurrenceEditorMode( eventData );
			if ( mode !== 'generic' ) {
				titleEl.textContent = __( 'Edit worship occurrence', 'iarf-network' );
				formEl.hidden = true;
				formEl.style.display = 'none';
				templateLoader.hidden = true;
				templateLoader.style.display = 'none';
				showOccurrenceEditor( modal, eventData, mode, {
					decodeTitle: utils.decodeEntities,
					close: () => ui.closeModal( modal ),
					save: api.updateEvent,
					cancel: api.cancelWorshipOccurrence,
					inspect: async ( id ) => {
						ui.closeModal( modal );
						await open( id );
					},
					revise: revisionSeriesContext( eventData ) && modal.querySelector( '#iarf-cal-worship-series-panel' )
						? () => openWorshipSeriesRevision( modal, eventData, {
							open: () => {
								titleEl.textContent = __( 'Revise worship schedule', 'iarf-network' );
								if ( occurrencePanel ) {
									occurrencePanel.hidden = true;
								}
							},
							back: () => {
								ui.closeModal( modal );
								open( eventId );
							},
							saved: ( receipt ) => {
								ui.showToast( sprintf( __( 'Worship schedule revised (revision %s).', 'iarf-network' ), receipt.revision ), 'success' );
								const revisionPanel = modal.querySelector( '#iarf-cal-worship-series-panel' );
								if ( ! revisionPanel.hidden ) {
									ui.closeModal( modal );
								}
								if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
									if ( receipt.cancelled_event_ids?.includes( Number( eventId ) ) ) {
										window.location.href = window.iarf_cal_data?.default_page_url || '/';
									} else {
										window.location.reload();
									}
								} else {
									document.dispatchEvent( new CustomEvent( 'iarf-cal-events-updated' ) );
								}
							},
						} )
						: undefined,
					restore: api.restoreWorshipOccurrence,
					restored: () => {
						ui.showToast( __( 'This worship occurrence was restored.', 'iarf-network' ), 'success' );
						ui.closeModal( modal );
						if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
							window.location.reload();
						} else {
							document.dispatchEvent( new CustomEvent( 'iarf-cal-events-updated' ) );
						}
					},
					cancelled: () => {
						ui.showToast( __( 'This worship occurrence was cancelled.', 'iarf-network' ), 'success' );
						ui.closeModal( modal );
						if ( document.querySelector( '.iarf-cal-individual-event' ) ) {
							window.location.href = window.iarf_cal_data?.default_page_url || '/';
						} else {
							document.dispatchEvent( new CustomEvent( 'iarf-cal-events-updated' ) );
						}
					},
					saved: () => {
						ui.showToast(
							__( 'Occurrence saved successfully!', 'iarf-network' ),
							'success'
						);
						ui.closeModal( modal );
						if (
							document.querySelector(
								'.iarf-cal-individual-event'
							)
						) {
							window.location.reload();
						} else {
							document.dispatchEvent(
								new CustomEvent( 'iarf-cal-events-updated' )
							);
						}
					},
				} );
			} else {
				populateForm( eventData );
			}
		} catch ( error ) {
			ui.showToast( sprintf( __( 'Error loading event: %s', 'iarf-network' ), error.message ), 'error' );
			return;
		}
	} else {
		titleEl.textContent = __( 'Add Event', 'iarf-network' );
	}
	ui.openModal( modal );
	// The organiser names are restored a moment after the fields are filled in.
	setTimeout( () => ui.markDialogClean( modal ), 150 );
}
