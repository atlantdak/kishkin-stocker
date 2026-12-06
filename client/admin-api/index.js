/**
 * Internal dependencies
 */
import {
	ITEM_FORM_FIELDS_FILTER,
	ITEM_PANELS_FILTER,
	ITEMS_FIELDS_FILTER,
	OVERVIEW_CARDS_FILTER,
	ROUTES_FILTER,
	SETTINGS_TABS_FILTER,
} from '../admin/extension';
// The extension API is not a kit consumer: it bundles its own copy of the two pure router helpers (no React, no
// router context), so `build/admin-api.js` stays a few hundred bytes and does not depend on `stocker-ui`.
import { routeTarget } from '../ui/router/resolve';
import { routeUrl } from '../ui/router/url';

const boot = window.stockerBoot ?? null;

window.stocker = window.stocker ?? {};
window.stocker.admin = Object.freeze( {
	filters: Object.freeze( {
		routes: ROUTES_FILTER,
		itemPanels: ITEM_PANELS_FILTER,
		itemFormFields: ITEM_FORM_FIELDS_FILTER,
		itemsFields: ITEMS_FIELDS_FILTER,
		overviewCards: OVERVIEW_CARDS_FILTER,
		settingsTabs: SETTINGS_TABS_FILTER,
	} ),
	routeUrl: ( target = {}, query = {} ) =>
		boot
			? routeUrl(
					boot.adminUrl,
					routeTarget( boot.routes, target ),
					query
				)
			: '',
} );
