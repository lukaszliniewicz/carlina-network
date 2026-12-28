/**
 * UI components like modals and toasts.
 */

import { __ } from './i18n';

const dialogSessions = new WeakMap();
const dialogBaselines = new WeakMap();
let dialogTitleId = 0;

function visibleDialogControls( modal ) {
	return Array.from(
		modal.querySelectorAll(
			'button, a[href], input, select, textarea, [tabindex], [contenteditable="true"]'
		)
	).filter(
		( element ) =>
			! element.disabled &&
			element.tabIndex >= 0 &&
			! element.closest( '[hidden], [inert]' ) &&
			element.getClientRects().length > 0 &&
			modal.ownerDocument.defaultView.getComputedStyle( element )
				.visibility !== 'hidden'
	);
}

function dialogFallbackLabel( modal ) {
	return modal.id === 'iarf-cal-lightbox-modal'
		? __( 'Image preview', 'iarf-network' )
		: __( 'Dialog', 'iarf-network' );
}

/**
 * Gives a calendar window its dialog role and name, and handles its keys: Escape asks to close
 * (see dismissModal), Tab stays inside, and focus goes back to the opener when the window closes.
 * Every window uses this, so keyboard and screen reader users get the same behaviour throughout.
 * @param {HTMLElement} modal The window element.
 */
function activateDialog( modal ) {
	modal.setAttribute( 'role', 'dialog' );
	modal.setAttribute( 'aria-modal', 'true' );
	modal.tabIndex = -1;
	const title = modal.querySelector( '.iarf-cal-modal-title, h1, h2, h3' );
	if ( title ) {
		if ( ! title.id ) {
			title.id = `iarf-cal-dialog-title-${ ++dialogTitleId }`;
		}
		modal.setAttribute( 'aria-labelledby', title.id );
	} else {
		modal.setAttribute( 'aria-label', dialogFallbackLabel( modal ) );
	}
	modal.querySelectorAll( '.iarf-cal-modal-close' ).forEach( ( close ) => {
		close.setAttribute( 'role', 'button' );
		close.setAttribute(
			'aria-label',
			__( 'Close dialog', 'iarf-network' )
		);
		close.tabIndex = 0;
	} );

	if ( ! dialogSessions.has( modal ) ) {
		const opener = modal.ownerDocument.activeElement;
		const handleKeydown = ( event ) => {
			if (
				event.key === 'Escape' ||
				( [ 'Enter', ' ' ].includes( event.key ) &&
					event.target.closest( '.iarf-cal-modal-close' ) )
			) {
				event.preventDefault();
				event.stopPropagation();
				dismissModal( modal );
				return;
			}
			if ( event.key !== 'Tab' ) {
				return;
			}
			const controls = visibleDialogControls( modal );
			const first = controls[ 0 ];
			const last = controls[ controls.length - 1 ];
			if ( ! first ) {
				event.preventDefault();
				modal.focus();
			} else if (
				event.shiftKey &&
				( modal.ownerDocument.activeElement === first ||
					modal.ownerDocument.activeElement === modal )
			) {
				event.preventDefault();
				last.focus();
			} else if (
				! event.shiftKey &&
				( modal.ownerDocument.activeElement === last ||
					modal.ownerDocument.activeElement === modal )
			) {
				event.preventDefault();
				first.focus();
			}
		};
		modal.addEventListener( 'keydown', handleKeydown );
		dialogSessions.set( modal, { opener, handleKeydown } );
	}
	if ( ! modal.contains( modal.ownerDocument.activeElement ) ) {
		( visibleDialogControls( modal )[ 0 ] || modal ).focus();
	}
}

/**
 * The visual editor in front of a text area, when there is one. It writes to the text area only when the
 * form is saved, so until then what a person typed is in the editor alone.
 * @param {HTMLElement} field A form field.
 * @return {Object|null} The editor, or null.
 */
function visualEditorOf( field ) {
	if ( field.type !== 'textarea' || ! field.id ) {
		return null;
	}
	const editor = window.tinymce?.get( field.id );
	return editor && editor.initialized && ! editor.isHidden() ? editor : null;
}

/**
 * The fields of every form in a window, as a string, so a change can be seen.
 * @param {HTMLElement} modal The window element.
 * @return {string} The field values.
 */
function formFieldState( modal ) {
	return JSON.stringify(
		Array.from( modal.querySelectorAll( 'form' ) ).map( ( form ) =>
			Array.from( form.elements )
				.filter(
					( field ) =>
						( field.id || field.name ) &&
						! [ 'button', 'submit', 'reset' ].includes( field.type )
				)
				.map( ( field ) => {
					const editor = visualEditorOf( field );
					if ( editor ) {
						return [ field.id, field.name, editor.getContent() ];
					}
					return [
						field.id,
						field.name,
						[ 'checkbox', 'radio' ].includes( field.type )
							? field.checked
							: field.value,
					];
				} )
		)
	);
}

function resolveModal( modalOrSelector ) {
	return typeof modalOrSelector === 'string'
		? document.querySelector( modalOrSelector )
		: modalOrSelector;
}

/**
 * Records the fields of a window as they are now, so that later changes count as unsaved.
 * Call it again after a form is filled in by a request, once the values are final.
 * @param {string|HTMLElement} modalOrSelector The modal element or its selector.
 */
