/**
 * Path-parameter reads and non-entity mutations that `core-data` entity `baseURL`s cannot carry.
 * Screen tasks add endpoint helpers here.
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatDate } from '../../shared/format';
import { formatSigned } from '../../shared/quantity';

export const NAMESPACE = '/stocker/v1';

/**
 * Calls a Stocker REST endpoint under the plugin namespace.
 *
 * @param {string} path    Path under `NAMESPACE`.
 * @param {Object} options `apiFetch()` options.
 * @return {Promise<*>} The `apiFetch()` promise.
 */
export function request( path, options = {} ) {
	return apiFetch( { path: `${ NAMESPACE }${ path }`, ...options } );
}

/**
 * Applies a stock change to a stock item.
 *
 * @param {number} itemId Stock item id.
 * @param {Object} body   `{ operation, quantity, reason, note, expected_stock }`.
 * @return {Promise<{item: Object, movement: (Object|null)}>} The updated item and the movement it created.
 */
export function changeStock( itemId, body ) {
	return request( `/items/${ itemId }/stock`, {
		method: 'POST',
		data: body,
	} );
}

/**
 * Requests a REST collection page, keeping the `X-WP-Total` response header (`apiFetch()`'s default JSON parsing
 * drops response headers, so this calls it with `parse: false`).
 *
 * @param {string} path  Path under `NAMESPACE`.
 * @param {Object} query Query args.
 * @return {Promise<{rows: Array<Object>, total: number}>} The page rows and total item count.
 */
async function requestPage( path, query ) {
	try {
		const response = await apiFetch( {
			path: addQueryArgs( `${ NAMESPACE }${ path }`, query ),
			parse: false,
		} );
		return {
			rows: await response.json(),
			total: parseInt( response.headers.get( 'X-WP-Total' ) ?? '0', 10 ),
		};
	} catch ( error ) {
		throw 'function' === typeof error?.json ? await error.json() : error;
	}
}

/**
 * Fetches the products that use a stock item.
 *
 * @param {number} itemId  Stock item id.
 * @param {number} perPage Page size.
 * @return {Promise<{rows: Array<Object>, total: number}>} The page rows and total item count.
 */
export function fetchItemProducts( itemId, perPage = 5 ) {
	return requestPage( `/items/${ itemId }/products`, { per_page: perPage } );
}

/**
 * Fetches every stock item as filter options (History's "Component" filter).
 *
 * Walks every REST page rather than requesting one: `ItemsController` caps `per_page` at 100, so a shop with
 * more than 100 stock items would otherwise see the filter silently stop listing items past the first page.
 *
 * @return {Promise<Array<Object>>} All stock items, active and archived, ordered by name.
 */
export async function fetchItemOptions() {
	const perPage = 100;
	let page = 1;
	let options = [];

	for (;;) {
		const { rows, total } = await requestPage( '/items', {
			per_page: perPage,
			page,
			status: 'any',
			orderby: 'name',
			order: 'asc',
		} );
		options = options.concat( rows );

		if ( 0 === rows.length || options.length >= total ) {
			return options;
		}

		page += 1;
	}
}

/**
 * Fetches every product with a recipe (variations included) as History's Product filter options, labelled with the
 * SKU so the combobox matches either: "Rose soap (SKU-1)".
 *
 * @return {Promise<Array<{value: number, label: string}>>} Options ordered by name.
 */
export async function fetchProductOptions() {
	const perPage = 100;
	let page = 1;
	let rows = [];

	for (;;) {
		const result = await requestPage( '/products', {
			per_page: perPage,
			page,
		} );
		rows = rows.concat( result.rows );

		if ( 0 === result.rows.length || rows.length >= result.total ) {
			break;
		}

		page += 1;
	}

	return rows
		.map( ( product ) => ( {
			value: product.id,
			label: product.sku
				? `${ product.name } (${ product.sku })`
				: product.name,
		} ) )
		.sort( ( a, b ) => a.label.localeCompare( b.label ) );
}

/**
 * Fetches the site's users as History's User filter options (first 100 by name; needs `list_users`, which
 * administrators and shop managers have; anyone else gets an empty list).
 *
 * @return {Promise<Array<{value: number, label: string}>>} Options.
 */
export async function fetchUserOptions() {
	try {
		const users = await apiFetch( {
			path: addQueryArgs( '/wp/v2/users', {
				per_page: 100,
				orderby: 'name',
				context: 'edit',
				_fields: 'id,name',
			} ),
		} );
		return users.map( ( user ) => ( {
			value: user.id,
			label: user.name,
		} ) );
	} catch {
		return [];
	}
}

/**
 * The History "Production batch" filter's one option: the batch's UUID labelled by the movement that added the
 * ready units ("Mug — 17 Oct 2026, +5"), so the filter chip never shows a raw UUID.
 *
 * @param {string} batchId Batch UUID.
 * @return {Promise<Array<{value: string, label: string}>>} One option, or none when the batch is not found.
 */
