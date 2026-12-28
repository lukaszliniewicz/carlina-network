/**
 * Utility functions.
 */

import { __, _nx } from './i18n';
import state from './state';

/**
 * Decodes HTML entities from a string.
 * @param {string} encodedString The string to decode.
 * @return {string} The decoded string.
 */
export function decodeEntities( encodedString ) {
	if ( typeof encodedString !== 'string' ) {
		return encodedString;
	}
	try {
		const textarea = document.createElement( 'textarea' );
		textarea.innerHTML = encodedString;
		return textarea.value;
	} catch {
		return encodedString;
	}
}

/**
 * Debounces a function to limit how often it can run.
 * @param {Function} func      The function to debounce.
 * @param {number}   wait      The debounce delay in milliseconds.
 * @param {boolean}  immediate Whether to invoke the function immediately.
 * @return {Function} The debounced function.
 */
export function debounce( func, wait, immediate ) {
	let timeout;
	return function () {
		const context = this,
			args = arguments;
		const later = function () {
			timeout = null;
			if ( ! immediate ) {
				func.apply( context, args );
			}
		};
		const callNow = immediate && ! timeout;
		clearTimeout( timeout );
		timeout = setTimeout( later, wait );
		if ( callNow ) {
			func.apply( context, args );
		}
	};
}

/**
 * Escapes HTML special characters in a string.
 * @param {string} unsafe The string to escape.
 * @return {string} The escaped string.
 */
export function escapeHtml( unsafe ) {
	if ( typeof unsafe !== 'string' ) {
		if ( unsafe === null || typeof unsafe === 'undefined' ) {
			return '';
		}
		unsafe = String( unsafe );
	}
	return unsafe
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /'/g, '&#039;' );
}

/**
 * Returns whether an event is currently saved in the Network workspace.
 * @param {number|string} eventId Calendar event ID.
 * @return {boolean} Saved state for the current actor.
 */
export function isSavedEvent( eventId ) {
	const ids = Array.isArray( window.iarf_cal_data?.saved_event_ids )
		? window.iarf_cal_data.saved_event_ids
		: [];
	return ids.some( ( id ) => String( id ) === String( eventId ) );
}

/**
 * Render an actor-scoped save button without adding requests per card.
 * @param {number|string} eventId     Calendar event ID.
 * @param {string}        extraClass  Optional presentation classes.
 * @param {boolean}       includeText Whether to include a visible text label.
 * @return {string} Safe button HTML, or an empty string for guests.
 */
export function renderSaveEventButton(
	eventId,
	extraClass = '',
	includeText = true
) {
	if (
		! window.iarf_cal_data?.is_logged_in ||
		! window.iarf_cal_data?.saved_event_url
	) {
		return '';
	}
	const saved = isSavedEvent( eventId );
	const label = saved
		? __( 'Saved to My Calendar', 'iarf-network' )
		: __( 'Save to My Calendar', 'iarf-network' );
	const text = includeText
		? `<span class="iarf-cal-save-label">${
				saved
					? __( 'Saved', 'iarf-network' )
					: __( 'Save', 'iarf-network' )
			}</span>`
		: '';
	return `<button type="button" class="iarf-cal-save-btn ${ saved ? 'is-saved' : '' } ${ escapeHtml(
		extraClass
	) }" data-event-id="${ Number( eventId ) }" aria-pressed="${
		saved ? 'true' : 'false'
	}" title="${ label }"><span class="iarf-cal-icon iarf-cal-icon--bookmark" aria-hidden="true"></span>${ text }</button>`;
}

/**
 * The sign-in page, with a return to the page the visitor is on.
 * @return {string} Sign-in address, or an empty string when the site has none.
 */
export function signInUrlForThisPage() {
	const loginUrl = normalizeSafeUrl( window.iarf_cal_data?.login_url );
	if ( ! loginUrl ) {
		return '';
	}
	const url = new URL( loginUrl, window.location.href );
	url.searchParams.set( 'redirect_to', window.location.href );
	return url.href;
}

