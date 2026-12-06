/**
 * Shared wiring behind the product and variation panels' Shop stock control: the "count the current stock
 * as ready units" hidden-field effect and the "Turn off stock management" action (spec §7.2, §7.3).
 */

/**
 * WordPress dependencies
 */
import { useEffect } from '@wordpress/element';

/**
 * Writes the ready-from-stock hidden fields whenever the merchant's mode pick, the ready-from-stock
 * checkbox, or the page-load state that decides them, changes. Never posts a shown value without an own
 * stock quantity (0.7 review): `write()` only ever receives `''` for `shown` when `currentStock` is null,
 * so a mismatch notice on save is impossible.
 *
 * @param {Object}      args
 * @param {string|null} args.picked         Mode picked in this session, or null before any pick.
 * @param {boolean}     args.counting       Whether the product or variation counted at page load.
 * @param {number|null} args.currentStock   Own WooCommerce stock at page load.
 * @param {boolean}     args.readyFromStock "Count the current … as ready units" ticked.
 * @param {Function}    args.write          `( fromStock: '0'|'1', shown: string ) => void`.
 */
export function useReadyFromStock( {
	picked,
	counting,
	currentStock,
	readyFromStock,
	write,
} ) {
	useEffect( () => {
		if ( null === picked ) {
			return;
		}
		const current = currentStock ?? null;
		const fromStock =
			'ready_and_items' === picked &&
			! counting &&
			readyFromStock &&
			null !== current;
		write(
			fromStock ? '1' : '0',
			fromStock ? String( Math.max( 0, current ) ) : ''
		);
	}, [ picked, counting, currentStock, readyFromStock, write ] );
}

/**
 * Unticks a native "Manage stock" checkbox and fires its `change` event, so WooCommerce's own listeners
 * (and the panel's own lock effect) pick it up. Writes nothing else: the hidden fields are saved only when
 * the merchant presses Update.
 *
 * @param {HTMLInputElement|null} checkbox The "Manage stock" checkbox, or null when not found.
 */
export function turnOffManageStock( checkbox ) {
	if ( checkbox && checkbox.checked ) {
		checkbox.checked = false;
		checkbox.dispatchEvent(
			new window.Event( 'change', { bubbles: true } )
		);
	}
}
