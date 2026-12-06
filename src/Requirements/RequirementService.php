<?php
/**
 * Stocker - Requirement service.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Contracts\Registrable;
use Stocker\Database\DatabaseException;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Database\Transaction;
use Stocker\Domain\CompositionChangedException;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Integration\Logger;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ProductStockService;
use Throwable;
use WP_Post;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Saves requirement lines (and a variation's composition mode) for products and keeps storage clean when products
 * are deleted. It is the only writer of both.
 *
 * @since 1.0.0
 */
final class RequirementService implements Registrable {

	/**
	 * Variation modes a stored value may hold.
	 */
	private const MODES = array( RequirementResolver::MODE_INHERIT, RequirementResolver::MODE_EXTEND, RequirementResolver::MODE_OVERRIDE );

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements    Requirement storage.
	 * @param StockItemRepository    $items           Items.
	 * @param MaterializationService $materialization Materialization.
	 * @param ProductRepository      $products        Product lookups, the composition lock and uncached meta reads.
	 * @param Transaction            $transaction     Transactions; owns the after-commit work of a save.
	 * @param DeadlockRetry          $retry           Retries the locked save on a deadlock when outermost.
	 * @param ProductStockService    $product_stock   Keeps the ready units item named after the product.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly StockItemRepository $items,
		private readonly MaterializationService $materialization,
		private readonly ProductRepository $products,
		private readonly Transaction $transaction,
		private readonly DeadlockRetry $retry,
		private readonly ProductStockService $product_stock
	) {
	}

	/**
	 * Hooks product deletion.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'before_delete_post', array( $this, 'on_post_deleted' ), 10, 2 );
	}

	/**
	 * Replaces a product's requirement lines and re-materializes affected products.
	 *
	 * Delegates to {@see save_composition()} and keeps the stored variation mode.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $product_id Product, variable parent or variation ID.
	 * @param array $lines      Ordered lines.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @throws NotFoundException   When the product does not exist.
	 * @throws ValidationException When an item does not exist or appears twice.
	 */
	public function save( int $product_id, array $lines ): void {
		$this->save_composition( $product_id, $lines, null, null );
	}

	/**
	 * Saves a product's own requirement lines and, for a variation, its composition mode in one locked
	 * transaction, then re-materializes after the outermost commit.
	 *
	 * The product's post row is locked (`SELECT … FOR UPDATE`) first, so concurrent saves of one product queue
	 * up and the fingerprint check below compares what is stored at that moment. Lock order: the post row, the
	 * components' item rows in ascending ID order, then the requirement rows. Materialization never runs inside the
	 * transaction, honours `defer()` / `batch()` and runs once an enclosing transaction commits. The stock mode is never touched. Do not call this inside a
	 * transaction of your own.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param int         $product_id           Product, variable parent or variation ID.
	 * @param array       $lines                The new ordered lines.
	 * @param string|null $variation_mode       New variation mode (`inherit`, `extend`, `override`) for a variation;
	 *                                          null keeps the stored mode.
	 * @param string|null $expected_fingerprint {@see fingerprint()} the caller read; null skips the check.
	 * @return string The new fingerprint.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @throws NotFoundException           When the product does not exist.
	 * @throws CompositionChangedException When the stored composition no longer matches `$expected_fingerprint`.
	 * @throws ValidationException         With `requirements` (`unknown_item`, `archived_item`, `ready_units_item`,
	 *                                     `duplicate_item`) or `variation_mode` (`not_variation`, `invalid`).
	 * @throws DatabaseException           When a query fails (including a lock wait timeout).
	 */
	public function save_composition( int $product_id, array $lines, ?string $variation_mode = null, ?string $expected_fingerprint = null ): string {
		$fingerprint = $this->retry->run(
			function () use ( $product_id, $lines, $variation_mode, $expected_fingerprint ): string {
				return $this->write_locked( $product_id, $lines, $variation_mode, $expected_fingerprint );
			}
		);

		// Registered after the locked run: it fires at once at depth 0 and waits for an enclosing transaction's
		// outermost commit otherwise (a rolled back outer level discards it). One callback each, so a failing
		// step never skips the next.
		$this->transaction->after_commit(
			static function () use ( $product_id ): void {
				clean_post_cache( $product_id );
				wc_delete_product_transients( $product_id );
			}
		);
		$this->transaction->after_commit(
			function () use ( $product_id ): void {
				$this->materialization->sync_with_variations( $product_id );
			}
		);
		$this->transaction->after_commit(
			function () use ( $product_id ): void {
				$product = wc_get_product( $product_id );

				if ( $product instanceof WC_Product ) {
					$this->product_stock->refresh_name( $product );
				}
			}
		);

		return $fingerprint;
	}

	/**
	 * Fingerprint of what is stored now: the product's own lines and its own variation mode.
	 *
	 * Uncached reads: never the {@see RequirementRepository::prime()} memo, never the meta cache.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product, variable parent or variation ID.
	 *
	 * @throws DatabaseException When a read fails.
	 */
	public function fingerprint( int $product_id ): string {
		return CompositionFingerprint::of( $this->requirements->read_own_lines( $product_id ), $this->stored_mode( $product_id ) );
	}

	/**
	 * {@see fingerprint()} of several products: one requirements query and one postmeta query for all of them.
	 *
	 * Same uncached reads as the single method, so every value equals the one-by-one result. An ID without a
	 * product (deleted, or another post type) gets the fingerprint of whatever rows are still stored for it,
	 * normally the empty composition.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Unique product, variable parent or variation IDs.
	 * @return array<int, string> Keyed by every given ID.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When a read fails.
	 */
	public function fingerprints( array $product_ids ): array {
		$lines   = $this->requirements->read_own_lines_many( $product_ids );
		$modes   = $this->products->stored_meta_many( $product_ids, RequirementResolver::VARIATION_MODE_META );
		$results = array();

		foreach ( $product_ids as $product_id ) {
			$mode                   = $modes[ $product_id ] ?? null;
			$results[ $product_id ] = CompositionFingerprint::of( $lines[ $product_id ] ?? array(), null !== $mode && in_array( $mode, self::MODES, true ) ? $mode : null );
		}

		return $results;
	}

	/**
	 * The body of the locked transaction of {@see save_composition()}; runs inside `DeadlockRetry`.
	 *
	 * @param int         $product_id           Product or variation ID.
	 * @param array       $lines                New lines.
	 * @param string|null $variation_mode       New mode, null keeps the stored one.
	 * @param string|null $expected_fingerprint Expected fingerprint, null skips the check.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @throws NotFoundException           When the product does not exist.
	 * @throws CompositionChangedException When the stored composition changed.
	 * @throws DatabaseException           When the mode write fails; other queries throw it from the repositories.
	 */
	private function write_locked( int $product_id, array $lines, ?string $variation_mode, ?string $expected_fingerprint ): string {
		$post_type = $this->products->lock_post( $product_id );

		if ( null === $post_type ) {
			throw new NotFoundException( 'Product not found.' );
		}

		// The components of the new lines are locked next, in ID order, the same row locks a unit change takes
		// (`StockService::update_item()`): a unit cannot change between this save reading the unit lock and the
		// lines landing, and the change sees these lines once they commit. The locks come before the first plain
		// read, so every read below sees what was committed up to now.
		$this->items->lock_many( array_map( static fn ( Requirement $line ): int => $line->item_id, $lines ) );

		// The lock is held: whatever another request committed before it is in the table, not in a cache.
		wp_cache_delete( $product_id, 'post_meta' );

		$stored_mode = $this->stored_mode( $product_id );

		if ( null !== $expected_fingerprint && CompositionFingerprint::of( $this->requirements->read_own_lines( $product_id ), $stored_mode ) !== $expected_fingerprint ) {
			throw new CompositionChangedException();
		}

		if ( null !== $variation_mode ) {
			$this->validate_mode( $variation_mode, 'product_variation' === $post_type );
		}

		$this->validate( $lines );
		$this->requirements->replace( $product_id, $lines );

		if ( null !== $variation_mode && $stored_mode !== $variation_mode ) {
			// A false return can only be a failed write here: the value differs from the stored one.
			if ( false === update_post_meta( $product_id, RequirementResolver::VARIATION_MODE_META, $variation_mode ) ) {
				throw new DatabaseException( 'Could not save the variation mode.' );
			}

			$stored_mode = $variation_mode;
		}

		return CompositionFingerprint::of( $lines, $stored_mode );
	}

	/**
	 * Checks a variation mode.
	 *
	 * @param string $mode         Requested mode.
	 * @param bool   $is_variation Whether the product is a variation.
	 *
	 * @throws ValidationException When the product is not a variation (`not_variation`) or the mode is unknown (`invalid`).
	 */
	private function validate_mode( string $mode, bool $is_variation ): void {
		if ( ! $is_variation ) {
			throw new ValidationException( array( 'variation_mode' => 'not_variation' ) );
		}

		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new ValidationException( array( 'variation_mode' => 'invalid' ) );
		}
	}

	/**
	 * The variation mode stored for a post (uncached); null when it has none or an unknown value.
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function stored_mode( int $product_id ): ?string {
		$mode = $this->products->stored_meta( $product_id, RequirementResolver::VARIATION_MODE_META );

		return null !== $mode && in_array( $mode, self::MODES, true ) ? $mode : null;
	}

	/**
	 * Checks that every line uses an existing stock item that is not a ready units item.
	 *
	 * @since 1.0.0
	 *
	 * @param array $lines Lines.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @throws ValidationException When an item is unknown (`unknown_item`), archived (`archived_item`) or holds
	 *                              ready units (`ready_units_item`).
	 */
	public function validate( array $lines ): void {
		$item_ids = array_values( array_unique( array_map( static fn ( Requirement $line ): int => $line->item_id, $lines ) ) );
		$items    = $this->items->find_many( $item_ids );

		if ( count( $items ) !== count( $item_ids ) ) {
			throw new ValidationException( array( 'requirements' => 'unknown_item' ) );
		}

		foreach ( $items as $item ) {
			if ( $item->is_ready_units() ) {
				throw new ValidationException( array( 'requirements' => 'ready_units_item' ) );
			}

			if ( StockItemStatus::Archived === $item->status ) {
				throw new ValidationException( array( 'requirements' => 'archived_item' ) );
			}
		}
	}

	/**
	 * Removes requirement lines of a product or variation being deleted.
	 *
	 * Hooked to `before_delete_post`, inside WordPress/WooCommerce's own product deletion
	 * (`wp_delete_post()`, `WC_Product::delete( true )`): never lets an exception escape into it. A
	 * failure is only logged (with the product ID), never queued — the orphaned requirement rows left
	 * behind reference a product that no longer exists, are harmless, and are cleaned up by the M3
	 * recalculation tool.
	 *
	 * A product's ready units item is archived with its history; it keeps `product_id`, and WordPress never
	 * reuses post IDs.
	 *
	 * @since 1.0.0
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Post object.
	 */
	public function on_post_deleted( int $post_id, $post = null ): void {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		try {
			$this->requirements->delete_for_product( $post_id );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not delete the requirement lines of deleted product %d', $post_id ), $e, array( 'product_id' => $post_id ) );
		}

		try {
			$item = $this->items->find_by_product( $post_id );

			if ( null !== $item && StockItemStatus::Archived !== $item->status ) {
				$this->items->update_linked( $item, $item->name, StockItemStatus::Archived );
			}
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not archive the ready units item of deleted product %d', $post_id ), $e, array( 'product_id' => $post_id ) );
		}
	}

	/**
	 * Removes requirement lines whose product no longer exists: a product deleted without going
	 * through `before_delete_post()`, or whose `on_post_deleted()` cleanup failed.
	 *
	 * @since 1.0.0
	 *
	 * @return int Number of products (or variations) whose orphaned lines were removed.
	 *
	 * @throws \Stocker\Database\DatabaseException When a read or delete fails.
	 */
	public function delete_orphans(): int {
		$ids     = $this->requirements->product_ids();
		$orphans = array_values( array_diff( $ids, $this->products->existing_ids( $ids ) ) );

		foreach ( $orphans as $product_id ) {
			$this->requirements->delete_for_product( $product_id );
		}

		return count( $orphans );
	}
}