/**
 * Sign-in link for a visitor who is not signed in, in place of a reminder control.
 * @param {string}      extraClass Extra class names for the link.
 * @param {string|null} label      The words on the member's button, or an empty string where that button is only an
 *                                 icon. Without a label the link says what signing in is for.
 * @return {string} Link HTML, or an empty string when the site has no sign-in page.
 */
export function renderSignInForRemindersLink( extraClass = '', label = null ) {
	const href = signInUrlForThisPage();
	if ( ! href ) {
		return '';
	}
	const purpose = __( 'Sign in to get reminders', 'iarf-network' );
	const hint = label === null ? '' : ` title="${ escapeHtml( purpose ) }"`;
	const name = label === '' ? ` aria-label="${ escapeHtml( purpose ) }"` : '';
	return `<a class="iarf-cal-signin-reminders ${ escapeHtml( extraClass ) }" href="${ escapeHtml(
		href
	) }"${ hint }${ name }><span class="iarf-cal-icon iarf-cal-icon--bell" aria-hidden="true"></span> ${ escapeHtml( label ?? purpose ) }</a>`;
}

/**
 * A reminder control: the member's button for a signed-in member, the sign-in link for anyone else.
 * @param {string}      memberButtonHtml Button HTML for a signed-in member.
 * @param {string}      linkClass        Extra class names for the sign-in link.
 * @param {string|null} label            Words on the link, see renderSignInForRemindersLink().
 * @return {string} Control HTML.
 */
export function renderReminderControl( memberButtonHtml, linkClass = '', label = null ) {
	return window.iarf_cal_data?.is_logged_in
		? memberButtonHtml
		: renderSignInForRemindersLink( linkClass, label );
}

/**
 * Synchronize saved-event state across duplicate cards, lists, and modals.
 * @param {number|string} eventId Calendar event ID.
 * @param {boolean}       saved   New saved state.
 */
export function updateSavedEventState( eventId, saved ) {
	const current = Array.isArray( window.iarf_cal_data?.saved_event_ids )
		? window.iarf_cal_data.saved_event_ids.map( Number ).filter( Boolean )
		: [];
	const numericId = Number( eventId );
	const next = saved
		? [ ...new Set( [ ...current, numericId ] ) ]
		: current.filter( ( id ) => id !== numericId );
	window.iarf_cal_data.saved_event_ids = next;

	document
		.querySelectorAll(
			`.iarf-cal-save-btn[data-event-id="${ numericId }"]`
		)
		.forEach( ( button ) => {
			button.classList.toggle( 'is-saved', saved );
			button.setAttribute( 'aria-pressed', saved ? 'true' : 'false' );
			button.title = saved
				? __( 'Saved to My Calendar', 'iarf-network' )
				: __( 'Save to My Calendar', 'iarf-network' );
			const label = button.querySelector( '.iarf-cal-save-label' );
			if ( label ) {
				label.textContent = saved
					? __( 'Saved', 'iarf-network' )
					: __( 'Save', 'iarf-network' );
			}
		} );
}

/**
 * Selects a prepared event image variant, falling back to legacy image_url data.
 * @param {Object} event   Event data.
 * @param {string} variant Preferred variant key.
 * @return {Object|null} Image data.
 */
export function getEventImageVariant( event, variant = 'card' ) {
	if ( ! event ) {
		return null;
	}

	const imageSizes =
		event.image_sizes && typeof event.image_sizes === 'object'
			? event.image_sizes
			: {};
	const selected =
		imageSizes[ variant ] ||
		imageSizes.card ||
		imageSizes.hero ||
		imageSizes.list;

	if ( selected && selected.url ) {
		return selected;
	}

	if ( event.image_url ) {
		return {
			url: event.image_url,
			width: event.image_width,
			height: event.image_height,
		};
	}

	return null;
}

