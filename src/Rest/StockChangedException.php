<?php
/**
 * Stocker - Stock changed since the client read it.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a stock change carries an `expected_stock` that no longer matches.
 *
 * @since 1.0.0
 */
final class StockChangedException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $item Current serialized item.
	 */
	public function __construct( private readonly array $item ) {
		parent::__construct( 'Stock changed since it was read.' );
	}

	/**
	 * Current serialized item.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function item(): array {
		return $this->item;
	}
}
