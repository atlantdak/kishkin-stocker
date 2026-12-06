/**
 * The stock gauge: fill proportional to stock, with a reorder tick (prototype `gauge()`; floats for geometry only).
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatQuantity } from '../../shared/quantity';
import { stockStates } from './stock-state';

export default function StockGauge( {
	stock,
	lowStock = null,
	unit,
	state,
	large = false,
} ) {
	const value = Math.max( 0, Number( stock ) || 0 );
	const reorder =
		null === lowStock || undefined === lowStock ? null : Number( lowStock );
	const max = Math.max( ( reorder ?? 0 ) * 2.5, value * 1.15, 1 );
	const fill = Math.min( 100, ( value / max ) * 100 );
	const tick = null === reorder ? null : ( reorder / max ) * 100;
	const tone = stockStates()[ state ]?.tone ?? 'success';
	const label =
		null === reorder
			? sprintf(
					/* translators: %s: quantity with unit, e.g. "18.5 m". */
					__( '%s in stock', 'kishkin-stocker' ),
					formatQuantity( stock, unit )
				)
			: sprintf(
					/* translators: 1: stock with unit, 2: reorder level with unit. */
					__( '%1$s in stock, low stock at %2$s', 'kishkin-stocker' ),
					formatQuantity( stock, unit ),
					formatQuantity( lowStock, unit )
				);

	return (
		<div
			className={ `ks-gauge ks-gauge--${ tone }${ large ? ' ks-gauge--lg' : '' }` }
			role="img"
			aria-label={ label }
		>
			<span
				className="ks-gauge__fill"
				style={ { width: `${ fill.toFixed( 1 ) }%` } }
			/>
			{ null !== tick && (
				<span
					className="ks-gauge__tick"
					style={ { insetInlineStart: `${ tick.toFixed( 1 ) }%` } }
				/>
			) }
			{ large && null !== tick && (
				<span
					className={ `ks-gauge__ticklabel${ tick > 80 ? ' is-end' : '' }` }
					style={ { insetInlineStart: `${ tick.toFixed( 1 ) }%` } }
					aria-hidden="true"
				>
					{ sprintf(
						/* translators: %s: reorder level with unit. */
						__( 'low stock at %s', 'kishkin-stocker' ),
						formatQuantity( lowStock, unit )
					) }
				</span>
			) }
		</div>
	);
}