export function markDialogClean( modalOrSelector ) {
	const modal = resolveModal( modalOrSelector );
	if ( modal ) {
		dialogBaselines.set( modal, formFieldState( modal ) );
	}
}

/**
 * Marks a window whose form saves something (the event form, the categories manager). Closing it with
 * changes asks first. Other windows, such as search, filters, subscribe and the lightbox, close without a question.
 * @param {string|HTMLElement} modalOrSelector The modal element or its selector.
 */
export function confirmBeforeClose( modalOrSelector ) {
	const modal = resolveModal( modalOrSelector );
	if ( modal ) {
		modal.setAttribute( 'data-iarf-cal-confirm-close', '' );
	}
}

/**
 * Closes a window the way a person asks to: its close control, Cancel, Escape or a click on the
 * backdrop. A window whose fields have changed since it opened asks first, because the changes
 * are lost when it closes.
 * @param {string|HTMLElement} modalOrSelector The modal element or its selector.
 * @return {boolean} True when the window closed.
 */
export function dismissModal( modalOrSelector ) {
	const modal = resolveModal( modalOrSelector );
	if ( ! modal ) {
		return false;
	}
	const changed =
		modal.hasAttribute( 'data-iarf-cal-confirm-close' ) &&
		dialogBaselines.has( modal ) &&
		dialogBaselines.get( modal ) !== formFieldState( modal );
	if (
		changed &&
		! window.confirm(
			__( 'Close without saving? Your changes will be lost.', 'iarf-network' )
		)
	) {
		return false;
	}
	closeModal( modal );
	return true;
}

/**
 * Shows a toast notification.
 * @param {string} message The message to display.
 * @param {string} type    'success' or 'error'.
 */
export function showToast( message, type = 'success' ) {
	let container = document.getElementById( 'iarf-cal-toast-container' );
	if ( ! container ) {
		if ( ! document.body ) {
			return;
		}
		container = document.createElement( 'div' );
		container.id = 'iarf-cal-toast-container';
		document.body.appendChild( container );
	}

	const safeType = type === 'success' ? 'success' : 'error';
	const iconClass =
		safeType === 'success'
			? 'iarf-cal-icon iarf-cal-icon--check-circle'
			: 'iarf-cal-icon iarf-cal-icon--exclamation-circle';
	const toast = document.createElement( 'div' );
	toast.className = `iarf-cal-toast ${ safeType }`;

	const icon = document.createElement( 'span' );
	icon.className = iconClass;
	icon.setAttribute( 'aria-hidden', 'true' );
	const text = document.createElement( 'span' );
	text.textContent = message;
	toast.append( icon, text );

	container.appendChild( toast );

	setTimeout( () => {
		toast.classList.add( 'show' );
	}, 100 );

	setTimeout( () => {
		toast.classList.remove( 'show' );
		setTimeout( () => {
			toast.remove();
		}, 500 );
	}, 5000 );
}

/**
 * Opens a modal dialog.
 * @param {string|HTMLElement} modalOrSelector The modal element or its selector.
 */
export function openModal( modalOrSelector ) {
	const modal = resolveModal( modalOrSelector );
	if ( modal ) {
		modal.style.display = 'flex';
		activateDialog( modal );
		markDialogClean( modal );
	}
}

/**
 * Closes a modal dialog. Use dismissModal for a close that the person asks for.
 * @param {string|HTMLElement} modalOrSelector The modal element or its selector.
 */
export function closeModal( modalOrSelector ) {
	const modal = resolveModal( modalOrSelector );
	if ( modal ) {
		modal.style.display = 'none';
		dialogBaselines.delete( modal );
		const session = dialogSessions.get( modal );
		if ( session ) {
			modal.removeEventListener( 'keydown', session.handleKeydown );
			modal.removeAttribute( 'aria-modal' );
			dialogSessions.delete( modal );
			if (
				session.opener?.isConnected &&
				session.opener.getClientRects().length > 0
			) {
				session.opener.focus( { preventScroll: true } );
			}
		}
	}
}

/**
 * Opens the Image Lightbox.
 * @param {string} src The image source URL.
 * @param {string} alt The image alt text.
 */
export function openLightbox( src, alt = '' ) {
	const modal = document.querySelector( '#iarf-cal-lightbox-modal' );
	if ( ! modal ) {
		return;
	}
	const img = modal.querySelector( '#iarf-cal-lightbox-image' );
	if ( img ) {
		img.src = src;
		img.alt = alt;
		openModal( modal );
	}
}

/**
 * Update the single embedded result status and expose a real retry action.
 *
 * @param {Element|null} container Embedded Calendar root.
 * @param {string}       message   User-facing status text.
 * @param {boolean}      isError   Whether this is a recoverable failure.
 * @param {string}       retry     Retry the result query or the next list page.
 */
export function setEmbeddedStatus(
	container,
	message,
	isError = false,
	retry = 'all'
) {
	const status = container?.querySelector( '[data-iarf-cal-status]' );
	if ( ! status ) {
		return;
	}
	status.classList.toggle( 'is-error', Boolean( isError ) );
	status.textContent = message || '';
	status.hidden = ! message;
	if ( message && isError ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'iarf-cal-retry-btn';
		button.dataset.retry = retry === 'more' ? 'more' : 'all';
		button.textContent = __( 'Try again', 'iarf-network' );
		status.appendChild( button );
	}
}
