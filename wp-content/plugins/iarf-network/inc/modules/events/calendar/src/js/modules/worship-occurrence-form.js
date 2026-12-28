import { __ } from './i18n';
/**
 * Only the edit-context flags are authoritative; visible links are a
 * conservative fallback for an older server. Never offer the generic
 * whole-series editor for a linked recurring occurrence.
 * @param {Object} event Event data.
 */
export function occurrenceEditorMode( event ) {
	const recurring = Boolean( event?.recurrence_id && event?.recurrence_type );
	const protectedSeries =
		event?.worship_series_managed === true ||
		event?.worship_series_locked === true ||
		( Boolean( event?.recurrence_id ) &&
			Array.isArray( event.worship_links ) &&
			event.worship_links.length > 0 );
	if ( ! protectedSeries ) {
		return 'generic';
	}
	return recurring &&
		event.status !== 'trash' &&
		event.worship_occurrence_editable === true
		? 'occurrence'
		: 'locked';
}

function localInputValue( value ) {
	const match = String( value ?? '' ).match(
		/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(?::(\d{2}))?$/
	);
	return match
		? match[ 1 ] + 'T' + match[ 2 ] + ':' + ( match[ 3 ] || '00' )
		: '';
}

/**
 * The browser may omit seconds when the seconds are zero. Normalize both
 * snapshots before comparing; never send an unintended schedule change.
 * @param {Object} event Event data.
 */
export function occurrenceValues( event ) {
	return {
		title: String( event.title ?? '' ),
		start_date: localInputValue( event.start_date_local ),
		end_date: localInputValue( event.end_date_local ),
		event_timezone: String( event.event_timezone ?? '' ),
	};
}

/**
 * The original date is the managed slot identity, and a registration
 * deadline cannot be moved by a per-occurrence correction.
 *
 * @param {Object} event Staff edit-context event.
 * @return {Object} Editor constraints.
 */
export function occurrenceConstraints( event ) {
	const registered =
		[ true, 1, '1' ].includes( event.requires_registration ) &&
		Boolean(
			event.registration_deadline_local || event.registration_deadline
		);
	const managed = event.worship_series_managed === true;
	return {
		registered,
		managed,
		date: occurrenceValues( event ).start_date.slice( 0, 10 ),
	};
}

export function occurrencePatch( original, current ) {
	const before = occurrenceValues( {
		title: original.title,
		start_date_local: original.start_date,
		end_date_local: original.end_date,
		event_timezone: original.event_timezone,
	} );
	const after = occurrenceValues( {
		title: current.title,
		start_date_local: current.start_date,
		end_date_local: current.end_date,
		event_timezone: current.event_timezone,
	} );
	const patch = { recurrence_scope: 'occurrence' };
	if ( before.title !== after.title ) {
		patch.title = after.title;
	}
	if (
		before.start_date !== after.start_date ||
		before.end_date !== after.end_date ||
		before.event_timezone !== after.event_timezone
	) {
		// Send the two explicitly displayed local times together. The server
		// validates both against the selected zone, gaps and folds included.
		patch.start_date = after.start_date;
		patch.end_date = after.end_date;
		patch.event_timezone = after.event_timezone;
	}
	return patch;
}

/**
 * Cancellation uses an explicit managed-series revision, never the generic
 * delete endpoint's whole-series behavior.
 * @param {Object} event Staff edit-context event.
 * @return {Object|null} Exact cancellation identity.
 */
export function occurrenceCancellationIdentity( event ) {
	const id = Number( event.id );
	const revision = Number( event.worship_series?.revision );
	if (
		event.worship_series_managed !== true ||
		event.worship_series_locked !== true ||
		! Number.isSafeInteger( id ) ||
		id < 1 ||
		! Number.isSafeInteger( revision ) ||
		revision < 1 ||
		event.status === 'trash'
	) {
		return null;
	}
	return { id, revision };
}

/**
 * Only an explicit edit-context restore permission enables the operation.
 * @param {Object} event Staff edit-context event.
 * @return {Object|null} Restore identity.
 */
