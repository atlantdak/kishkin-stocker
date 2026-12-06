<?php
/**
 * Stocker - Shortage.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A stock item that cannot cover the required quantity.
 *
 * @since 1.0.0
 */
final class Shortage {

	/**
	 * Constructor.
	 *
	 * @param int      $item_id   Stock item ID.
	 * @param Quantity $required  Required quantity.
	 * @param Quantity $available Available quantity (may be negative).
	 */
	public function __construct(
		public readonly int $item_id,
		public readonly Quantity $required,
		public readonly Quantity $available
	) {
	}

	/**
	 * Quantity that is missing.
	 *
	 * @since 1.0.0
	 */
	public function missing(): Quantity {
		return $this->required->subtract( $this->available );
	}
}