/**
 * Renders an event image using the prepared image variant contract.
 * Card/list renderers intentionally use a right-sized src without srcset to
 * avoid high-DPR browsers pulling large cover images into small cards.
 *
 * @param {Object} event   Event data.
 * @param {string} variant Image variant key.
 * @param {string} alt     Image alt text.
 * @param {Object} options Rendering options.
 * @return {string} Image markup.
 */
export function renderEventImage(
	event,
	variant = 'card',
	alt = '',
	options = {}
) {
	const image = getEventImageVariant( event, variant );
	if ( ! image || ! image.url ) {
		return '';
	}

	const attrs = [
		`src="${ escapeHtml( image.url ) }"`,
		`alt="${ escapeHtml( alt ) }"`,
		'decoding="async"',
	];

	if ( options.className ) {
		attrs.push( `class="${ escapeHtml( options.className ) }"` );
	}

	if ( options.loading !== false ) {
		attrs.push( `loading="${ escapeHtml( options.loading || 'lazy' ) }"` );
	}

	if ( image.width ) {
		attrs.push( `width="${ Number( image.width ) }"` );
	}

	if ( image.height ) {
		attrs.push( `height="${ Number( image.height ) }"` );
	}

	if ( options.fetchPriority ) {
		attrs.push(
			`fetchpriority="${ escapeHtml( options.fetchPriority ) }"`
		);
	}

	if ( options.style ) {
		attrs.push( `style="${ escapeHtml( options.style ) }"` );
	}

	if ( options.useSrcset && image.srcset ) {
		attrs.push( `srcset="${ escapeHtml( image.srcset ) }"` );
		if ( image.sizes ) {
			attrs.push( `sizes="${ escapeHtml( image.sizes ) }"` );
		}
	}

	return `<img ${ attrs.join( ' ' ) }>`;
}

/**
 * Normalizes an array or comma-separated string into unique, trimmed names.
 * @param {string|string[]} value Value to normalize.
 * @return {string[]} Normalized values.
 */
export function normalizeSeparatedList( value ) {
	const rawItems = Array.isArray( value ) ? value : [ value ];
	const normalized = [];

	rawItems.forEach( ( item ) => {
		String( decodeEntities( item ) || '' )
			.split( ',' )
			.forEach( ( part ) => {
				const name = part.trim();
				if ( name && ! normalized.includes( name ) ) {
					normalized.push( name );
				}
			} );
	} );

	return normalized;
}

const legacyImagePositions = {
	'left top': '0% 0%',
	'center top': '50% 0%',
	'right top': '100% 0%',
	'left center': '0% 50%',
	'center center': '50% 50%',
	'right center': '100% 50%',
	'left bottom': '0% 100%',
	'center bottom': '50% 100%',
	'right bottom': '100% 100%',
};

/**
 * Normalizes a CSS object-position value for event cover images.
 * @param {string} position Stored image position.
 * @return {string} CSS-safe percentage position.
 */
export function normalizeImagePosition( position ) {
	if ( typeof position !== 'string' ) {
		return '50% 50%';
	}

	const trimmed = position.trim().toLowerCase();
	if ( legacyImagePositions[ trimmed ] ) {
		return legacyImagePositions[ trimmed ];
	}

	const match = trimmed.match(
		/^(\d{1,3}(?:\.\d+)?)%\s+(\d{1,3}(?:\.\d+)?)%$/
	);
	if ( ! match ) {
		return '50% 50%';
	}

	const x = Math.max( 0, Math.min( 100, parseFloat( match[ 1 ] ) ) );
	const y = Math.max( 0, Math.min( 100, parseFloat( match[ 2 ] ) ) );

	return `${ Math.round( x ) }% ${ Math.round( y ) }%`;
}

/**
 * Extracts the vertical cover focus percentage from an object-position value.
 * @param {string} position Stored image position.
 * @return {number} Vertical focus percentage.
 */
export function getImagePositionY( position ) {
	const normalized = normalizeImagePosition( position );
	const match = normalized.match( /\s(\d{1,3})%$/ );

	return match ? parseInt( match[ 1 ], 10 ) : 50;
}

