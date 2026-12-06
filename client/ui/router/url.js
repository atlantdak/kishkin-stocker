/**
 * URL building and parsing for the Stocker admin app. Mirrors `AdminRouter::id()` and the URL contract from
 * `docs/specs/2026-09-14-v1-design.md` §4.6.
 */
export const PAGE = 'stocker';
export const ROUTE_ARGS = [ 'page', 'module', 'view', 'id', 'tab' ];
export const RESERVED_ARGS = [
	'action',
	'action2',
	'_wpnonce',
	's',
	'post',
	'taxonomy',
];

/**
 * Mirrors PHP `sanitize_key()`: lowercase, then strip anything but `[a-z0-9_-]`.
 *
 * @param {*} value Raw value.
 * @return {string} Sanitized key.
 */
export function sanitizeKey( value ) {
	return String( value ?? '' )
		.toLowerCase()
		.replace( /[^a-z0-9_-]/g, '' );
}

/**
 * Builds an `admin.php?page=stocker&…` URL for a route target, appending non-route query state.
 *
 * @param {string}                                                                  adminUrl `admin_url( 'admin.php' )`.
 * @param {{module?: string, view?: string, id?: number|string|null, tab?: string}} route    Route target.
 * @param {Object<string, *>}                                                       query    Extra list-state query args.
 * @return {string} The built URL.
 */
export function routeUrl( adminUrl, route = {}, query = {} ) {
	const params = new URLSearchParams( { page: PAGE } );
	const isModule = route.module && 'home' !== route.module;

	if ( isModule ) {
		params.set( 'module', route.module );
	}
	if ( isModule && route.view ) {
		params.set( 'view', route.view );
	}
	if ( null !== route.id && undefined !== route.id ) {
		params.set( 'id', String( route.id ) );
	}
	if ( route.tab ) {
		params.set( 'tab', route.tab );
	}

	Object.entries( query ).forEach( ( [ key, value ] ) => {
		if (
			ROUTE_ARGS.includes( key ) ||
			RESERVED_ARGS.includes( key ) ||
			undefined === value ||
			null === value ||
			'' === value
		) {
			return;
		}
		params.set( key, String( value ) );
	} );

	return `${ adminUrl }?${ params.toString() }`;
}

/**
 * Parses a query string into the route arguments and list-state query.
 *
 * @param {string} search Query string, with or without a leading "?".
 * @return {{module: string, view: string, id: (number|string|null), tab: string, query: Object<string, string>}} The parsed location.
 */
export function parseLocation( search ) {
	const params = new URLSearchParams( search );
	const rawId = params.get( 'id' ) ?? '';
	const query = {};

	params.forEach( ( value, key ) => {
		if ( ! ROUTE_ARGS.includes( key ) ) {
			query[ key ] = value;
		}
	} );

	// Mirrors AdminRouter::id() (Task 9): the exact "new" sentinel first, then positive integers without a leading zero.
	let id = null;
	if ( 'new' === rawId ) {
		id = 'new';
	} else if ( /^[1-9]\d*$/.test( rawId ) ) {
		id = Number( rawId );
	}

	return {
		module: sanitizeKey( params.get( 'module' ) ) || 'home',
		view: sanitizeKey( params.get( 'view' ) ),
		id,
		tab: sanitizeKey( params.get( 'tab' ) ),
		query,
	};
}
