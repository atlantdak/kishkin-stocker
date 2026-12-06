<?php
/**
 * Stocker - Not enough stock items to make units.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Make units refused: one or more stock items have less than the units need. Nothing was written.
 *
 * @since 1.0.0
 */
final class InsufficientStockException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param array $shortages Every short stock item.
	 *
	 * @phpstan-param list<array{item_id: int, name: string|null, unit: string|null, needed: string, stock: string}> $shortages
	 */
	public function __construct( private readonly array $shortages ) {
		parent::__construct( 'Not enough stock items to make these units.' );
	}

	/**
	 * Every short stock item with what the units need and its stock (archived or missing items count as 0).
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 *
	 * @phpstan-return list<array{item_id: int, name: string|null, unit: string|null, needed: string, stock: string}>
	 */
	public function shortages(): array {
		return $this->shortages;
	}
}
