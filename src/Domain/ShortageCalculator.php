<?php
/**
 * Stocker - Shortage calculator.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Compares required and available quantities per stock item.
 *
 * @since 1.0.0
 */
final class ShortageCalculator {

	/**
	 * Shortages where the required quantity exceeds availability.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, Quantity> $required  Item ID => required quantity.
	 * @param array<int, Quantity> $available Item ID => available quantity; missing = zero.
	 * @return list<Shortage> Ascending by item ID.
	 */
	public function calculate( array $required, array $available ): array {
		ksort( $required );

		$shortages = array();

		foreach ( $required as $item_id => $quantity ) {
			if ( ! $quantity->is_positive() ) {
				continue;
			}

			$have = $available[ $item_id ] ?? Quantity::zero();

			if ( $quantity->greater_than( $have ) ) {
				$shortages[] = new Shortage( $item_id, $quantity, $have );
			}
		}

		return $shortages;
	}
}
