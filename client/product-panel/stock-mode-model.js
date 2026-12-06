/**
 * Rules of the product panel's Shop stock control (spec 2026-09-15 §7): the mode shown, what WooCommerce shows
 * after saving, and the notice for a mode change.
 */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export function modeOptions() {
	return [
		{
			value: 'off',
			label: __( 'WooCommerce stock', 'kishkin-stocker' ),
			help: __( 'WooCommerce stock works as usual.', 'kishkin-stocker' ),
		},
		{
			value: 'items',
			label: __( 'Materials', 'kishkin-stocker' ),
			help: __(
				'Stock = how many you can make from materials now.',
				'kishkin-stocker'
			),
		},
		{
			value: 'ready_and_items',
			label: __( 'Ready units + materials', 'kishkin-stocker' ),
			help: __(
				'Stock = ready units on the shelf + how many you can make. Orders use ready units first.',
				'kishkin-stocker'
			),
		},
	];
}

/**
 * The mode the control shows: the merchant's pick, else the stored mode, else `items` once the product has a
 * composition (owner decision 3; mirrors `RequirementResolver::stock_mode()`).
 *
 * @param {Object}      args
 * @param {string|null} args.picked     Mode picked in this session.
 * @param {boolean}     args.stored     Whether a mode is stored.
 * @param {string}      args.storedMode Mode resolved at page load.
 * @param {boolean}     args.hasLines   Whether the effective composition is non-empty.
 * @return {string} Mode.
 */
export function displayedMode( { picked, stored, storedMode, hasLines } ) {
	if ( picked ) {
		return picked;
	}

	if ( stored ) {
		return storedMode;
	}

	return hasLines ? 'items' : 'off';
}

/**
 * What WooCommerce gets after saving.
 *
 * @param {Object}      args
 * @param {string}      args.mode           Selected mode.
 * @param {boolean}     args.hasLines       Effective composition non-empty.
 * @param {number|null} args.buildable      Preview buildable (null while an amount is invalid).
 * @param {boolean}     args.countingAtLoad Whether the product counted at page load.
 * @param {Object|null} args.ready          Ready units item at page load `{ itemId, units, status }`.
 * @param {number|null} args.currentStock   Own WooCommerce stock at page load.
 * @param {boolean}     args.readyFromStock "Count the current … as ready units" ticked.
 * @return {{counts: boolean, ready: number, shopStock: (number|null)}} Result.
 */
export function afterSaving( {
	mode,
	hasLines,
	buildable,
	countingAtLoad,
	ready,
	currentStock,
	readyFromStock,
} ) {
	const counts = 'off' !== mode && hasLines;

	if ( ! counts ) {
		return { counts, ready: 0, shopStock: null };
	}

	let readyUnits = 0;

	if ( 'ready_and_items' === mode ) {
		readyUnits =
			! countingAtLoad && readyFromStock && null !== currentStock
				? Math.max( 0, currentStock )
				: ( ready?.units ?? 0 );
	}

	return {
		counts,
		ready: readyUnits,
		shopStock: null === buildable ? null : readyUnits + buildable,
	};
}

const plain = ( text, tone = 'info' ) => ( {
	tone,
	text,
	offerReadyButton: false,
	offerCheckbox: false,
	offerTurnOff: false,
} );

/**
 * Notice for the change from the page-load state to the selected mode (spec §7.2), or null.
 *
 * @param {Object}      args
 * @param {string}      args.loadMode       Mode resolved at page load.
 * @param {string}      args.mode           Selected mode.
 * @param {boolean}     args.countingAtLoad Whether the product counted at page load.
 * @param {boolean}     args.hasLines       Effective composition non-empty.
 * @param {number|null} args.currentStock   Own WooCommerce stock at page load.
 * @param {Object|null} args.ready          Ready units item at page load.
 * @param {number|null} args.buildable      Preview buildable.
 * @param {Object}      args.after          `afterSaving()` result.
 * @return {Object|null} Notice.
 */
