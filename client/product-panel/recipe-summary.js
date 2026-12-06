/**
 * The live summary under the recipe table (design v2 §3.5), one style for products and variations:
 * "Can make 35 · limited by Label (35 pcs)" or, for ready units + materials, "Ready units 37 · Can make 35 · Available to
 * sell 72", then what stock quantity becomes after saving. It recomputes on every keystroke from the unsaved lines.
 */

/**
 * WordPress dependencies
 */
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatAmount } from '../shared/units';

// The material's name is passed as a child of `<name />`, never put into the translatable string: a name like
// "Bolt <M6>" would be read as markup there.
function limitedBy( preview, itemsById, units, lineCount ) {
	const item = itemsById[ preview.bottleneckItemId ];

	if ( ! item || lineCount < 1 ) {
		return null;
	}

	return createInterpolateElement(
		sprintf(
			/* translators: %s: the limiting material's stock with unit. <name /> is replaced with its name. */
			__( 'limited by <name /> (%s)', 'kishkin-stocker' ),
			formatAmount( item.stock, item.unit, undefined, units )
		),
		{ name: <strong>{ item.name }</strong> }
	);
}

function figure( template, value ) {
	return createInterpolateElement( sprintf( template, value ), {
		n: <strong className="ks-summary__n" />,
	} );
}

function effectLine( { after, currentStock } ) {
	if ( ! after ) {
		return null;
	}

	if ( after.counts && null !== after.shopStock ) {
		return sprintf(
			/* translators: %d: stock quantity after saving. */
			__( 'Stock quantity becomes %d after saving.', 'kishkin-stocker' ),
			after.shopStock
		);
	}

	return null === currentStock
		? __(
				'Stock counting is off, so stock quantity isn’t changed.',
				'kishkin-stocker'
			)
		: sprintf(
				/* translators: %d: current stock quantity. */
				__(
					'Stock counting is off: stock quantity stays at %d.',
					'kishkin-stocker'
				),
				currentStock
			);
}

export default function RecipeSummary( {
	preview,
	itemsById,
	units = [],
	lineCount,
	mode,
	after,
	currentStock = null,
} ) {
	if ( preview.invalid ) {
		return (
			<div className="ks-summary" aria-live="polite">
				<p>
					{ __(
						'Fix the highlighted amount to see how many you can make.',
						'kishkin-stocker'
					) }
				</p>
				<p className="ks-summary__effect">
					{ __(
						'Update still saves the rest of the product.',
						'kishkin-stocker'
					) }
				</p>
			</div>
		);
	}

	if ( null === preview.buildable ) {
		return null;
	}

	const effect = effectLine( { after, currentStock } );
	const separator = <span aria-hidden="true">{ ' · ' }</span>;
	const ready =
		'ready_and_items' === mode && after?.counts && null !== after.shopStock;
	let figures;

	if ( ready ) {
		figures = (
			<>
				<span>
					{ figure(
						/* translators: %d: ready units. <n> marks the number. */
						__( 'Ready units <n>%d</n>', 'kishkin-stocker' ),
						after.ready
					) }
				</span>
				{ separator }
				<span>
					{ figure(
						/* translators: %d: units that can be made. <n> marks the number. */
						__( 'Can make <n>%d</n>', 'kishkin-stocker' ),
						preview.buildable
					) }
				</span>
				{ separator }
				<span>
					{ figure(
						/* translators: %d: ready plus makeable units. <n> marks the number. */
						__( 'Available to sell <n>%d</n>', 'kishkin-stocker' ),
						after.shopStock
					) }
				</span>
			</>
		);
	} else {
		const limit = limitedBy( preview, itemsById, units, lineCount );
		figures = (
			<>
				<span>
					{ figure(
						/* translators: %d: units that can be made. <n> marks the number. */
						__( 'Can make <n>%d</n>', 'kishkin-stocker' ),
						preview.buildable
					) }
				</span>
				{ limit && (
					<>
						{ separator }
						<span>{ limit }</span>
					</>
				) }
			</>
		);
	}

	return (
		<div
			className={ `ks-summary${ 0 === preview.buildable ? ' is-zero' : '' }` }
			aria-live="polite"
		>
			<p className="ks-summary__figures">{ figures }</p>
			{ effect && <p className="ks-summary__effect">{ effect }</p> }
		</div>
	);
}