export function occurrenceRestoreIdentity( event ) {
	const id = Number( event.id );
	const revision = Number( event.worship_series?.revision );
	if (
		event.worship_series_managed !== true ||
		event.worship_occurrence_restorable !== true ||
		event.status !== 'trash' ||
		! Number.isSafeInteger( id ) ||
		id < 1 ||
		! Number.isSafeInteger( revision ) ||
		revision < 1
	) {
		return null;
	}
	return { id, revision };
}

/**
 * The server-provided bounded slot list is the only navigation source.
 * @param {Object} event Staff edit-context event.
 * @return {Array} Valid series slots, or an empty array.
 */
export function managedSeriesDates( event ) {
	const slots = event.worship_series?.slots;
	if (
		event.worship_series_managed !== true ||
		! Array.isArray( slots ) ||
		slots.length < 1 ||
		slots.length > 100
	) {
		return [];
	}
	const seenIds = new Set();
	let previous = '';
	for ( const slot of slots ) {
		if (
			! slot ||
			! Number.isSafeInteger( slot.event_id ) ||
			slot.event_id < 1 ||
			seenIds.has( slot.event_id ) ||
			typeof slot.cancelled !== 'boolean' ||
			! /^\d{4}-\d{2}-\d{2}$/.test( slot.local_date ) ||
			slot.local_date <= previous
		) {
			return [];
		}
		seenIds.add( slot.event_id );
		previous = slot.local_date;
	}
	return slots;
}

function configureSeriesDates( panel, event, services ) {
	const section = panel.querySelector( '#iarf-cal-worship-series-dates' );
	if ( ! section ) {
		return;
	}
	const slots = managedSeriesDates( event );
	const list = section.querySelector( '[data-managed-date-list]' );
	const status = section.querySelector( '[data-managed-date-status]' );
	const enabled = slots.length > 0 && typeof services.inspect === 'function';
	section.hidden = ! enabled;
	list.replaceChildren();
	status.textContent = '';
	const buttons = [];
	const revise = section.querySelector( '[data-managed-series-revise]' );
	if ( revise ) {
		const available = enabled && typeof services.revise === 'function';
		revise.hidden = ! available;
		revise.disabled = ! available;
		revise.onclick = () => {
			try {
				services.revise();
			} catch ( error ) {
				status.textContent = error.message;
			}
		};
		if ( available ) {
			buttons.push( { button: revise, current: false } );
		}
	}
	if ( enabled ) {
		for ( const slot of slots ) {
			const item = document.createElement( 'li' );
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'iarf-cal-action-btn';
			const current = slot.event_id === Number( event.id );
			button.textContent =
				slot.local_date +
				( slot.cancelled ? ' · ' + __( 'Cancelled', 'iarf-network' ) : '' ) +
				( current ? ' · ' + __( 'Current', 'iarf-network' ) : '' );
			button.disabled = current;
			button.onclick = async () => {
				try {
					buttons.forEach( ( entry ) => {
						entry.button.disabled = true;
					} );
					status.textContent = __( 'Loading this occurrence…', 'iarf-network' );
					await services.inspect( slot.event_id );
				} catch ( error ) {
					status.textContent =
						error?.message || __( 'Could not load this date.', 'iarf-network' );
				} finally {
					buttons.forEach( ( entry ) => {
						entry.button.disabled = entry.current;
					} );
				}
			};
			buttons.push( { button, current } );
			item.append( button );
			list.append( item );
		}
	}
	return ( locked ) =>
		buttons.forEach( ( entry ) => {
			entry.button.disabled = locked || entry.current;
		} );
}

