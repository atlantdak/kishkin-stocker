/**
 * Route resolution and submenu highlight targeting. Mirrors `AdminRouteRegistry::ordered()`,
 * `AdminRouter::resolve()` and `AdminMenu::filter_submenu_file()`.
 */
export const CORE_MODULES = [ 'home', 'stock', 'settings' ];

const hasView = ( route, view ) =>
	Object.prototype.hasOwnProperty.call( route.views, view );

/**
 * Route by module key.
 *
 * @param {Array<Object>} routes Ordered routes (boot payload order).
 * @param {string}        module Module key.
 * @return {Object|null} The matching route, or null.
 */
export function findRoute( routes, module ) {
	return routes.find( ( route ) => route.module === module ) ?? null;
}

/**
 * Resolves a parsed location against the known routes, mirroring `AdminRouter::resolve()`.
 *
 * @param {Array<Object>} routes   Ordered routes.
 * @param {Object}        location Parsed location (`parseLocation()` shape).
 * @return {{status: string, route: (Object|null), module: string, view: string, id: *, tab: string, canonical: boolean}} The resolution.
 */
export function resolveLocation( routes, location ) {
	const route = findRoute( routes, location.module );

	if ( ! route ) {
		return {
			status: 'unknown_module',
			route: null,
			module: location.module,
			view: '',
			id: location.id,
			tab: location.tab,
			canonical: true,
		};
	}

	const known = '' !== location.view && hasView( route, location.view );

	return {
		status: 'ok',
		route,
		module: route.module,
		view: known ? location.view : route.defaultView,
		id: location.id,
		tab: location.tab,
		canonical:
			'' === location.view
				? 1 === Object.keys( route.views ).length
				: known,
	};
}

/**
 * Normalizes a navigation target: drops the view for single-view modules, defaults module/id/tab.
 *
 * @param {Array<Object>} routes Ordered routes.
 * @param {Object}        target Requested target.
 * @return {{module: string, view: (string|undefined), id: *, tab: string}} The normalized target.
 */
export function routeTarget( routes, target ) {
	const module = target.module ?? 'home';
	const route = findRoute( routes, module );
	const multiple = !! route && Object.keys( route.views ).length > 1;

	return {
		module,
		view: multiple ? ( target.view ?? route.defaultView ) : undefined,
		id: target.id ?? null,
		tab: target.tab ?? '',
	};
}

/**
 * Views that get a submenu entry for a route, mirroring `AdminMenu::menu_views()`.
 *
 * @param {Object} route Route.
 * @return {string[]} View keys.
 */
export function menuViews( route ) {
	if ( ! CORE_MODULES.includes( route.module ) ) {
		return [ route.defaultView ];
	}

	const views = Object.keys( route.views ).filter(
		( key ) => route.views[ key ].menu
	);

	return views.length ? views : [ route.defaultView ];
}

/**
 * Submenu entry to highlight for a resolution, mirroring `AdminMenu::filter_submenu_file()` /
 * `AdminMenu::submenu_slug()` / `AdminMenu::entry_view()`.
 *
 * @param {Object} resolution `resolveLocation()` result.
 * @return {{module: (string|null), view: (string|null)}} The submenu entry, or nulls when Overview or unknown.
 */
export function menuEntryFor( resolution ) {
	const { route } = resolution;

	if ( ! route || 'home' === route.module ) {
		return { module: null, view: null };
	}

	const menu = menuViews( route );
	const anchor = route.views[ resolution.view ]?.navAnchor ?? resolution.view;
	const view = menu.includes( anchor ) ? anchor : menu[ 0 ];

	return {
		module: route.module,
		view: Object.keys( route.views ).length > 1 ? view : null,
	};
}
