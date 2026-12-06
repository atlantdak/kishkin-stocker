<?php
/**
 * Stocker - Availability calculator.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Computes buildable units as the minimum over required items of floor(available / per unit).
 *
 * @since 1.0.0
 */
final class AvailabilityCalculator {

	/**
	 * Calculates availability.
	 *
	 * @since 1.0.0
	 *
	 * @param RequirementSet       $requirements Requirements per product unit.
	 * @param array<int, Quantity> $available    Available quantity per item ID (stock minus holds); missing = zero.
	 */
	public function calculate( RequirementSet $requirements, array $available ): Availability {
		$buildable  = null;
		$bottleneck = null;

		foreach ( $requirements->all() as $item_id => $requirement ) {
			$units = ( $available[ $item_id ] ?? Quantity::zero() )->divide_floor( $requirement->quantity );

			if ( null === $buildable || $units < $buildable ) {
				$buildable  = $units;
				$bottleneck = $item_id;
			}
		}

		return new Availability( $buildable, $bottleneck );
	}
}
