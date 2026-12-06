<?php
/**
 * Stocker - Availability result.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * How many product units can be built and which item limits it.
 *
 * @since 1.0.0
 */
final class Availability {

	/**
	 * Constructor.
	 *
	 * @param int|null $buildable          Whole units; null when the product has no requirements.
	 * @param int|null $bottleneck_item_id Limiting stock item.
	 */
	public function __construct(
		public readonly ?int $buildable,
		public readonly ?int $bottleneck_item_id
	) {
	}
}