function configureRestore( panel, event, services, submit, lockDates ) {
	const section = panel.querySelector( '#iarf-cal-worship-restore' );
	if ( ! section ) {
		return false;
	}
	const identity = occurrenceRestoreIdentity( event );
	const confirm = section.querySelector(
		'[data-occurrence-restore-confirm]'
	);
	const button = section.querySelector( '[data-occurrence-restore-submit]' );
	const status = section.querySelector( '[data-occurrence-restore-status]' );
	const enabled = Boolean(
		identity && services.restore && services.restored
	);
	section.hidden = ! enabled;
	confirm.checked = false;
	confirm.disabled = false;
	button.disabled = true;
	status.textContent = '';
	let busy = false;
	let refreshRequired = false;
	confirm.onchange = () => {
		button.disabled =
			! enabled || ! confirm.checked || busy || refreshRequired;
	};
	button.onclick = async () => {
		if (
			! enabled ||
			! confirm.checked ||
			busy ||
			refreshRequired ||
			submit.disabled
		) {
			return;
		}
		busy = true;
		confirm.disabled = true;
		button.disabled = true;
		submit.disabled = true;
		lockDates?.( true );
		status.textContent = __( 'Restoring this date…', 'iarf-network' );
		try {
			const result = await services.restore(
				identity.id,
				identity.revision
			);
			if (
				result?.restored !== true ||
				Number( result.id ) !== identity.id
			) {
				throw new Error( __( 'The restoration could not be confirmed.', 'iarf-network' ) );
			}
			services.restored( result );
		} catch ( error ) {
			refreshRequired = true;
			confirm.checked = false;
			status.textContent =
				( error?.message ||
					__( 'The restoration could not be confirmed.', 'iarf-network' ) ) +
				' ' + __( 'Reopen this occurrence to inspect its current state before retrying.', 'iarf-network' );
		} finally {
			submit.disabled = false;
			busy = false;
			lockDates?.( false );
		}
	};
	return enabled;
}

function configureCancellation( panel, event, services, submit, lockDates ) {
	const section = panel.querySelector( '#iarf-cal-worship-cancellation' );
	if ( ! section ) {
		return;
	}
	const identity = occurrenceCancellationIdentity( event );
	const confirm = section.querySelector( '[data-occurrence-cancel-confirm]' );
	const button = section.querySelector( '[data-occurrence-cancel-submit]' );
	const status = section.querySelector( '[data-occurrence-cancel-status]' );
	const enabled = Boolean(
		identity && services.cancel && services.cancelled
	);
	section.hidden = ! enabled;
	confirm.checked = false;
	confirm.disabled = false;
	button.disabled = true;
	status.textContent = '';
	let busy = false;
	let refreshRequired = false;
	confirm.onchange = () => {
		button.disabled =
			! confirm.checked || ! enabled || busy || refreshRequired;
	};
	button.onclick = async () => {
		if (
			! enabled ||
			! confirm.checked ||
			busy ||
			refreshRequired ||
			submit.disabled
		) {
			return;
		}
		busy = true;
		confirm.disabled = true;
		button.disabled = true;
		submit.disabled = true;
		lockDates?.( true );
		status.textContent = __( 'Cancelling this date…', 'iarf-network' );
		try {
			const result = await services.cancel(
				identity.id,
				identity.revision
			);
			if (
				result?.cancelled !== true ||
				Number( result.id ) !== identity.id
			) {
				throw new Error( __( 'The cancellation could not be confirmed.', 'iarf-network' ) );
			}
			services.cancelled( result );
		} catch ( error ) {
			status.textContent =
				( error?.message ||
					__( 'The cancellation could not be confirmed.', 'iarf-network' ) ) +
				' ' + __( 'Close and reopen the occurrence to check its current state before retrying.', 'iarf-network' );
			// A stale revision or an uncertain cancellation needs a fresh read.
			refreshRequired = true;
			confirm.checked = false;
			confirm.disabled = true;
			button.disabled = true;
		} finally {
			submit.disabled = false;
			busy = false;
			lockDates?.( false );
		}
	};
	return ( locked ) => {
		confirm.disabled = locked || refreshRequired;
		button.disabled =
			locked || refreshRequired || ! enabled || ! confirm.checked || busy;
	};
}

/**
 * Separate form: do not repurpose the generic full-series payload.
 * @param {HTMLElement} modal    Event dialog.
 * @param {Object}      event    Event data.
 * @param {string}      mode     Editor mode.
 * @param {Object}      services Save and dialog callbacks.
 */
