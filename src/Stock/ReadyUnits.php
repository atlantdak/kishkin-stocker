<?php
/**
 * Stocker - Ready units lookups.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemStatus;
use Stocker\Requirements\RequirementResolver;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the ready units item of a product and how many ready units count. Runs no filters, so it is safe before
 * and around row locks; callers decide "counting" with `RequirementResolver::is_managed()`.
 *
 * @since 1.0.0
 */
final class ReadyUnits {

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver $resolver Stored stock mode.
	 * @param StockItemRepository $items    Items.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly StockItemRepository $items
	) {
	}

	/**
	 * The product's ready units item, whatever its status or the product's mode.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @throws \Stocker\Database\DatabaseException When the read fails.
	 */
	public function item( WC_Product $product ): ?StockItem {
		return $this->items->find_by_product( $product->get_id() );
	}

	/**
	 * The ready units item whose stock counts: stored mode `ready_and_items` and an active item.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation that counts (`is_managed()`).
	 *
	 * @throws \Stocker\Database\DatabaseException When the read fails.
	 */
	public function counted_item( WC_Product $product ): ?StockItem {
		if ( RequirementResolver::STOCK_READY !== $this->resolver->stored_stock_mode( $product ) ) {
			return null;
		}

		$item = $this->item( $product );

		return null !== $item && StockItemStatus::Active === $item->status ? $item : null;
	}

	/**
	 * Whole ready units that count for a counting product; 0 when none do.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation that counts (`is_managed()`).
	 *
	 * @throws \Stocker\Database\DatabaseException When the read fails.
	 */
	public function units( WC_Product $product ): int {
		$item = $this->counted_item( $product );

		return null === $item ? 0 : $item->stock->divide_floor( Quantity::from_int( 1 ) );
	}

	/**
	 * Products whose ready units items are among the given stock items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 * @return array Product IDs, ascending.
	 *
	 * @phpstan-param list<int> $item_ids
	 * @phpstan-return list<int>
	 *
	 * @throws \Stocker\Database\DatabaseException When the read fails.
	 */
	public function product_ids( array $item_ids ): array {
		return $this->items->product_ids_for_ready_items( $item_ids );
	}
}
