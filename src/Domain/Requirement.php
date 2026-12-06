<?php
/**
 * Stocker - Requirement.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Quantity of one stock item consumed per unit of a product.
 *
 * @api
 *
 * @since 1.0.0
 */
final class Requirement {

	/**
	 * Constructor.
	 *
	 * @param int      $item_id  Stock item ID.
	 * @param Quantity $quantity Positive quantity per product unit.
	 *
	 * @throws InvalidArgumentException When the item ID or quantity is invalid.
	 */
	public function __construct(
		public readonly int $item_id,
		public readonly Quantity $quantity
	) {
		if ( $item_id < 1 ) {
			throw new InvalidArgumentException( 'Stock item ID must be positive.' );
		}

		if ( ! $quantity->is_positive() ) {
			throw new InvalidArgumentException( 'Requirement quantity must be positive.' );
		}
	}
}
