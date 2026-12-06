<?php
/**
 * Stocker - Stock changed under the row lock since the caller last saw it.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Domain\StockItem;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A stock write carried an expected stock that no longer matched the value found under the row
 * lock (`StockItemRepository::lock_stock()`), so the caller's assumption was stale.
 *
 * @since 1.0.0
 */
final class StockChangedException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param StockItem $item Current item, read inside the same transaction as the lock.
	 */
	public function __construct( private readonly StockItem $item ) {
		parent::__construct( 'Stock changed since it was read.' );
	}

	/**
	 * Current item.
	 *
	 * @since 1.0.0
	 */
	public function item(): StockItem {
		return $this->item;
	}
}
