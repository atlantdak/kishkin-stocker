/**
 * Movement reason labels.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

export function reasonLabels() {
	return {
		order: __( 'Order', 'kishkin-stocker' ),
		order_edit: __( 'Order edited', 'kishkin-stocker' ),
		refund: __( 'Refund', 'kishkin-stocker' ),
		restore: __( 'Returned', 'kishkin-stocker' ),
		delivery: __( 'Delivery', 'kishkin-stocker' ),
		loss: __( 'Write-off: damage or loss', 'kishkin-stocker' ),
		count: __( 'Count', 'kishkin-stocker' ),
		production: __( 'Units made', 'kishkin-stocker' ),
		manual: __( 'Adjustment', 'kishkin-stocker' ),
		import: __( 'Import', 'kishkin-stocker' ),
		repair: __( 'Repair', 'kishkin-stocker' ),
	};
}

export function reasonLabel( reason ) {
	return reasonLabels()[ reason ] ?? reason;
}

export function reasonElements() {
	return Object.entries( reasonLabels() ).map( ( [ value, label ] ) => ( {
		value,
		label,
	} ) );
}
