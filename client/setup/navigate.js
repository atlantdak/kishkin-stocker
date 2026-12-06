/**
 * Leaves the wizard for another admin page; a module of its own so tests can replace it.
 *
 * @param {string} url Destination.
 */
export function leave( url ) {
	window.location.assign( url );
}