/**
 * Normalizes a URL and allows only protocols that are safe for user-triggered navigation.
 * @param {string} url The URL to validate.
 * @return {string} A normalized URL, or an empty string when unsafe.
 */
export function normalizeSafeUrl( url ) {
	if ( typeof url !== 'string' ) {
		return '';
	}

	const trimmedUrl = url.trim();
	if ( ! trimmedUrl ) {
		return '';
	}

	try {
		const parsedUrl = new URL( trimmedUrl, window.location.origin );
		if (
			[ 'http:', 'https:', 'mailto:', 'tel:' ].includes(
				parsedUrl.protocol
			)
		) {
			return parsedUrl.href;
		}
	} catch {
		return '';
	}

	return '';
}

/**
 * Normalizes REST/API truthy flags that may arrive as booleans, numbers, or strings.
 * @param {*} value Value to check.
 * @return {boolean} Whether the value represents an enabled flag.
 */
export function isEnabledFlag( value ) {
	return value === true || String( value ) === '1';
}

/**
 * Compares identifiers that may arrive as strings or numbers.
 * @param {*} left  First identifier.
 * @param {*} right Second identifier.
 * @return {boolean} Whether both identifiers represent the same value.
 */
export function isSameId( left, right ) {
	return String( left ) === String( right );
}

/**
 * Allows a small, presentation-oriented subset of HTML for event descriptions.
 * @param {string} html HTML to sanitize.
 * @return {string} Sanitized HTML.
 */
export function sanitizeHtml( html ) {
	if ( typeof html !== 'string' || ! html ) {
		return '';
	}

	const template = document.createElement( 'template' );
	template.innerHTML = html;
	const allowedTags = new Set( [
		'A',
		'ABBR',
		'B',
		'BLOCKQUOTE',
		'BR',
		'CITE',
		'CODE',
		'DEL',
		'DIV',
		'EM',
		'H3',
		'H4',
		'H5',
		'H6',
		'HR',
		'I',
		'IMG',
		'LI',
		'OL',
		'P',
		'PRE',
		'S',
		'SPAN',
		'STRONG',
		'SUB',
		'SUP',
		'TABLE',
		'TBODY',
		'TD',
		'TFOOT',
		'TH',
		'THEAD',
		'TR',
		'U',
		'UL',
	] );
	const globalAttributes = new Set( [ 'class', 'title' ] );
	const tagAttributes = {
		A: new Set( [ 'href', 'target', 'rel' ] ),
		IMG: new Set( [ 'src', 'alt', 'width', 'height', 'loading' ] ),
		TD: new Set( [ 'colspan', 'rowspan' ] ),
		TH: new Set( [ 'colspan', 'rowspan', 'scope' ] ),
	};

	const sanitizeNode = ( node ) => {
		if ( node.nodeType !== 1 ) {
			return;
		}

		if ( ! allowedTags.has( node.tagName ) ) {
			node.replaceWith(
				document.createTextNode( node.textContent || '' )
			);
			return;
		}

		Array.from( node.attributes ).forEach( ( attribute ) => {
			const name = attribute.name.toLowerCase();
			const allowedForTag = tagAttributes[ node.tagName ];
			const isAllowed =
				globalAttributes.has( name ) ||
				( allowedForTag && allowedForTag.has( name ) );

			if ( name.startsWith( 'on' ) || name === 'style' || ! isAllowed ) {
				node.removeAttribute( attribute.name );
				return;
			}

			if ( name === 'href' || name === 'src' ) {
				const safeUrl = normalizeSafeUrl( attribute.value );
				if ( ! safeUrl ) {
					node.removeAttribute( attribute.name );
				} else {
					node.setAttribute( attribute.name, safeUrl );
				}
			}
		} );

		if (
			node.tagName === 'A' &&
			node.getAttribute( 'target' ) === '_blank'
		) {
			node.setAttribute( 'rel', 'noopener noreferrer' );
		}

		Array.from( node.childNodes ).forEach( sanitizeNode );
	};

	Array.from( template.content.childNodes ).forEach( sanitizeNode );
	return template.innerHTML;
}

