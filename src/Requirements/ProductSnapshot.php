<?php
/**
 * Stocker - Materialized product snapshot.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItemStatus;
use Stocker\Stock\MaterializationService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * What every product with a composition makes, read from the stock `MaterializationService` last wrote to
 * WooCommerce instead of resolving each composition live (`ProductBreakdown`).
 *
 * The number of queries against the `stocker_*` tables is constant in the number of products: the stored
 * requirement lines are primed once, the ready units items are read once. The two figures differ from the live
 * breakdown only while a sync is pending (batches above `MaterializationService::INLINE_LIMIT`); holds are ignored,
 * as in `ProductBreakdown` with `subtract_holds = false`.
 *
 * Internal; exposed to add-ons through `Api::product_snapshot()`.
 *
 * @since 1.0.0
 */
final class ProductSnapshot {

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements    Requirement storage.
	 * @param MaterializationService $materialization Parent to variation expansion.
	 * @param RequirementResolver    $resolver        Resolver.
	 * @param StockItemRepository    $items           Items.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly MaterializationService $materialization,
		private readonly RequirementResolver $resolver,
		private readonly StockItemRepository $items
	) {
	}

	/**
	 * One row per product or variation with a stored composition (variable parents included, as not counting),
	 * ascending by product ID.
	 *
	 * `ready` is the whole ready units that count (mode `ready_and_items`, active item), else 0. `shop_stock` is the
	 * stock WooCommerce holds for a counting product, `buildable` that stock minus `ready`; both are null when the
	 * product does not count.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-return list<array{product_id: int, stock_mode: string, counting: bool, shop_stock: int|null, ready: int, buildable: int|null}>
	 *
	 * @throws \Stocker\Database\DatabaseException When a read fails.
	 */
	public function rows(): array {
		$ids = $this->materialization->affected_product_ids( $this->requirements->product_ids() );

		if ( array() === $ids ) {
			return array();
		}

		_prime_post_caches( $ids, true, true );

		// The memo serves this read only: dropped on the way out, so a long-lived process (Action Scheduler, WP-CLI)
		// never reads stale compositions afterwards.
		try {
			$this->requirements->prime( $ids );
			$ready_items = $this->items->find_by_products( $ids );
			$rows        = array();

			foreach ( $ids as $product_id ) {
				$product = wc_get_product( $product_id );

				if ( ! $product instanceof WC_Product ) {
					continue;
				}

				$counting   = $this->resolver->is_managed( $product );
				$mode       = $this->resolver->stock_mode( $product );
				$ready_item = RequirementResolver::STOCK_READY === $mode ? ( $ready_items[ $product_id ] ?? null ) : null;
				$ready      = null !== $ready_item && StockItemStatus::Active === $ready_item->status ? $ready_item->stock->divide_floor( Quantity::from_int( 1 ) ) : 0;
				$shop_stock = $counting ? (int) $product->get_stock_quantity() : null;

				$rows[] = array(
					'product_id' => $product_id,
					'stock_mode' => $mode,
					'counting'   => $counting,
					'shop_stock' => $shop_stock,
					'ready'      => $ready,
					'buildable'  => null === $shop_stock ? null : max( 0, $shop_stock - $ready ),
				);
			}//end foreach
		} finally {
			$this->requirements->forget_primed();
		}//end try

		return $rows;
	}

	/**
	 * How many products count and how many of those cannot be made now.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, int>
	 *
	 * @phpstan-return array{products_managed: int, products_blocked: int}
	 *
	 * @throws \Stocker\Database\DatabaseException When a read fails.
	 */
	public function counts(): array {
		return self::counts_of( $this->rows() );
	}

	/**
	 * {@see counts()} of rows already read, so a caller that needs the rows too reads them once.
	 *
	 * @since 1.1.0
	 *
	 * @param array $rows Rows from {@see rows()}.
	 * @return array<string, int>
	 *
	 * @phpstan-param list<array{product_id: int, stock_mode: string, counting: bool, shop_stock: int|null, ready: int, buildable: int|null}> $rows
	 * @phpstan-return array{products_managed: int, products_blocked: int}
	 */
	public static function counts_of( array $rows ): array {
		$managed = 0;
		$blocked = 0;

		foreach ( $rows as $row ) {
			if ( ! $row['counting'] ) {
				continue;
			}

			++$managed;

			if ( 0 === $row['buildable'] ) {
				++$blocked;
			}
		}

		return array(
			'products_managed' => $managed,
			'products_blocked' => $blocked,
		);
	}
}