export function transitionNotice( {
	loadMode,
	mode,
	countingAtLoad,
	hasLines,
	currentStock,
	ready,
	buildable,
	after,
} ) {
	const recorded = ready?.units ?? 0;

	if ( countingAtLoad && ! hasLines ) {
		return {
			...plain(
				null === currentStock
					? __(
							'Without materials, Stocker stops changing this product’s stock.',
							'kishkin-stocker'
						)
					: sprintf(
							/* translators: %d: current stock quantity. */
							__(
								'Without materials, Stocker stops changing this product’s stock. The quantity stays at %d until you change it on the Inventory tab.',
								'kishkin-stocker'
							),
							currentStock
						),
				'warning'
			),
			offerTurnOff: true,
		};
	}

	if ( ! hasLines || null === buildable ) {
		return null;
	}

	if ( ! countingAtLoad ) {
		if ( 'items' === mode ) {
			return {
				...plain(
					null === currentStock
						? sprintf(
								/* translators: %d: units that can be made. */
								__(
									'After saving, the stock quantity is %d, the number you can make.',
									'kishkin-stocker'
								),
								buildable
							)
						: sprintf(
								/* translators: 1: current stock quantity, 2: units that can be made. */
								__(
									'After saving, the stock quantity changes from %1$d to %2$d, the number you can make.',
									'kishkin-stocker'
								),
								currentStock,
								buildable
							)
				),
				offerReadyButton: null !== currentStock && currentStock > 0,
			};
		}

		if ( 'ready_and_items' === mode ) {
			const sum = sprintf(
				/* translators: 1: ready units, 2: units that can be made, 3: shop stock. */
				__(
					'After saving: %1$d ready + %2$d can make = stock quantity %3$d.',
					'kishkin-stocker'
				),
				after.ready,
				buildable,
				after.shopStock
			);

			return null === currentStock
				? plain(
						`${ sum } ${ __( 'Ready units start at 0.', 'kishkin-stocker' ) }`
					)
				: { ...plain( sum ), offerCheckbox: true };
		}

		return null;
	}

	if ( 'off' === mode ) {
		const stays =
			null === currentStock
				? __(
						'Stocker stops changing this stock quantity.',
						'kishkin-stocker'
					)
				: sprintf(
						/* translators: %d: current stock quantity. */
						__(
							'Stocker stops changing this stock quantity. It stays at %d, and you can edit it on the Inventory tab.',
							'kishkin-stocker'
						),
						currentStock
					);

		return plain(
			recorded > 0
				? `${ stays } ${ sprintf(
						/* translators: %d: ready units. */
						_n(
							'%d ready unit stays recorded in Stocker.',
							'%d ready units stay recorded in Stocker.',
							recorded,
							'kishkin-stocker'
						),
						recorded
					) }`
				: stays
		);
	}

	if ( 'items' === loadMode && 'ready_and_items' === mode ) {
		return plain(
			recorded > 0
				? sprintf(
						/* translators: %d: ready units recorded earlier. */
						_n(
							'The %d ready unit recorded earlier counts again.',
							'The %d ready units recorded earlier count again.',
							recorded,
							'kishkin-stocker'
						),
						recorded
					)
				: sprintf(
						/* translators: %d: current stock quantity. */
						__(
							'Ready units start at 0: the %d in stock now is what you can make, not finished units. After saving, record finished units with Make units in Stocker.',
							'kishkin-stocker'
						),
						currentStock ?? buildable
					)
		);
	}

	if ( 'ready_and_items' === loadMode && 'items' === mode && recorded > 0 ) {
		return plain(
			sprintf(
				/* translators: %d: ready units. */
				_n(
					'%d ready unit won’t be counted in stock quantity. It stays in Stocker and counts again if you switch back.',
					'%d ready units won’t be counted in stock quantity. They stay in Stocker and count again if you switch back.',
					recorded,
					'kishkin-stocker'
				),
				recorded
			),
			'warning'
		);
	}

	return null;
}

/**
 * Label of "Count the current … as ready units".
 *
 * @param {number}      currentStock Own WooCommerce stock.
 * @param {Object|null} ready        Ready units item at page load.
 * @return {string} Label.
 */
export function readyCheckboxLabel( currentStock, ready ) {
	return ready && ready.units > 0
		? sprintf(
				/* translators: 1: current stock quantity, 2: ready units recorded earlier. */
				__(
					'Count the current %1$d in stock as ready units instead of the %2$d recorded earlier',
					'kishkin-stocker'
				),
				currentStock,
				ready.units
			)
		: sprintf(
				/* translators: %d: current stock quantity. */
				__(
					'Count the current %d in stock as ready units',
					'kishkin-stocker'
				),
				currentStock
			);
}
