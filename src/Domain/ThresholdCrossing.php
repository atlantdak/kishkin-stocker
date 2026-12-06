<?php
/**
 * Stocker - Downward stock threshold crossing.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether one stock movement took an item from above its low stock level (or above zero) to at or below it.
 *
 * @since 1.0.0
 */
final class ThresholdCrossing {

	/**
	 * Checks one movement.
	 *
	 * @since 1.0.0
	 *
	 * @param Quantity|null $low_stock   Item's low stock level; null when it has none.
	 * @param Quantity      $delta       Signed change.
	 * @param Quantity      $stock_after Stock after the change.
	 */
	public static function crossed( ?Quantity $low_stock, Quantity $delta, Quantity $stock_after ): bool {
		if ( ! $delta->is_negative() ) {
			return false;
		}

		$before = $stock_after->subtract( $delta );

		if ( $before->is_positive() && ! $stock_after->is_positive() ) {
			return true;
		}

		return null !== $low_stock && $before->greater_than( $low_stock ) && ! $stock_after->greater_than( $low_stock );
	}
}
