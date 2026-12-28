/**
 * Handles all REST API communication.
 */

import { __ } from './i18n';

function getConfig() {
	return window.iarf_cal_admin_data || window.iarf_cal_data || {};
}

/**
 * A REST URL with the language flags the Network app sends (TR-69).
 *
 * `_locale=user` answers a signed-in member in their account language; on a
 * page whose language differs from the site's, `_iarf_locale=<page locale>`
 * answers everyone else in the page's language. Network drops both before a
 * route reads its parameters.
 * @param {string} url    Absolute REST URL, possibly with a query.
 * @param {Object} config Calendar settings with `wp_locale` and `site_locale`.
 * @return {string} The URL with the flags set.
 */
export function withRestLocale( url, config = getConfig() ) {
	const target = new URL( url, window.location.origin );
	target.searchParams.set( '_locale', 'user' );
	const page = config.wp_locale;
	if (
		typeof page === 'string' &&
		typeof config.site_locale === 'string' &&
		/^[A-Za-z0-9_]+$/.test( page ) &&
		page !== config.site_locale
	) {
		target.searchParams.set( '_iarf_locale', page );
	}
	return target.toString();
}

/**
 * Fetches data from the REST API.
 * @param {string} endpoint The API endpoint to call.
 * @param {Object} options  Fetch options (method, body, etc.).
 * @return {Promise<any>} A promise that resolves with the JSON response.
 */
async function apiFetch( endpoint, options = {} ) {
	const { rest_url, rest_nonce } = getConfig();
	if ( ! rest_url || ! rest_nonce ) {
		throw new Error(
			__(
				'API data is not available. Check localization.',
				'iarf-network'
			)
		);
	}

	const headers = {
		'Content-Type': 'application/json',
		'X-WP-Nonce': rest_nonce,
		...options.headers,
	};

	const response = await fetch( withRestLocale( `${ rest_url }${ endpoint }` ), {
		...options,
		headers,
	} );

	if ( ! response.ok ) {
		const errorData = await response.json().catch( () => ( {} ) );
		throw new Error(
			errorData.message || __( 'An API error occurred.', 'iarf-network' )
		);
	}

	// Handle responses that might not have a body (e.g., 204 No Content)
	const contentType = response.headers.get( 'content-type' );
	if ( contentType && contentType.indexOf( 'application/json' ) !== -1 ) {
		return response.json();
	}
	return {};
}

function buildQueryParams( params = {} ) {
	const searchParams = new URLSearchParams();

	Object.entries( params ).forEach( ( [ key, value ] ) => {
		if ( Array.isArray( value ) ) {
			if ( value.length > 0 ) {
				searchParams.set( key, value.join( ',' ) );
			}
			return;
		}

		if ( value === undefined || value === null || value === '' ) {
			return;
		}

		searchParams.set( key, value );
	} );

	return searchParams.toString();
}

// Event endpoints
export const getEvents = ( filters, options = {} ) =>
	apiFetch( `events?${ buildQueryParams( filters ) }`, {
		signal: options.signal,
	} );
export const getEvent = ( id, context = 'view' ) =>
	apiFetch( `events/${ id }?context=${ context }` );
// The events the signed-in person may load as a template, optionally filtered by title words.
export const getEventTemplates = ( search = '' ) =>
	apiFetch( `events/templates?${ buildQueryParams( { search } ) }` );
export const createEvent = ( data ) =>
	apiFetch( 'events?_minimal=true', {
		method: 'POST',
		body: JSON.stringify( data ),
	} );
export const updateEvent = ( id, data ) =>
	apiFetch( `events/${ id }?_minimal=true`, {
		method: 'PUT',
		body: JSON.stringify( data ),
	} );
