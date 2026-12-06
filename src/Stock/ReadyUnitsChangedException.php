<?php
/**
 * Stocker - Ready units changed since they were read.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Domain\StockItem;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Make units refused: the ready units item's stock no longer matches what the merchant saw.
 *
 * @since 1.0.0
 */
final class ReadyUnitsChangedException extends RuntimeException {

	/**
	 * Constructor.
	 *
	 * @param StockItem $item Current ready units item.
	 */
	public function __construct( private readonly StockItem $item ) {
		parent::__construct( 'Ready units changed since they were read.' );
	}

	/**
	 * Current ready units item.
	 *
	 * @since 1.0.0
	 */
	public function item(): StockItem {
		return $this->item;
	}
}
