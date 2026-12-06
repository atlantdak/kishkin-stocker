<?php
/**
 * Stocker - Product stock materialization.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Contracts\Registrable;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItem;
use Stocker\Integration\Logger;
use Stocker\Requirements\RequirementResolver;
use Throwable;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Writes WooCommerce stock of managed products from stock item availability.
 *
 * Syncs triggered by hooks and batches never throw (they run inside WooCommerce order and product
 * saves): a product that fails to materialize inline is logged (`Logger`) and queued on
 * `stocker_materialize_products`, and a failed lookup of the products that use a changed
 * stock item is logged and the changed item IDs are queued on `stocker_materialize_items`
 * (which products are unknown, so the item is queued instead). The Action Scheduler callbacks
 * `sync_now()` / `sync_items_now()` and `materialize()` itself still throw.
 *
 * @since 1.0.0
 */
final class MaterializationService implements Registrable {

	public const INLINE_LIMIT = 25;

	public const ASYNC_HOOK = 'stocker_materialize_products';

	public const ITEMS_HOOK = 'stocker_materialize_items';

	public const GROUP = 'stocker';

	/**
	 * Nesting depth of saves this service is making (product saves and variable parent syncs).
	 *
	 * @var int
	 */
	private int $writing = 0;

	/**
	 * Nesting depth of deferred batches.
	 *
	 * @var int
	 */
	private int $defer_depth = 0;

	/**
	 * Product IDs collected while deferred.
	 *
	 * @var array<int, true>
	 */
	private array $pending = array();

