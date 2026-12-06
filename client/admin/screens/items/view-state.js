/**
 * Components screen: mapping between the DataViews `view` object, the views links (All, Low, Out, Ready units), the URL
 * query and the REST query.
 */

const STATUSES = [ 'active', 'archived', 'any' ];
const ORDERBY = [ 'name', 'sku', 'stock', 'updated_at' ];

// Columns shown by default next to the name (the primary field), design v2 §3.2: Status, In stock, Threshold, Used in. Add-on
// columns join through the `stocker.items.fields` filter.
export const ITEM_COLUMNS = [
	'stock_state',
	'stock',
	'low_stock',
	'products_count',
];

/**
 * The views links above the table. `All` is every component that is not archived.
 */
export const SCOPES = [ 'all', 'low', 'out', 'ready' ];

/**
 * Which views link the URL names: `stock_state=low|out` and `type=ready` (the REST names), anything else is All.
 *
 * @param {Object} query URL query.
 * @return {string} One of `SCOPES`.
 */
export function scopeFromQuery( query ) {
	if ( 'low' === query.stock_state || 'out' === query.stock_state ) {
		return query.stock_state;
	}

	return 'ready' === query.type ? 'ready' : 'all';
}

function scopeParams( scope ) {
	return {
		stock_state: 'low' === scope || 'out' === scope ? scope : undefined,
		type: 'ready' === scope ? 'ready' : undefined,
	};
}

export function itemsViewFromQuery( query ) {
	const status = STATUSES.includes( query.status ) ? query.status : 'active';
	const filters = [];

	if ( 'any' !== status ) {
		filters.push( { field: 'status', operator: 'is', value: status } );
	}

	return {
		// Phones keep the table too: `ListTable` moves all but Name and In stock into each row's expand panel.
		type: 'table',
		search: query.search ?? '',
		page: Math.max( 1, parseInt( query.paged, 10 ) || 1 ),
		perPage: 20,
		sort: {
			field: ORDERBY.includes( query.orderby ) ? query.orderby : 'name',
			direction: 'desc' === query.order ? 'desc' : 'asc',
		},
		filters,
		fields: ITEM_COLUMNS,
		titleField: 'name',
		descriptionField: 'sku',
		layout: {},
	};
}

function filterValue( view, field ) {
	return view.filters?.find( ( filter ) => filter.field === field )?.value;
}

function compact( query ) {
	return Object.fromEntries(
		Object.entries( query ).filter( ( [ , value ] ) => undefined !== value )
	);
}

export function queryFromItemsView( view, scope = 'all' ) {
	const status = filterValue( view, 'status' ) ?? 'any';

	return compact( {
		search: view.search || undefined,
		status: 'active' === status ? undefined : status,
		...scopeParams( scope ),
		orderby: 'name' === view.sort?.field ? undefined : view.sort?.field,
		order: 'desc' === view.sort?.direction ? 'desc' : undefined,
		paged: view.page > 1 ? String( view.page ) : undefined,
	} );
}

export function restQueryFromItemsView( view, scope = 'all' ) {
	return compact( {
		page: view.page,
		per_page: view.perPage,
		search: view.search || undefined,
		status: filterValue( view, 'status' ) ?? 'any',
		...scopeParams( scope ),
		orderby: view.sort?.field ?? 'name',
		order: view.sort?.direction ?? 'asc',
	} );
}
