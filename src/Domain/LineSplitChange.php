<?php
/**
 * Stocker - Stock changes of one order line reconciliation.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Product units to move for one reconciliation of an order line, and the line's next split. Every quantity is
 * zero or positive; material quantities are product units (multiply by the snapshot per unit).
 *
 * @since 1.0.0
 */
final class LineSplitChange {

	/**
	 * Constructor.
	 *
	 * @param LineSplit $next             State to store.
	 * @param Quantity  $take_ready       Units taken from the ready units item (increase).
	 * @param Quantity  $make             Units made from stock items (increase).
	 * @param Quantity  $refund_to_ready  Refunded units put into the ready units item (ready line).
	 * @param Quantity  $refund_materials Refunded units whose stock items go back (items line).
	 * @param Quantity  $return_materials Other decrease: units whose stock items go back.
	 * @param Quantity  $return_ready     Other decrease: units put back into the ready units item.
	 */
	public function __construct(
		public readonly LineSplit $next,
		public readonly Quantity $take_ready,
		public readonly Quantity $make,
		public readonly Quantity $refund_to_ready,
		public readonly Quantity $refund_materials,
		public readonly Quantity $return_materials,
		public readonly Quantity $return_ready
	) {
	}

	/**
	 * Whether any stock item changes.
	 *
	 * @since 1.0.0
	 */
	public function moves_stock(): bool {
		foreach ( array( $this->take_ready, $this->make, $this->refund_to_ready, $this->refund_materials, $this->return_materials, $this->return_ready ) as $units ) {
			if ( ! $units->is_zero() ) {
				return true;
			}
		}

		return false;
	}
}