export const deleteEvent = (
	id,
	reason = '',
	deleteSeries = false,
	force = false
) => {
	const params = new URLSearchParams();
	// Always sent: an absent force would take the route's default.
	params.append( 'force', force ? 'true' : 'false' );
	if ( reason ) {
		params.append( 'reason', reason );
	}
	if ( deleteSeries ) {
		params.append( 'delete_series', 'true' );
	}

	return apiFetch( `events/${ id }?${ params.toString() }`, {
		method: 'DELETE',
	} );
};

/**
 * Cancel one managed occurrence with the current staff-read series revision.
 * @param {number} id       Native event ID.
 * @param {number} revision Current managed series revision.
 * @return {Promise<Object>} Cancellation receipt.
 */
export function cancelWorshipOccurrence( id, revision ) {
	if (
		! Number.isSafeInteger( id ) ||
		id < 1 ||
		! Number.isSafeInteger( revision ) ||
		revision < 1
	) {
		throw new Error(
			__( 'Reload the occurrence before cancelling it.', 'iarf-network' )
		);
	}
	const params = new URLSearchParams( {
		force: 'true',
		worship_series_revision: String( revision ),
	} );
	return apiFetch( 'events/' + id + '?' + params.toString(), {
		method: 'DELETE',
	} );
}

/**
 * Restore a single retained cancelled record using its current series revision.
 * @param {number} id       Native event ID.
 * @param {number} revision Current managed series revision.
 * @return {Promise<Object>} Restore receipt.
 */
export function restoreWorshipOccurrence( id, revision ) {
	if (
		! Number.isSafeInteger( id ) ||
		id < 1 ||
		! Number.isSafeInteger( revision ) ||
		revision < 1
	) {
		throw new Error(
			__( 'Reload the occurrence before restoring it.', 'iarf-network' )
		);
	}
	return updateEvent( id, {
		recurrence_scope: 'restore_occurrence',
		worship_series_revision: revision,
	} );
}

export async function setEventSaved( id, currentlySaved ) {
	const { saved_event_url: savedEventUrl, rest_nonce: restNonce } =
		getConfig();
	if ( ! savedEventUrl || ! restNonce ) {
		throw new Error(
			__( 'Personal calendar data is not available.', 'iarf-network' )
		);
	}
	const response = await fetch( withRestLocale( `${ savedEventUrl }${ Number( id ) }` ), {
		method: currentlySaved ? 'DELETE' : 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': restNonce,
		},
	} );
	if ( ! response.ok ) {
		const errorData = await response.json().catch( () => ( {} ) );
		throw new Error(
			errorData.message ||
				__(
					'The event could not be added to My Calendar.',
					'iarf-network'
				)
		);
	}
	return response.json();
}

// Replies: is the reader coming? The address is the Network's, not the calendar's own.
async function attendanceFetch( id, method = 'GET', body = undefined ) {
	const { attendance_url: attendanceUrl, rest_nonce: restNonce } =
		getConfig();
	const response = await fetch(
		withRestLocale( `${ attendanceUrl }${ Number( id ) }` ),
		{
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': restNonce,
			},
			body: body && JSON.stringify( body ),
		}
	);
	const answer = await response.json().catch( () => ( {} ) );
	if ( ! response.ok ) {
		throw new Error(
			answer.message || __( 'Your answer was not saved.', 'iarf-network' )
		);
	}
	return answer;
}
export const getAttendance = ( id ) => attendanceFetch( id );
export const saveAttendance = ( id, answer, startAt ) =>
	attendanceFetch( id, 'PUT', { answer, start_at: startAt } );
export const removeAttendance = ( id ) => attendanceFetch( id, 'DELETE' );

// User & Group endpoints
/**
 * Uploads a picture for an event form. The server keeps it in protected storage until an
 * event that uses it is public, so the browser sends the file as multipart data, without a
 * JSON content type.
 * @param {File} file The picture chosen in the form.
 * @return {Promise<{attachment_id: number, width: number, height: number, mime_type: string}>}
 */