	/**
	 * Variable parents to sync once the current materialization run ends; null outside a run.
	 *
	 * @var array<int, true>|null
	 */
	private ?array $parents_to_sync = null;

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver   $resolver     Requirement resolver.
	 * @param RequirementRepository $requirements Requirement storage.
	 * @param AvailabilityService   $availability Availability.
	 * @param ProductRepository     $products     Batched product lookups.
	 * @param ReadyUnits            $ready        Ready units counted in shop stock.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly RequirementRepository $requirements,
		private readonly AvailabilityService $availability,
		private readonly ProductRepository $products,
		private readonly ReadyUnits $ready
	) {
	}

	/**
	 * Hooks stock changes and the background job.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'stocker_stock_changed', array( $this, 'on_stock_changed' ), 10, 1 );
		add_action( self::ASYNC_HOOK, array( $this, 'sync_now' ), 10, 1 );
		add_action( self::ITEMS_HOOK, array( $this, 'sync_items_now' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'on_product_saved' ), 20, 1 );
		add_action( 'shutdown', array( $this, 'flush_all' ) );
		// Queue runners and WP-CLI run many actions before shutdown; close what each one left open,
		// whether the action succeeded or failed.
		add_action( 'action_scheduler_after_execute', array( $this, 'flush_all' ), 10, 0 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'flush_all' ), 10, 0 );
	}

	/**
	 * Whether a product save in progress was started by this service.
	 *
	 * @since 1.0.0
	 */
	public function is_writing(): bool {
		return $this->writing > 0;
	}

	/**
	 * Whether a batch is open. Diagnostics: the integration suite asserts every test leaves it closed.
	 *
	 * @since 1.0.0
	 */
	public function is_deferred(): bool {
		return $this->defer_depth > 0;
	}

	/**
	 * Whether product IDs are waiting for a batch to close. Diagnostics, like is_deferred().
	 *
	 * @since 1.0.0
	 */
	public function has_pending(): bool {
		return array() !== $this->pending;
	}

	/**
	 * Starts (or nests) a batch: syncs are collected until the outermost flush.
	 *
	 * @since 1.0.0
	 */
	public function defer(): void {
		++$this->defer_depth;
	}

	/**
	 * Ends one batch level; the outermost level syncs every collected product once.
	 *
	 * @since 1.0.0
	 */
	public function flush(): void {
		if ( $this->defer_depth > 0 ) {
			--$this->defer_depth;
		}

		if ( $this->defer_depth > 0 || array() === $this->pending ) {
			return;
		}

		$product_ids   = array_keys( $this->pending );
		$this->pending = array();
		$this->sync( $product_ids );
	}

	/**
	 * Closes every open batch and syncs what is pending. Safety net at request shutdown and after
	 * each Action Scheduler action, for a batch whose closing WooCommerce action never fired.
	 *
	 * @since 1.0.0
	 */
	public function flush_all(): void {
		$this->defer_depth = min( $this->defer_depth, 1 );
		$this->flush();
	}

	/**
	 * Re-materializes a managed product saved by someone else (e.g. a manual stock edit).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $product_id Saved product or variation ID.
	 */
	public function on_product_saved( mixed $product_id ): void {
		if ( $this->is_writing() || absint( $product_id ) <= 0 ) {
			return;
		}

		$this->sync( array( absint( $product_id ) ) );
	}

	/**
	 * Re-materializes products that depend on a changed stock item.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItem $item Changed item.
	 */
	public function on_stock_changed( StockItem $item ): void {
		$item_ids = array( $item->id );

		try {
			$this->sync_for_items( $item_ids );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not update the products that use stock item %d', $item->id ), $e, array( 'item_id' => $item->id ) );
			$this->enqueue_items( $item_ids );
		}
	}

	/**
	 * Re-materializes products that depend on any of the items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 *
	 * @phpstan-param list<int> $item_ids
	 *
	 * @throws \Stocker\Database\DatabaseException When the dependency lookup fails.
	 */
	public function sync_for_items( array $item_ids ): void {
		$product_ids = array_merge( $this->requirements->product_ids_for_items( $item_ids ), $this->ready->product_ids( $item_ids ) );

		$this->sync( $this->affected_product_ids( $product_ids ) );
	}

	/**
	 * Re-materializes a product whose requirements just changed, together with the variations of a variable parent.
	 * Never throws: when the variation lookup fails, the failure is logged, the product itself is still synced, and the
	 * products using its stock items are queued for the background dependency repair (which also reaches the variations).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product, variable parent or variation ID.
	 */
	public function sync_with_variations( int $product_id ): void {
		try {
			$this->sync( $this->affected_product_ids( array( $product_id ) ) );
			return;
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not find the variations to update after the stock items of product %d changed', $product_id ), $e, array( 'product_id' => $product_id ) );
		}

		$this->sync( array( $product_id ) );

		try {
			$this->enqueue_items(
				array_map( static fn ( Requirement $line ): int => $line->item_id, $this->requirements->lines_for_product( $product_id ) )
			);
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not queue the repair of the variations of product %d', $product_id ), $e, array( 'product_id' => $product_id ) );
		}
	}

	/**
	 * Adds the variations of variable parents, whose requirements they inherit or extend.
	 *
	 * One query for all IDs (`ProductRepository::variation_ids_for_parents()`); no product is
	 * loaded, so the cost does not grow with the number of dependent products.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product IDs.
	 * @return array Unique IDs, ascending.
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return list<int>
	 *
	 * @throws \Stocker\Database\DatabaseException When the variation lookup fails.
	 */
	public function affected_product_ids( array $product_ids ): array {
		$product_ids = array_map( 'intval', $product_ids );
		$ids         = array_values( array_unique( array_merge( $product_ids, $this->products->variation_ids_for_parents( $product_ids ) ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Materializes products inline when few, otherwise in background chunks. Never throws: an
	 * inline failure is logged and that product queued for the background job.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product IDs.
	 * @return array Product IDs that failed to materialize inline and were queued for retry; empty
	 *               when nothing failed, when the IDs were only collected into an open batch, or
	 *               when the whole set was queued as a background batch outright.
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return list<int>
	 */
	public function sync( array $product_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );
		sort( $ids );

		if ( $this->defer_depth > 0 ) {
			foreach ( $ids as $id ) {
				$this->pending[ $id ] = true;
			}
			return array();
		}

		if ( count( $ids ) > self::INLINE_LIMIT ) {
			$this->enqueue( $ids );
			return array();
		}

		$failed = $this->materialize_run( $ids, true );

		if ( array() !== $failed ) {
			$this->enqueue( $failed );
		}

		return $failed;
	}

	/**
	 * Materializes products immediately. Action Scheduler callback; throws on the first failure so
	 * Action Scheduler records it.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product IDs.
	 *
	 * @phpstan-param array<int|string> $product_ids
	 */
	public function sync_now( array $product_ids ): void {
		$this->materialize_run( array_values( array_map( 'intval', $product_ids ) ), false );
	}

	/**
	 * Re-materializes the products that depend on stock items whose dependency lookup previously
	 * failed. Action Scheduler callback; may throw so Action Scheduler records the failure.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 *
	 * @phpstan-param array<int|string> $item_ids
	 *
	 * @throws \Stocker\Database\DatabaseException When the dependency lookup fails again.
	 */
	public function sync_items_now( array $item_ids ): void {
		$this->sync_for_items( array_values( array_map( 'intval', $item_ids ) ) );
	}

	/**
	 * Computes ready units + buildable units and writes them as the product's WooCommerce stock.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 * @return int|null Stock written, or null when the product does not count.
	 */
	public function materialize( int $product_id ): ?int {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product || ! $this->resolver->is_managed( $product ) ) {
			return null;
		}

		// Plain item stock: WooCommerce product stock ignores checkout reservations (see plan Architecture).
		$buildable = $this->availability->for_requirements( $this->resolver->for_product( $product ), 0, false )->buildable;

		if ( null === $buildable ) {
			return null;
		}

		$ready = $this->ready->units( $product );
		$stock = $ready + $buildable;

		$current   = $product->get_stock_quantity();
		$unchanged = true === $product->get_manage_stock() && null !== $current && (float) $current === (float) $stock && $this->stock_status_is_current( $product );

		if ( ! $unchanged ) {
			++$this->writing;

			try {
				$product->set_manage_stock( true );
				$product->set_stock_quantity( $stock );
				$product->save();

				if ( $product instanceof WC_Product_Variation ) {
					$this->sync_parent( $product->get_parent_id() );
				}
			} finally {
				--$this->writing;
			}
		}

		/**
		 * Fires after Stocker computed (and, when it changed, saved) a counting product's stock.
		 *
		 * @since 1.0.0
		 *
		 * @param WC_Product $product Product or variation.
		 * @param int        $stock   Stock quantity written: ready units + units buildable from stock items.
		 * @param int        $ready   Ready units included in `$stock` (0 unless the mode is `ready_and_items`).
		 */
		do_action( 'stocker_product_materialized', $product, $stock, $ready );

		return $stock;
	}

	/**
	 * Whether WooCommerce's own stock status rule (`WC_Product::validate_props()`) keeps the saved status. It can
	 * change while the quantity doesn't, e.g. after the backorder policy changed. Runs on the loaded copy; the
	 * caller saves only when this is false.
	 *
	 * @param WC_Product $product Product or variation with stock management on.
	 */
	private function stock_status_is_current( WC_Product $product ): bool {
		$product->validate_props();

		return ! array_key_exists( 'stock_status', $product->get_changes() );
	}

	/**
	 * Materializes products, then syncs each variable parent whose variations changed, once.
	 *
	 * @param array $ids            Product IDs.
	 * @param bool  $catch_failures True: log a failing product and continue (the IDs are returned for
	 *                              queueing); false: the first failure is thrown.
	 * @return array Product IDs that failed to materialize.
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<int>
	 *
	 * @throws Throwable When $catch_failures is false and a product fails to materialize.
	 */
	private function materialize_run( array $ids, bool $catch_failures ): array {
		$outer  = null === $this->parents_to_sync;
		$failed = array();

		if ( $outer ) {
			$this->parents_to_sync = array();
		}

		try {
			foreach ( $ids as $id ) {
				if ( ! $catch_failures ) {
					$this->materialize( $id );
					continue;
				}

				try {
					$this->materialize( $id );
				} catch ( Throwable $e ) {
					Logger::error( sprintf( 'Could not materialize product %d', $id ), $e, array( 'product_id' => $id ) );
					$failed[] = $id;
				}
			}
		} catch ( Throwable $e ) {
			// Only reached when failures are not caught per product: sync what was collected before
			// this product failed (each parent failure logged, never masking the original failure),
			// then rethrow it.
			if ( $outer ) {
				foreach ( $this->end_parent_collection() as $parent_id ) {
					$this->sync_parent_now( $parent_id, true );
				}
			}

			throw $e;
		}//end try

		if ( ! $outer ) {
			return $failed;
		}

		foreach ( $this->end_parent_collection() as $parent_id ) {
			$this->sync_parent_now( $parent_id, $catch_failures );
		}

		return $failed;
	}

	/**
	 * Ends the current run's collection of variable parents and returns the parents collected by
	 * the variations it saved.
	 *
	 * @return array Variable product IDs.
	 *
	 * @phpstan-return list<int>
	 */
	private function end_parent_collection(): array {
		$parents               = array_keys( $this->parents_to_sync ?? array() );
		$this->parents_to_sync = null;

		return $parents;
	}

	/**
	 * Syncs a variation's parent now, or once at the end of the current materialization run.
	 *
	 * @param int $parent_id Variable product ID.
	 */
	private function sync_parent( int $parent_id ): void {
		if ( null !== $this->parents_to_sync ) {
			$this->parents_to_sync[ $parent_id ] = true;
			return;
		}

		WC_Product_Variable::sync( $parent_id );
	}

	/**
	 * Syncs a variable parent's stock status from its variations, as this service's own save.
	 *
	 * @param int  $parent_id      Variable product ID.
	 * @param bool $catch_failures Log a failure instead of throwing it.
	 *
	 * @throws Throwable When the sync fails and $catch_failures is false.
	 */
	private function sync_parent_now( int $parent_id, bool $catch_failures ): void {
		++$this->writing;

		try {
			WC_Product_Variable::sync( $parent_id );
		} catch ( Throwable $e ) {
			if ( ! $catch_failures ) {
				throw $e;
			}

			Logger::error( sprintf( 'Could not sync the stock status of variable product %d', $parent_id ), $e, array( 'product_id' => $parent_id ) );
		} finally {
			--$this->writing;
		}
	}

	/**
	 * Products waiting in background materialization batches.
	 *
	 * Reads with the default `OBJECT` return format: `as_get_scheduled_actions()`'s `ARRAY_A` format
	 * converts each action with `get_object_vars()` called from function scope, which cannot see
	 * `ActionScheduler_Action::$args` (a protected property), so the converted array has no `args`
	 * key at all and pending IDs would always come back empty.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 *
	 * @phpstan-return list<int>
	 */
	public function pending_product_ids(): array {
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => self::ASYNC_HOOK,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		$ids     = array();

		foreach ( $actions as $action ) {
			if ( ! $action instanceof \ActionScheduler_Action ) {
				continue;
			}

			$args  = $action->get_args();
			$chunk = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : array();

			foreach ( $chunk as $id ) {
				if ( is_numeric( $id ) ) {
					$ids[ (int) $id ] = true;
				}
			}
		}

		$list = array_keys( $ids );
		sort( $list );

		return $list;
	}

	/**
	 * Queues products for the background job in chunks, skipping chunks already pending. Never
	 * throws: a failure to queue is logged.
	 *
	 * @param array $product_ids Product IDs, ascending.
	 *
	 * @phpstan-param list<int> $product_ids
	 */
	private function enqueue( array $product_ids ): void {
		foreach ( array_chunk( $product_ids, self::INLINE_LIMIT ) as $chunk ) {
			$args = array( $chunk );

			try {
				if ( ! as_has_scheduled_action( self::ASYNC_HOOK, $args, self::GROUP ) ) {
					as_enqueue_async_action( self::ASYNC_HOOK, $args, self::GROUP );
				}
			} catch ( Throwable $e ) {
				Logger::error( sprintf( 'Could not queue the materialization of products %s', implode( ', ', $chunk ) ), $e, array( 'product_ids' => $chunk ) );
			}
		}
	}

	/**
	 * Queues stock item IDs for a dependency-lookup repair, once (unique pending action): a second
	 * failure for the same items does not duplicate it. Never throws: a failure to queue is logged.
	 *
	 * @param array $item_ids Stock item IDs.
	 *
	 * @phpstan-param list<int> $item_ids
	 */
	private function enqueue_items( array $item_ids ): void {
		$ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );
		sort( $ids );

		if ( array() === $ids ) {
			return;
		}

		try {
			$args = array( $ids );

			if ( ! as_has_scheduled_action( self::ITEMS_HOOK, $args, self::GROUP ) ) {
				as_enqueue_async_action( self::ITEMS_HOOK, $args, self::GROUP, true );
			}
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not queue the materialization of stock items %s', implode( ', ', $ids ) ), $e, array( 'item_ids' => $ids ) );
		}
	}
}
