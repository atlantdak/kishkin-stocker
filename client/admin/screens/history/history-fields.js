/**
 * History table field definitions (prototype `renderHistory()` columns).
 */

/**
 * External dependencies
 */
import {
	reasonElements,
	reasonLabel,
	RouteLink,
	TableTime,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { compareQuantities, formatSigned } from '../../../shared/quantity';
import { formatAmount, unitLabel } from '../../../shared/units';
import {
	fetchBatchOptions,
	fetchItemOptions,
	fetchProductOptions,
	fetchUserOptions,
} from '../../data/api';

// Change and Stock after carry the component's unit, as its translated label ("мл" for ml).
export function ChangeCell( { item } ) {
	const { boot } = useRouter();

	const sign = compareQuantities( item.delta, '0' );
	let tone = '';
	if ( sign > 0 ) {
		tone = ' ks-delta--plus';
	} else if ( sign < 0 ) {
		tone = ' ks-delta--minus';
	}

	return (
		<span className={ `ks-delta${ tone }` }>
			{ formatSigned(
				item.delta,
				unitLabel( item.item_unit ?? '', boot.units ?? [] )
			) }
		</span>
	);
}

export function StockAfterCell( { item } ) {
	const { boot } = useRouter();

	return (
		<span className="ks-num">
			{ formatAmount(
				item.stock_after,
				item.item_unit ?? '',
				boot.locale,
				boot.units ?? []
			) }
		</span>
	);
}

// Spec §1.7 Users: linked when REST returns user_edit_url, muted for deleted users and WooCommerce changes.
export function UserCell( { item } ) {
	if ( item.user_name ) {
		return item.user_edit_url ? (
			<a className="ks-link" href={ item.user_edit_url }>
				{ item.user_name }
			</a>
		) : (
			item.user_name
		);
	}

	return (
		<span className="ks-muted">
			{ item.user_id
				? sprintf(
						/* translators: %d: ID of a user who no longer exists. */
						__( 'Deleted user #%d', 'kishkin-stocker' ),
						item.user_id
					)
				: __( 'WooCommerce', 'kishkin-stocker' ) }
		</span>
	);
}

/**
 * History fields (design v2 §3.4). Array order is the toolbar's filter order: Material, Product, Reason, Period, User,
 * Order #; `HISTORY_COLUMNS` (view-state) is the column order: When, Material (primary), Change, Stock after,
 * Reason, Order, By.
 *
 * @param {string} batchId The Production batch filter's UUID, if any (labels its chip).
 * @return {Array} DataViews fields.
 */
export function historyFields( batchId = '' ) {
	return [
		{
			id: 'item_name',
			minWidth: 200,
			priority: 1,
			type: 'text',
			label: __( 'Material', 'kishkin-stocker' ),
			enableSorting: false,
			enableHiding: false,
			filterBy: false,
			render: ( { item } ) =>
				item.item_name ? (
					<RouteLink
						className="ks-lt__primary-link"
						target={ {
							module: 'stock',
							view: 'item',
							id: item.item_id,
						} }
					>
						{ item.item_name }
					</RouteLink>
				) : (
					<span className="ks-muted">
						{ __( 'Deleted material', 'kishkin-stocker' ) }
					</span>
				),
		},
		{
			id: 'item_id',
			type: 'integer',
			label: __( 'Material', 'kishkin-stocker' ),
			enableSorting: false,
			enableHiding: false,
			getElements: async () =>
				( await fetchItemOptions() ).map( ( option ) => ( {
					value: option.id,
					label: option.name,
				} ) ),
			filterBy: { operators: [ 'is' ], isPrimary: true },
		},
		{
			id: 'product_id',
			type: 'integer',
			label: __( 'Product', 'kishkin-stocker' ),
			filterPlaceholder: __( 'Product or SKU', 'kishkin-stocker' ),
			ksControl: 'combobox',
			enableSorting: false,
			enableHiding: false,
			getElements: fetchProductOptions,
			filterBy: { operators: [ 'is' ] },
		},
		{
			id: 'reason',
			minWidth: 110,
			maxWidth: 140,
			priority: 2,
			type: 'text',
			label: __( 'Reason', 'kishkin-stocker' ),
			elements: reasonElements(),
			enableSorting: false,
			filterBy: { operators: [ 'is' ], isPrimary: true },
			render: ( { item } ) => reasonLabel( item.reason ),
		},
		{
			id: 'created_at',
			// No maxWidth: a status pill or a date is short but longer in other languages, and must not be cut.
			minWidth: 130,
			priority: 1,
			type: 'datetime',
			label: __( 'When', 'kishkin-stocker' ),
			enableHiding: false,
			enableSorting: false,
			filterBy: {
				operators: [ 'inThePast', 'between', 'afterInc', 'beforeInc' ],
			},
			render: ( { item } ) => <TableTime value={ item.created_at } />,
		},
		{
			id: 'user_id',
			type: 'integer',
			label: __( 'User', 'kishkin-stocker' ),
			enableSorting: false,
			enableHiding: false,
			getElements: fetchUserOptions,
			filterBy: { operators: [ 'is' ] },
		},
		{
			id: 'delta',
			minWidth: 90,
			maxWidth: 110,
			align: 'end',
			priority: 1,
			type: 'text',
			label: __( 'Change', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: false,
			render: ChangeCell,
		},
		{
			id: 'stock_after',
			minWidth: 100,
			maxWidth: 120,
			align: 'end',
			priority: 2,
			type: 'text',
			label: __( 'Stock after', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: false,
			render: StockAfterCell,
		},
		{
			id: 'order_id',
			minWidth: 70,
			maxWidth: 90,
			priority: 3,
			type: 'integer',
			label: __( 'Order', 'kishkin-stocker' ),
			filterLabel: __( 'Order #', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: { operators: [ 'is' ] },
			render: ( { item } ) =>
				item.order_id ? (
					<a className="ks-link" href={ item.order_url }>
						{ sprintf(
							/* translators: %d: order number. */ __(
								'#%d',
								'kishkin-stocker'
							),
							item.order_id
						) }
					</a>
				) : (
					<span className="ks-muted">—</span>
				),
		},
		{
			id: 'batch_id',
			type: 'text',
			label: __( 'Production batch', 'kishkin-stocker' ),
			enableSorting: false,
			enableHiding: false,
			// Only a batch deep link (Production's "View movements") fills this filter's one option; without it the
			// toolbar would show an always-empty dropdown.
			ksHideFromTablenav: ! batchId,
			// The chip names the batch (product, date, quantity) instead of its UUID.
			getElements: () => fetchBatchOptions( batchId ),
			filterBy: { operators: [ 'is' ] },
		},
		{
			id: 'user_name',
			minWidth: 100,
			maxWidth: 140,
			priority: 2,
			type: 'text',
			label: __( 'By', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: false,
			render: UserCell,
		},
	];
}