export async function uploadEventPicture( file ) {
	const { rest_url, rest_nonce } = getConfig();
	if ( ! rest_url || ! rest_nonce ) {
		throw new Error(
			__(
				'API data is not available. Check localization.',
				'iarf-network'
			)
		);
	}

	const body = new FormData();
	body.append( 'picture', file );
	const response = await fetch(
		withRestLocale( `${ rest_url }event-picture` ),
		{
			method: 'POST',
			headers: { 'X-WP-Nonce': rest_nonce },
			body,
		}
	);
	const data = await response.json().catch( () => ( {} ) );
	if ( ! response.ok ) {
		throw new Error(
			data.message || __( 'An API error occurred.', 'iarf-network' )
		);
	}
	return data;
}

export const searchUsers = ( term ) =>
	apiFetch( `users/search?search=${ encodeURIComponent( term ) }` );
export const getGroups = () => apiFetch( 'groups' );

// Taxonomy endpoints
export const getCategories = () => apiFetch( 'categories' );
export const createCategory = ( name, kind = '' ) =>
	apiFetch( 'categories', {
		method: 'POST',
		body: JSON.stringify( { category_name: name, kind } ),
	} );
export const updateCategory = ( id, name, kind ) =>
	apiFetch( `categories/${ id }`, {
		method: 'PUT',
		body: JSON.stringify(
			kind === undefined
				? { category_name: name }
				: { category_name: name, kind }
		),
	} );
export const deleteCategory = ( id ) =>
	apiFetch( `categories/${ id }`, { method: 'DELETE' } );
export const reorderCategories = ( ids ) =>
	apiFetch( 'categories/reorder', {
		method: 'POST',
		body: JSON.stringify( { items: ids } ),
	} );

export const getOrganisers = () => apiFetch( 'organisers' );
export const createOrganiser = ( name, type ) =>
	apiFetch( 'organisers', {
		method: 'POST',
		body: JSON.stringify( { organiser_name: name, organiser_type: type } ),
	} );
export const updateOrganiser = ( id, name ) =>
	apiFetch( `organisers/${ id }`, {
		method: 'PUT',
		body: JSON.stringify( { organiser_name: name } ),
	} );
export const deleteOrganiser = ( id ) =>
	apiFetch( `organisers/${ id }`, { method: 'DELETE' } );
export const reorderOrganisers = ( ids ) =>
	apiFetch( 'organisers/reorder', {
		method: 'POST',
		body: JSON.stringify( { items: ids } ),
	} );

// Organiser Types
export const getOrganiserTypes = () => apiFetch( 'organiser-types' );
export const createOrganiserType = ( name ) =>
	apiFetch( 'organiser-types', {
		method: 'POST',
		body: JSON.stringify( { name } ),
	} );
export const updateOrganiserType = ( id, name ) =>
	apiFetch( `organiser-types/${ id }`, {
		method: 'PUT',
		body: JSON.stringify( { name } ),
	} );
export const deleteOrganiserType = ( id ) =>
	apiFetch( `organiser-types/${ id }`, { method: 'DELETE' } );

// Widgets
export const createWidget = ( data ) =>
	apiFetch( 'widgets', { method: 'POST', body: JSON.stringify( data ) } );
export const deleteWidget = ( id ) =>
	apiFetch( `widgets/${ id }`, { method: 'DELETE' } );

// Subscription/Notification endpoints
export const createSubscription = ( data ) =>
	apiFetch( 'subscriptions', {
		method: 'POST',
		body: JSON.stringify( data ),
	} );
export const createReminderSubscription = ( data ) =>
	apiFetch( 'reminders', { method: 'POST', body: JSON.stringify( data ) } );
export const createNotification = ( eventId, data ) =>
	apiFetch( `events/${ eventId }/notifications`, {
		method: 'POST',
		body: JSON.stringify( data ),
	} );
export const deleteSubscriber = ( id ) =>
	apiFetch( `subscriptions/${ id }`, { method: 'DELETE' } );