export async function fetchBatchOptions( batchId ) {
	if ( ! batchId ) {
		return [];
	}
	try {
		const rows = await apiFetch( {
			path: addQueryArgs( `${ NAMESPACE }/movements`, {
				batch_id: batchId,
				per_page: 100,
			} ),
		} );
		const made =
			rows.find( ( row ) => ! String( row.delta ).startsWith( '-' ) ) ??
			rows[ 0 ];
		if ( ! made ) {
			return [];
		}
		return [
			{
				value: batchId,
				label: sprintf(
					/* translators: 1: product or material name, 2: date of the production batch, 3: signed quantity, e.g. "+5". */
					__( '%1$s — %2$s, %3$s', 'kishkin-stocker' ),
					made.item_name ?? '—',
					formatDate(
						made.created_at,
						undefined,
						window.wp?.date?.getSettings?.()?.timezone?.string ||
							undefined
					),
					formatSigned( made.delta )
				),
			},
		];
	} catch {
		return [];
	}
}

/**
 * Fetches the stock item breakdown for a product's requirements.
 *
 * @param {number} productId Product id.
 * @return {Promise<Object>} `{ product, managed, buildable, breakdown, … }`.
 */
export function fetchRequirements( productId ) {
	return request( `/products/${ productId }/requirements` );
}

/**
 * Starts a shop stock recalculation for the given products, or every managed product when omitted.
 *
 * @param {Array<number>} productIds Product ids to recalculate; empty means all.
 * @return {Promise<Object>} `{ products, queued, failed, orphans_removed, pending_products }`.
 */
export function startRecalculation( productIds = [] ) {
	return request( '/tools/recalculate', {
		method: 'POST',
		data: { product_ids: productIds },
	} );
}

/**
 * Reads how many products are still queued for recalculation.
 *
 * @return {Promise<{pending_products: number}>} Pending product count.
 */
export function fetchRecalculation() {
	return request( '/tools/recalculate' );
}

/**
 * Reconciles a WooCommerce order's stock movements (Settings → Tools).
 *
 * @param {number} orderId Order id.
 * @return {Promise<{order_id: number, lines: Array<Object>, movements: Array<Object>}>} The reconciliation result.
 */
export function reconcileOrder( orderId ) {
	return request( '/tools/reconcile', {
		method: 'POST',
		data: { order_id: orderId },
	} );
}

/**
 * Checks (`dryRun`) or imports a CSV file.
 *
 * @param {string}  type   `items` or `compositions`.
 * @param {File}    file   Chosen file.
 * @param {boolean} dryRun Validate and count only.
 * @return {Promise<Object>} The import report.
 */
export function importCsv( type, file, dryRun ) {
	const body = new window.FormData();
	body.append( 'type', type );
	body.append( 'dry_run', dryRun ? 'true' : 'false' );
	body.append( 'file', file );

	return request( '/import', { method: 'POST', body } );
}

/**
 * Records units made from stock items.
 *
 * @param {number} productId Product or variation id.
 * @param {Object} body      `{ units, expected_ready }`.
 * @return {Promise<{ready: Object, movements: Array<Object>, warnings: Array<{item_id: number, name: string, unit: string, held: string}>}>} The result.
 */
export function makeUnits( productId, body ) {
	return request( `/products/${ productId }/make`, {
		method: 'POST',
		data: body,
	} );
}

/**
 * Fetches the four "Stock now" counts for the Overview (design v2 §3.1).
 *
 * @return {Promise<{materials: number, low_stock: number, out_of_stock: number, products_limited: number}>} Counts.
 */
export function fetchStatsNow() {
	return request( '/stats/now' );
}

/**
 * Fetches the Overview chart's movement buckets (design v2 §1.13).
 *
 * @param {Object} query `{ from, to, material }`; `from`/`to` are `Y-m-d` site days, `material` an item id.
 * @return {Promise<Object>} `{ bucket, buckets, opening_level?, unit? }`.
 */
export function fetchMovementStats( query ) {
	return apiFetch( {
		path: addQueryArgs( `${ NAMESPACE }/stats/movement`, query ),
	} );
}

/**
 * Add-on cards for the Add-ons screen.
 *
 * @return {Promise<{addons: Array<Object>, can_activate: boolean}>} The cards and whether the user may change them.
 */
export function fetchAddons() {
	return request( '/addons' );
}

/**
 * Activates or deactivates a catalogue add-on.
 *
 * @param {string} slug   Add-on slug, for example `stocker-costs`.
 * @param {string} action `activate` or `deactivate`.
 * @param {string} nonce  The boot payload's `addonsNonce`.
 * @return {Promise<{addons: Array<Object>, can_activate: boolean}>} The refreshed cards.
 */
export function changeAddon( slug, action, nonce ) {
	return request( `/addons/${ slug }/${ action }`, {
		method: 'POST',
		data: { nonce },
	} );
}

/**
 * Hides an add-on hint for the current user for good.
 *
 * @param {string} slug Add-on slug, for example `stocker-costs`.
 * @return {Promise<{dismissed: boolean}>} The result.
 */
export function dismissAddonHint( slug ) {
	return request( `/addons/hints/${ slug }/dismiss`, { method: 'POST' } );
}