export function showOccurrenceEditor( modal, event, mode, services ) {
	const panel = modal.querySelector( '#iarf-cal-worship-occurrence-panel' );
	const form = panel.querySelector( '#iarf-cal-worship-occurrence-form' );
	const unavailable = panel.querySelector(
		'#iarf-cal-worship-occurrence-unavailable'
	);
	const close = panel.querySelector( '#iarf-cal-worship-occurrence-close' );
	const status = panel.querySelector( '#iarf-cal-worship-occurrence-status' );
	const submit = form.querySelector( 'button[type="submit"]' );
	const fields = [ 'title', 'start_date', 'end_date', 'event_timezone' ];
	const initial = occurrenceValues( event );
	initial.title = services.decodeTitle( initial.title );
	const ready =
		mode === 'occurrence' &&
		fields.every( ( field ) => Boolean( initial[ field ] ) );
	panel.hidden = false;
	form.hidden = ! ready;
	form.style.display = ready ? '' : 'none';
	unavailable.hidden = ready;
	close.hidden = ready;
	close.style.display = ready ? 'none' : '';
	status.textContent = '';
	submit.disabled = false;
	for ( const field of fields ) {
		form.elements.namedItem( field ).value = initial[ field ];
	}
	const constraints = occurrenceConstraints( event );
	const start = form.elements.namedItem( 'start_date' );
	const end = form.elements.namedItem( 'end_date' );
	const zone = form.elements.namedItem( 'event_timezone' );
	start.readOnly = constraints.registered;
	end.readOnly = constraints.registered;
	zone.readOnly = constraints.registered || constraints.managed;
	start.min = constraints.managed ? constraints.date + 'T00:00:00' : '';
	start.max = constraints.managed ? constraints.date + 'T23:59:59' : '';
	const constraintNote = panel.querySelector(
		'#iarf-cal-worship-occurrence-constraints'
	);
	if ( constraintNote ) {
		constraintNote.textContent = '';
		if ( constraints.registered ) {
			constraintNote.textContent =
				__( 'This occurrence has a registration deadline. Only its title can be corrected here.', 'iarf-network' );
		} else if ( constraints.managed ) {
			constraintNote.textContent =
				__( 'The original local date and service time zone identify this managed occurrence. You can correct its times, but cannot move its start to another date or zone.', 'iarf-network' );
		}
		constraintNote.hidden = ! constraintNote.textContent;
	}
	for ( const button of panel.querySelectorAll(
		'[data-worship-occurrence-cancel]'
	) ) {
		button.onclick = () => services.close();
	}
	const lockDates = configureSeriesDates( panel, event, services );
	const restoreAvailable = configureRestore(
		panel,
		event,
		services,
		submit,
		lockDates
	);
	const lockCancellation = configureCancellation(
		panel,
		event,
		services,
		submit,
		lockDates
	);
	if ( restoreAvailable ) {
		unavailable.hidden = true;
	}
	// Reassign rather than accumulate handlers each time a date is opened.
	form.onsubmit = async ( eventSubmit ) => {
		eventSubmit.preventDefault();
		if ( ! ready || submit.disabled || ! form.reportValidity() ) {
			return;
		}
		const current = Object.fromEntries(
			fields.map( ( field ) => [
				field,
				form.elements.namedItem( field ).value,
			] )
		);
		if (
			constraints.managed &&
			( current.start_date.slice( 0, 10 ) !== constraints.date ||
				current.event_timezone !== initial.event_timezone )
		) {
			status.textContent =
				__( 'Keep the original managed date and time zone.', 'iarf-network' );
			return;
		}
		const body = occurrencePatch( initial, current );
		if (
			constraints.registered &&
			[ 'start_date', 'end_date', 'event_timezone' ].some( ( key ) =>
				Object.hasOwn( body, key )
			)
		) {
			status.textContent =
				__( 'The registration deadline prevents schedule changes.', 'iarf-network' );
			return;
		}
		if ( Object.keys( body ).length === 1 ) {
			status.textContent = __( 'No changes to save.', 'iarf-network' );
			return;
		}
		submit.disabled = true;
		lockCancellation?.( true );
		lockDates?.( true );
		status.textContent = __( 'Saving this occurrence…', 'iarf-network' );
		try {
			const result = await services.save( event.id, body );
			if ( ! result?.id ) {
				throw new Error( __( 'The save could not be confirmed.', 'iarf-network' ) );
			}
			services.saved();
		} catch ( error ) {
			status.textContent =
				error?.message || __( 'Could not save this occurrence.', 'iarf-network' );
		} finally {
			submit.disabled = false;
			lockCancellation?.( false );
			lockDates?.( false );
		}
	};
}
