/**
 * Screen registry: core routes plus add-on entries merged through `ROUTES_FILTER` (spec §4.7 JS merge rule).
 */

/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { ROUTES_FILTER } from './extension';
import AddonsScreen from './screens/add-ons/addons-screen';
import HistoryScreen from './screens/history/history-screen';
import ItemScreen from './screens/item/item-screen';
import ItemsScreen from './screens/items/items-screen';
import OverviewScreen from './screens/overview/overview-screen';
import SettingsScreen from './screens/settings/settings-screen';

// Screen tasks 15–19 append `{ module, view, component }` entries.
export const coreRoutes = [
	{ module: 'home', view: 'overview', component: OverviewScreen },
	{ module: 'stock', view: 'items', component: ItemsScreen },
	{ module: 'stock', view: 'item', component: ItemScreen },
	{ module: 'stock', view: 'history', component: HistoryScreen },
	{ module: 'addons', view: 'list', component: AddonsScreen },
	{ module: 'settings', view: 'general', component: SettingsScreen },
];

export function getRouteComponents() {
	const filtered = applyFilters( ROUTES_FILTER, [ ...coreRoutes ] );

	if ( ! Array.isArray( filtered ) ) {
		return coreRoutes;
	}

	return filtered.filter(
		( entry ) =>
			entry &&
			'string' === typeof entry.module &&
			'string' === typeof entry.view &&
			entry.component
	);
}

export function findComponent( entries, module, view ) {
	return (
		entries.find(
			( entry ) => entry.module === module && entry.view === view
		)?.component ?? null
	);
}