/**
 * Extracts a YouTube video ID from various URL formats.
 * @param {string} url The YouTube URL.
 * @return {string|null} The video ID or null if not found.
 */
export function getYouTubeId( url ) {
	if ( typeof url !== 'string' ) {
		return null;
	}
	const pattern =
		/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/;
	const match = url.match( pattern );
	return match ? match[ 1 ] : null;
}

/**
 * Shortens a stored HTML description to plain text for a card.
 *
 * The description is read as HTML, but never decoded first: decoding turned entity-encoded markup
 * into live markup. The text is shortened at a word and escaped, because the callers insert it into
 * innerHTML.
 *
 * @param {string} text   Stored description, which may hold HTML.
 * @param {number} length Maximum length of the text before the ellipsis.
 * @return {string} Escaped text, ready to insert as HTML.
 */
export function truncateText( text, length = 200 ) {
	if ( typeof text !== 'string' || ! text ) {
		return '';
	}

	const parsed = new window.DOMParser().parseFromString( text, 'text/html' );
	const plainText = parsed.body.textContent || '';

	if ( plainText.length <= length ) {
		return escapeHtml( plainText );
	}

	let truncated = plainText.substring( 0, length );
	const lastSpace = truncated.lastIndexOf( ' ' );
	if ( lastSpace > 0 ) {
		truncated = truncated.substring( 0, lastSpace );
	}
	return escapeHtml( truncated + '...' );
}

/**
 * Formats a contributor role label in singular or plural form.
 * @param {string} role  Stored role slug.
 * @param {number} count Number of people holding the role.
 * @return {string} Translated role label.
 */
export function formatContributorRole( role, count = 1 ) {
	const entered = typeof role === 'string' ? role.trim() : '';
	const normalized = entered.toLowerCase();
	switch ( normalized ) {
		case 'instructor':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Instructor',
				'Instructors',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'assistant':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Assistant',
				'Assistants',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'leader':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Leader',
				'Leaders',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'speaker':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Speaker',
				'Speakers',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'host':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Host',
				'Hosts',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'guest':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Guest',
				'Guests',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'facilitator':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Facilitator',
				'Facilitators',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		case 'moderator':
			/* translators: Role of a person listed on a calendar event; plural form used for several people. */
			return _nx(
				'Moderator',
				'Moderators',
				count,
				'calendar contributor role',
				'iarf-network'
			);
		default:
			if ( ! normalized ) {
				/* translators: Generic role for a person listed on a calendar event; plural form used for several people. */
				return _nx(
					'Contributor',
					'Contributors',
					count,
					'calendar contributor role',
					'iarf-network'
				);
			}
			// Unknown roles keep the label the organiser entered. English adds a
			// plural "s" as before; other languages cannot guess their inflection.
			return formatUntranslatedRole( entered, count );
	}
}

/**
 * Title-cases an unknown contributor role without translating it.
 * @param {string} role  Role as entered.
 * @param {number} count Number of people holding the role.
 * @return {string} Display label.
 */
function formatUntranslatedRole( role, count ) {
	const label = role.charAt( 0 ).toUpperCase() + role.slice( 1 );
	const primarySubtag = String( state.locale || 'en-US' )
		.split( /[-_]/ )[ 0 ]
		.toLowerCase();
	if ( count > 1 && primarySubtag === 'en' ) {
		return `${ label }s`;
	}
	return label;
}

export function getContributorSummary( contributors, limit = 2 ) {
	const people = Array.isArray( contributors )
		? contributors.filter( ( contributor ) => contributor?.name )
		: [];
	if ( people.length === 0 ) {
		return null;
	}
	const primaryRole = people[ 0 ].role || 'instructor';
	const names = people
		.slice( 0, limit )
		.map( ( contributor ) => contributor.name );
	if ( people.length > limit ) {
		names.push( `+${ people.length - limit }` );
	}
	return {
		label: formatContributorRole( primaryRole, people.length ),
		names,
	};
}
