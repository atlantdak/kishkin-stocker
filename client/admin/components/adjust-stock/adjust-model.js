/**
 * Preview math and REST body mapping for the Adjust stock dialog (S8). Stock can legitimately be negative
 * (backorders): "add" mode blocks only a negative amount whose result stays below 0; a positive or zero amount
 * is always allowed, even when the result is still at or below 0 (it then previews as Out of stock). "set" mode
 * still blocks a negative counted amount outright.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	addQuantities,
	compareQuantities,
	formatQuantity,
	parseQuantity,
} from '../../../shared/quantity';

// Receive is always a `delivery`; Adjust starts as "Other" (a removal flips to a loss) or, for a count, `count`.
export const REASON_DEFAULTS = { add: 'manual', set: 'count' };

export function adjustPreview( {
	mode,
	amount,
	current,
	lowStock,
	unit,
	wholeUnits = false,
} ) {
	const parsed = parseQuantity( amount );

	if ( null === parsed ) {
		return {
			result: null,
			tone: 'error',
			message: __(
				'Enter a number, for example 25 or −1.5.',
				'kishkin-stocker'
			),
			canSave: false,
		};
	}

	if ( wholeUnits && parsed.includes( '.' ) ) {
		return {
			result: null,
			tone: 'error',
			message: __( 'Use whole units, for example 3.', 'kishkin-stocker' ),
			canSave: false,
		};
	}

	const result = 'add' === mode ? addQuantities( current, parsed ) : parsed;
	const blocksNegative =
		'set' === mode || wholeUnits
			? compareQuantities( result, '0' ) < 0
			: compareQuantities( parsed, '0' ) < 0 &&
				compareQuantities( result, '0' ) < 0;

	if ( blocksNegative ) {
		let message;
		if ( wholeUnits ) {
			message = __( 'Ready units can’t go below 0.', 'kishkin-stocker' );
		} else if ( 'set' === mode ) {
			message = __(
				'A counted amount can’t be negative.',
				'kishkin-stocker'
			);
		} else {
			message = sprintf(
				/* translators: 1: unit, 2: current stock with unit. */
				__(
					'Stock can’t go below 0 %1$s. You can remove at most %2$s.',
					'kishkin-stocker'
				),
				unit,
				formatQuantity( current, unit )
			);
		}

		return {
			result,
			tone: 'error',
			message,
			canSave: false,
		};
	}

	if ( 0 === compareQuantities( result, current ) ) {
		return {
			result,
			tone: '',
			message: __(
				'No change yet. Enter an amount to add or remove.',
				'kishkin-stocker'
			),
			canSave: false,
		};
	}

	if ( compareQuantities( result, '0' ) <= 0 ) {
		return {
			result,
			tone: 'warning',
			message: __( 'It will show as Out of stock.', 'kishkin-stocker' ),
			canSave: true,
		};
	}

	if (
		null !== lowStock &&
		undefined !== lowStock &&
		compareQuantities( result, lowStock ) <= 0
	) {
		return {
			result,
			tone: 'warning',
			message: sprintf(
				/* translators: %s: reorder level with unit. */
				__(
					'At or below the low stock threshold of %s, so it will show as Low.',
					'kishkin-stocker'
				),
				formatQuantity( lowStock, unit )
			),
			canSave: true,
		};
	}

	return { result, tone: '', message: '', canSave: true };
}

export function stockChangeBody( { mode, amount, current, reason, note } ) {
	return {
		operation: 'add' === mode ? 'adjust' : 'set',
		quantity: parseQuantity( amount ),
		reason,
		note: note.trim(),
		expected_stock: current,
	};
}
