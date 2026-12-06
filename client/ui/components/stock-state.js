/**
 * Stock and item status pills.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Pill from './pill';

export function stockStates() {
	return {
		in: { tone: 'success', label: __( 'In stock', 'kishkin-stocker' ) },
		low: { tone: 'warning', label: __( 'Low stock', 'kishkin-stocker' ) },
		out: { tone: 'error', label: __( 'Out of stock', 'kishkin-stocker' ) },
	};
}

export function StockStatePill( { state } ) {
	const entry = stockStates()[ state ] ?? stockStates().in;

	return <Pill tone={ entry.tone }>{ entry.label }</Pill>;
}

export function ItemStatusPill( { item } ) {
	return 'archived' === item.status ? (
		<Pill>{ __( 'Archived', 'kishkin-stocker' ) }</Pill>
	) : (
		<StockStatePill state={ item.stock_state } />
	);
}

export function countingLabel( mode ) {
	return (
		{
			items: __( 'Materials', 'kishkin-stocker' ),
			ready_and_items: __( 'Ready units + materials', 'kishkin-stocker' ),
			off: __( 'Off', 'kishkin-stocker' ),
		}[ mode ] ?? '—'
	);
}
