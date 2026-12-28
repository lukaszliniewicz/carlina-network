/**
 * Join buttons for online events. The server sends a meeting link only to a viewer who may join, so
 * a link in the markup is the permission. A guest gets a button with no link and is asked to sign in.
 */

/**
 * What a join button should do when clicked.
 *
 * @param {DOMStringMap} dataset The button's dataset.
 * @return {{type: string, url?: string}} 'open' with the link, 'signIn', or 'none'.
 */
export function joinAction( dataset ) {
	const url = dataset?.onlineLink || '';
	if ( url ) {
		return { type: 'open', url };
	}
	if ( dataset?.requiresSignIn === 'true' ) {
		return { type: 'signIn' };
	}
	return { type: 'none' };
}

/**
 * Carries out a join button's action, handing the link or the sign-in request to the caller.
 *
 * @param {HTMLElement} button   The join button.
 * @param {Object}      handlers Has open( url ), called with a link, and signIn(), called for a guest.
 */
export function runJoin( button, handlers ) {
	const action = joinAction( button.dataset );
	if ( 'open' === action.type ) {
		handlers.open( action.url );
	} else if ( 'signIn' === action.type ) {
		handlers.signIn();
	}
}
