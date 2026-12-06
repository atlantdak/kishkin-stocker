/**
 * Step 3 (UX §6): "Stock from materials", on by default, with a one-sentence explanation and a worked example
 * from the recipe the person just built. "Next" saves the counting mode.
 */

/**
 * WordPress dependencies
 */
import { CheckboxControl, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatAmount } from '../../shared/units';
import { addQuantities } from '../../shared/quantity';
import { saveRecipe } from '../api';

/**
 * The "an order for 2 reduces …" sentence from the first recipe line, or null when there is none.
 *
 * @param {Array} lines Recipe lines.
 * @param {Array} known Components by ID.
 * @param {Array} units Unit catalog.
 * @return {string|null} The sentence.
 */
export function orderExample( lines, known, units ) {
	const line = lines.find( ( row ) => known[ row.item_id ] );

	if ( ! line ) {
		return null;
	}

	const item = known[ line.item_id ];
	const total = addQuantities( line.quantity, line.quantity );

	if ( null === total ) {
		return null;
	}

	return sprintf(
		/* translators: 1: component name, 2: amount with its unit, for example 12 ml. */
		__( 'An order for 2 reduces %1$s by %2$s.', 'kishkin-stocker' ),
		item.name,
		formatAmount( total, item.unit, undefined, units )
	);
}

export default function CountingStep( {
	boot,
	product,
	lines,
	known,
	counting,
	onCounting,
	registerNext,
} ) {
	const [ failure, setFailure ] = useState( '' );
	const example = orderExample( lines, known, boot.units );

	registerNext( async () => {
		setFailure( '' );

		if ( ! product ) {
			return true;
		}

		try {
			await saveRecipe(
				product.id,
				lines.filter( ( line ) => line.item_id > 0 ),
				counting ? 'items' : 'off',
				'variable' === product.type
			);
		} catch ( error ) {
			setFailure(
				'string' === typeof error?.message
					? error.message
					: __(
							'The setting couldn’t be saved. Try again.',
							'kishkin-stocker'
						)
			);
			return false;
		}

		return true;
	} );

	return (
		<div className="ks-wizard__step">
			<h2>{ __( 'Stock from materials', 'kishkin-stocker' ) }</h2>
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Stock from materials', 'kishkin-stocker' ) }
				checked={ counting }
				onChange={ onCounting }
			/>
			<p className="description">
				{ __(
					'When this is on, the product’s stock quantity is how many you can make from the materials you have, and every order uses them up.',
					'kishkin-stocker'
				) }
			</p>
			{ example && <p>{ example }</p> }
		</div>
	);
}
