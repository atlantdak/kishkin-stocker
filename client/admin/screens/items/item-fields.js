/**
 * DataViews field definitions for the stock items table.
 */

/**
 * External dependencies
 */
import {
	ItemStatusPill,
	Pill,
	RouteLink,
	RowActions,
	stockStates,
	useRouter,
} from '@stocker/ui';

/**
 * WordPress dependencies
 */
import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useAdjustStock } from '../../components/adjust-stock/context';
import { formatDate } from '../../../shared/format';
import { formatAmount, largeHint } from '../../../shared/units';
import { ITEMS_FIELDS_FILTER } from '../../extension';
import { applyFieldsSlot } from '../../slots/fields';

// The number with its unit, then a grey hint for a large mass or volume: "5,000 ml (5 l)".
function StockCell( { item } ) {
	const { boot } = useRouter();
	const units = boot.units ?? [];
	const hint = largeHint( item.stock, item.unit, units, boot.locale );

	return (
		<span className="ks-num">
			{ /* The amount and its unit never split; on phones the hint takes its own line (list-table.css). */ }
			{ formatAmount( item.stock, item.unit, boot.locale, units ).replace(
				/ /g,
				'\u00a0'
			) }
			{ hint && <span className="ks-muted">{ ` ${ hint }` }</span> }
		</span>
	);
}

function ReorderCell( { item } ) {
	const { boot } = useRouter();

	return (
		<span className="ks-num">
			{ null === item.low_stock
				? '—'
				: formatAmount(
						item.low_stock,
						item.unit,
						boot.locale,
						boot.units ?? []
					) }
		</span>
	);
}

// Primary column (§3.2): bold link to the material, a grey "Ready units" pill on a product's ready-unit row (its name
// is the product's, shown once), and the row actions Edit | Receive | Adjust (archived rows: Edit only).
export function NameCell( { item } ) {
	const adjust = useAdjustStock();
	const target = { module: 'stock', view: 'item', id: item.id };
	const active = 'active' === item.status;

	return (
		<div className="ks-lt__name">
			<span className="ks-inline-group">
				<RouteLink className="ks-lt__primary-link" target={ target }>
					{ item.name }
				</RouteLink>
				{ item.product_id ? (
					<Pill tone="grey">
						{ __( 'Ready units', 'kishkin-stocker' ) }
					</Pill>
				) : null }
			</span>
			<RowActions
				label={ sprintf(
					/* translators: %s: material name. */
					__( 'Actions for %s', 'kishkin-stocker' ),
					item.name
				) }
			>
				<RouteLink target={ target }>
					{ __( 'Edit', 'kishkin-stocker' ) }
				</RouteLink>
				{ active && (
					<Button
						variant="link"
						onClick={ () =>
							adjust.open( { item, kind: 'receive' } )
						}
					>
						{ __( 'Receive', 'kishkin-stocker' ) }
					</Button>
				) }
				{ active && (
					<Button
						variant="link"
						onClick={ () =>
							adjust.open( { item, kind: 'adjust' } )
						}
					>
						{ __( 'Adjust', 'kishkin-stocker' ) }
					</Button>
				) }
			</RowActions>
		</div>
	);
}

// Status is a coloured pill with its word, never colour alone (UX §9 rule 7).
function StatusCell( { item } ) {
	return <ItemStatusPill item={ item } />;
}

export function itemFields() {
	const states = stockStates();

	return [
		{
			id: 'name',
			minWidth: 200,
			priority: 1,
			type: 'text',
			label: __( 'Name', 'kishkin-stocker' ),
			enableGlobalSearch: true,
			enableHiding: false,
			filterBy: false,
			render: NameCell,
		},
		{
			id: 'sku',
			minWidth: 90,
			maxWidth: 140,
			priority: 3,
			type: 'text',
			label: __( 'SKU', 'kishkin-stocker' ),
			enableGlobalSearch: true,
			filterBy: false,
			render: ( { item } ) =>
				item.sku ? <span className="ks-mono">{ item.sku }</span> : null,
		},
		{
			id: 'stock',
			minWidth: 110,
			maxWidth: 160,
			align: 'end',
			priority: 1,
			type: 'text',
			label: __( 'In stock', 'kishkin-stocker' ),
			filterBy: false,
			render: StockCell,
		},
		{
			id: 'stock_state',
			// No maxWidth: a status pill or a date is short but longer in other languages, and must not be cut.
			minWidth: 110,
			priority: 1,
			type: 'text',
			label: __( 'Status', 'kishkin-stocker' ),
			elements: Object.entries( states ).map( ( [ value, state ] ) => ( {
				value,
				label: state.label,
			} ) ),
			filterBy: false,
			enableSorting: false,
			render: StatusCell,
		},
		{
			id: 'status',
			minWidth: 110,
			maxWidth: 140,
			priority: 2,
			type: 'text',
			label: __( 'Archived', 'kishkin-stocker' ),
			elements: [
				{ value: 'active', label: __( 'Active', 'kishkin-stocker' ) },
				{
					value: 'archived',
					label: __( 'Archived', 'kishkin-stocker' ),
				},
			],
			filterBy: { operators: [ 'is' ] },
			// The "Archived" status link above the table is this filter.
			ksHideFromTablenav: true,
			enableSorting: false,
		},
		{
			id: 'products_count',
			minWidth: 90,
			maxWidth: 130,
			align: 'end',
			priority: 2,
			type: 'integer',
			label: __( 'Used in', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: false,
			render: ( { item } ) =>
				item.product_id ? (
					<span className="ks-muted">—</span>
				) : (
					<RouteLink
						className="ks-num"
						target={ {
							module: 'stock',
							view: 'item',
							id: item.id,
						} }
					>
						{ sprintf(
							/* translators: %d: number of products. */
							_n(
								'%d product',
								'%d products',
								item.products_count,
								'kishkin-stocker'
							),
							item.products_count
						) }
					</RouteLink>
				),
		},
		{
			id: 'low_stock',
			minWidth: 90,
			maxWidth: 130,
			align: 'end',
			priority: 2,
			type: 'text',
			label: __( 'Threshold', 'kishkin-stocker' ),
			enableSorting: false,
			filterBy: false,
			render: ReorderCell,
		},
		{
			id: 'updated_at',
			minWidth: 120,
			maxWidth: 160,
			priority: 3,
			type: 'datetime',
			label: __( 'Last change', 'kishkin-stocker' ),
			filterBy: false,
			render: ( { item } ) => formatDate( item.updated_at ),
		},
	];
}

/**
 * Stocker's item fields plus the add-on columns registered on `stocker.items.fields`.
 *
 * @param {Object} view Default DataViews view, handed to the filter as context.
 * @return {{fields: Array, addonIds: string[], visibleAddonIds: string[]}} See `applyFieldsSlot()`.
 */
export function itemFieldsWithAddons( view ) {
	return applyFieldsSlot( ITEMS_FIELDS_FILTER, itemFields(), { view } );
}
