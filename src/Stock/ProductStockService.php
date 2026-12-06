<?php
/**
 * Stocker - Product stock modes and ready units.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Database\DatabaseException;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\HoldRepository;
use Stocker\Database\ProductRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\RequirementResolver;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Owns a product's stock mode transitions and its ready units item (spec 2026-09-15 §2.1, §7.3, §10).
 *
 * @since 1.0.0
 */
final class ProductStockService {

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver    $resolver        Stock modes.
	 * @param StockItemRepository    $items           Items.
	 * @param StockService           $stock           Stock writer.
	 * @param MaterializationService $materialization Product stock writer.
	 * @param ReadyUnits             $ready           Ready units lookups.
	 * @param DeadlockRetry          $retry           Transactions retried on deadlock when outermost.
	 * @param HoldRepository         $holds           Active holds, for the held-materials warning.
	 * @param ProductRepository      $products        Product row locks, the same ones a composition save takes.
	 * @param RequirementRepository  $requirements    The resolver's lines store, primed under the lock by {@see make()}.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly StockItemRepository $items,
		private readonly StockService $stock,
		private readonly MaterializationService $materialization,
		private readonly ReadyUnits $ready,
		private readonly DeadlockRetry $retry,
		private readonly HoldRepository $holds,
		private readonly ProductRepository $products,
		private readonly RequirementRepository $requirements
	) {
	}

	/**
	 * The product's ready units item: created when missing, reactivated when archived, renamed when the product
	 * name changed.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @throws DatabaseException When a query fails.
	 */
	public function ensure_ready_item( WC_Product $product ): StockItem {
		$existing = $this->ready->item( $product );

		if ( null === $existing ) {
			try {
				return $this->items->insert_ready_item( $product->get_id(), $product->get_name() );
			} catch ( DatabaseException $e ) {
				// A concurrent save inserted it first (UNIQUE product_id).
				$existing = $this->ready->item( $product );

				if ( null === $existing ) {
					throw $e;
				}
			}
		}

		$name = StockItemRepository::ready_name( $product->get_id(), $product->get_name() );

		if ( StockItemStatus::Active !== $existing->status || $name !== $existing->name ) {
			return $this->items->update_linked( $existing, $name, StockItemStatus::Active );
		}

		return $existing;
	}

	/**
	 * Renames the product's ready units item to follow the product; keeps its status.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @throws DatabaseException When a query fails.
	 */
	public function refresh_name( WC_Product $product ): void {
		$item = $this->ready->item( $product );

		if ( null !== $item && StockItemRepository::ready_name( $product->get_id(), $product->get_name() ) !== $item->name ) {
			$this->items->update_linked( $item, $product->get_name(), $item->status );
		}
	}

	/**
	 * Applies what a save means for ready units once the stock mode and lines are stored: in `ready_and_items`
	 * the item exists and is active; when the product did not count before and the merchant ticked "Count the
	 * current … as ready units", ready units are set to the saved WooCommerce stock (spec §7.3 N). The caller
	 * defers materialization so the saved stock is still the one WooCommerce wrote.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $product_id       Product or variation ID.
	 * @param bool $was_counting     Whether the product counted before this save.
	 * @param bool $ready_from_stock Whether the merchant asked to count the current stock as ready units.
	 * @return int|null Ready units recorded from the saved stock, or null when none were.
	 *
	 * @throws DatabaseException When a query fails.
	 */
	public function apply_transition( int $product_id, bool $was_counting, bool $ready_from_stock ): ?int {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		if ( ! $this->resolver->is_supported( $product ) || RequirementResolver::STOCK_READY !== $this->resolver->stored_stock_mode( $product ) ) {
			$this->refresh_name( $product );
			return null;
		}

		$item = $this->ensure_ready_item( $product );

		// `get_manage_stock()` is `parent` for a variation whose parent manages stock (spec F9): no own quantity.
		if ( $was_counting || ! $ready_from_stock || true !== $product->get_manage_stock() ) {
			return null;
		}

		$current = $product->get_stock_quantity( 'edit' );
		$units   = null === $current ? 0 : max( 0, (int) floor( (float) $current ) );
		$user_id = get_current_user_id();

		$this->stock->set(
			$item->id,
			Quantity::from_int( $units ),
			new MovementContext( MovementReason::Count, $user_id > 0 ? $user_id : null, null, null, __( 'Stock mode changed', 'kishkin-stocker' ) )
		);

		return $units;
	}

	/**
	 * Sets a product's stock mode outside the product form (REST): stores it, applies the transition and
	 * materializes once.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product          Product or variation.
	 * @param string     $mode             `off`, `items` or `ready_and_items`.
	 * @param bool       $ready_from_stock Count the current stock as ready units (only when the product did not count).
	 * @param bool|null  $was_counting     Whether it counted before the request; null reads it now.
	 * @return int|null Ready units recorded from the stock, or null.
	 *
	 * @throws ValidationException When the product type has no stock mode or the mode is unknown.
	 */
	public function set_mode( WC_Product $product, string $mode, bool $ready_from_stock, ?bool $was_counting = null ): ?int {
		if ( ! $this->resolver->is_supported( $product ) ) {
			throw new ValidationException( array( 'stock_mode' => 'not_supported' ) );
		}

		if ( ! in_array( $mode, RequirementResolver::STOCK_MODES, true ) ) {
			throw new ValidationException( array( 'stock_mode' => 'invalid' ) );
		}

		$was_counting = $was_counting ?? $this->resolver->is_managed( $product );
		$recorded     = null;
		$this->materialization->defer();

		try {
			if ( $this->resolver->stored_stock_mode( $product ) !== $mode ) {
				$product->update_meta_data( RequirementResolver::STOCK_MODE_META, $mode );
				$product->save();
			}

			$recorded = $this->apply_transition( $product->get_id(), $was_counting, $ready_from_stock );
			$this->materialization->sync( $this->materialization->affected_product_ids( array( $product->get_id() ) ) );
		} finally {
			$this->materialization->flush();
		}

		return $recorded;
	}

	/**
	 * Whether each variation of a variable product counts ready units now. Read it before a request saves the
	 * product's recipe and pass it to {@see set_product_mode()}: the recipe itself can make variations count.
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product $variable Variable product.
	 * @return array<int, bool> Variation ID => counts now.
	 */
	public function counting_variations( WC_Product $variable ): array {
		$counting = array();

		foreach ( $variable->get_children() as $child_id ) {
			$variation = wc_get_product( (int) $child_id );

			if ( $variation instanceof WC_Product_Variation ) {
				$counting[ (int) $child_id ] = $this->resolver->is_managed( $variation );
			}
		}

		return $counting;
	}

	/**
	 * Sets one stock mode on every variation of a variable product in one transaction (R12): all variations switch
	 * or none does (a failure in any variation rolls every variation back and is rethrown). Each variation goes through {@see set_mode()}, so ready units are never lost or created by the
	 * switch itself and every transition rule of the stock-mode spec applies per variation.
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product $variable         Variable product.
	 * @param string     $mode             `off`, `items` or `ready_and_items`.
	 * @param bool       $ready_from_stock Count each variation's current stock as ready units (only for a variation
	 *                                     that did not count and manages its own stock).
	 * @param array|null $was_counting     Variation ID => whether it counted before the request, from
	 *                                     {@see counting_variations()} taken before the recipe was saved (saving the
	 *                                     first recipe makes variations count); null reads each one now.
	 * @return array<int, int|null> Variation ID => ready units recorded from its stock, or null.
	 *
	 * @phpstan-param array<int, bool>|null $was_counting
	 *
	 * @throws ValidationException When the product is not a variable product or the mode is unknown.
	 */
	public function set_product_mode( WC_Product $variable, string $mode, bool $ready_from_stock = false, ?array $was_counting = null ): array {
		if ( ! $variable instanceof WC_Product_Variable ) {
			throw new ValidationException( array( 'stock_mode' => 'not_variable' ) );
		}

		if ( ! in_array( $mode, RequirementResolver::STOCK_MODES, true ) ) {
			throw new ValidationException( array( 'stock_mode' => 'invalid' ) );
		}

		$child_ids = array_values( array_map( 'intval', $variable->get_children() ) );
		$this->materialization->defer();

		try {
			return $this->retry->run(
				/**
				 * Switches every variation. Variations are loaded inside, so a retry after a deadlock reads the
				 * rolled-back state (WooCommerce reads product meta from the database, not from a cache).
				 *
				 * @return array<int, int|null>
				 */
				function () use ( $child_ids, $mode, $ready_from_stock, $was_counting ): array {
					$results = array();

					foreach ( $child_ids as $child_id ) {
						$variation = wc_get_product( $child_id );

						if ( $variation instanceof WC_Product_Variation ) {
							$results[ $child_id ] = $this->set_mode( $variation, $mode, $ready_from_stock, $was_counting[ $child_id ] ?? null );
						}
					}

					return $results;
				}
			);
		} finally {
			$this->materialization->flush();
		}//end try
	}

	/**
	 * Records units made from stock items: every composition item goes down by per unit × units and the ready units
	 * item goes up by units, in one transaction (spec 2026-09-15 §6). Refuses when any stock item has less than
	 * needed, so stock never goes below 0 because of it. Materials held by unpaid orders may be used; they are
	 * reported in `held` (owner answer Q1, 2026-09-16).
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product      $product        Product or variation in `ready_and_items`.
	 * @param int             $units          Whole units made, at least 1.
	 * @param Quantity|null   $expected_ready Ready units the merchant saw; null skips the check.
	 * @param MovementContext $context        Who made them (its user ID is used) and an optional note; "Made N" when empty.
	 * @param string|null     $expected_token {@see make_token()} the caller read; null skips the check. Compared under the
	 *                                        row locks, before anything is written.
	 * @return array{ready: StockItem, movements: list<Movement>, held: list<array{item_id: int, name: string, unit: string, held: string}>, batch_id: string}
	 *               `batch_id` is the UUID stored on every movement of this batch (`GET /movements?batch_id=`).
	 *
	 * @throws ValidationException When units is below 1 or the product does not count ready units. Under the locks it
	 *                             also raises MakeStateChangedException when the state no longer matches `$expected_token`.
	 */
	public function make( WC_Product $product, int $units, ?Quantity $expected_ready, MovementContext $context, ?string $expected_token = null ): array {
		if ( $units < 1 ) {
			throw new ValidationException( array( 'units' => 'invalid' ) );
		}

		$ready = $this->resolver->is_managed( $product ) ? $this->ready->counted_item( $product ) : null;

		if ( null === $ready ) {
			throw new ValidationException( array( 'stock_mode' => 'not_ready_and_items' ) );
		}

		$quantity    = Quantity::from_int( $units );
		$product_ids = array_values( array_unique( array_filter( array( $product->get_parent_id(), $product->get_id() ) ) ) );
		sort( $product_ids );
		$note = '' !== $context->note ? $context->note : sprintf(
			/* translators: %d: number of units made. */
			__( 'Made %d', 'kishkin-stocker' ),
			$units
		);
		$batch_id = $context->batch_id ?? wp_generate_uuid4();
		$movement = new MovementContext( MovementReason::Production, $context->user_id, null, null, $note, $batch_id );

		try {
			$result = $this->retry->run(
				/**
				 * Locks, checks and moves stock.
				 *
				 * @return array{movements: list<Movement>, held: list<array{item_id: int, name: string, unit: string, held: string}>}
				 */
				function () use ( $product, $product_ids, $quantity, $ready, $expected_ready, $movement, $expected_token ): array {
					// The product rows first (a variation's parent too, ascending), as a composition save does before it locks the
					// components and writes lines: a save waits for this batch or this batch for it, never in a cycle. The lines are
					// then read with a locking read, so a recipe saved since the preview (or since a caller's snapshot) is the one
					// used and checked against the token, and no save can change it before this batch commits.
					foreach ( $product_ids as $product_id ) {
						$this->products->lock_post( $product_id );
					}

					$this->requirements->prime_locked( $product_ids );
					$set = $this->resolver->for_product( self::with_stored_variation_mode( $product, $this->products ) );

					if ( $set->is_empty() ) {
						throw new ValidationException( array( 'stock_mode' => 'not_ready_and_items' ) );
					}

					$item_ids = array_values( array_unique( array_merge( $set->item_ids(), array( $ready->id ) ) ) );
					sort( $item_ids );

					// A locking read returns the latest committed row, never the transaction's snapshot: when a caller opened the
					// transaction (`Api::atomic()`) and read before this point, a plain SELECT would still show the stock as it
					// was then. IDs are ascending, so overlapping batches lock in the same order.
					$items = array();

					foreach ( $item_ids as $item_id ) {
						$locked = $this->items->lock_item( $item_id );

						if ( null !== $locked ) {
							$items[ $item_id ] = $locked;
						}
					}

					$current = $items[ $ready->id ] ?? null;

					if ( null === $current ) {
						throw new NotFoundException( 'Ready units item not found.' );
					}

					// The ready item may have been archived by a concurrent request since the pre-lock check
					// (`ReadyUnits::counted_item()`); re-checked here, under the row lock, closes that race.
					if ( StockItemStatus::Archived === $current->status || ( null !== $expected_ready && ! $current->stock->equals( $expected_ready ) ) ) {
						throw new ReadyUnitsChangedException( $current ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stock item data, not output.
					}

					$needs = $set->consumption( $quantity );

					// A locking read: inside a caller's transaction (`Api::atomic()`) a plain SELECT would read its snapshot and miss a
					// hold committed since, so the token below would still match and held stock would be used unseen.
					$on_hold = $this->holds->active_totals( array_keys( $needs ), 0, true );

					if ( null !== $expected_token ) {
						$token = self::state_token( $needs, $items, $current, $on_hold );

						if ( ! hash_equals( $expected_token, $token ) ) {
							throw new MakeStateChangedException( $token ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Token, not output.
						}
					}

					$shortages = array();

					foreach ( $needs as $item_id => $need ) {
						$item  = $items[ $item_id ] ?? null;
						$stock = null === $item || StockItemStatus::Archived === $item->status ? Quantity::zero() : $item->stock;

						if ( $need->greater_than( $stock ) ) {
							$shortages[] = array(
								'item_id' => $item_id,
								'name'    => $item?->name,
								'unit'    => $item?->unit,
								'needed'  => $need->to_string(),
								'stock'   => $stock->to_string(),
							);
						}
					}

					if ( array() !== $shortages ) {
						throw new InsufficientStockException( $shortages ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of shortage data, not output.
					}

					$held = array();

					foreach ( $needs as $item_id => $need ) {
						$item     = $items[ $item_id ] ?? null;
						$reserved = $on_hold[ $item_id ] ?? Quantity::zero();

						if ( null !== $item && $reserved->is_positive() && $need->greater_than( $item->stock->subtract( $reserved ) ) ) {
							$held[] = array(
								'item_id' => $item_id,
								'name'    => $item->name,
								'unit'    => $item->unit,
								'held'    => $reserved->to_string(),
							);
						}
					}

					$movements = array();

					foreach ( $needs as $item_id => $need ) {
						$changed = $this->stock->adjust( $item_id, $need->negate(), $movement );

						if ( null !== $changed ) {
							$movements[] = $changed;
						}
					}

					$made = $this->stock->adjust( $ready->id, $quantity, $movement );

					if ( null !== $made ) {
						$movements[] = $made;
					}

					return array(
						'movements' => $movements,
						'held'      => $held,
					);
				}
			);
		} finally {
			$this->requirements->forget_primed( $product_ids );
		}//end try

		return array(
			'ready'     => $this->items->find( $ready->id ) ?? $ready,
			'movements' => $result['movements'],
			'held'      => $result['held'],
			'batch_id'  => $batch_id,
		);
	}
	/**
	 * A variation with the composition mode stored right now (a locking read, under the product lock), so a mode a
	 * save switched since the product was loaded is the one the recipe resolves with. Other products are returned as is.
	 *
	 * @param WC_Product        $product  Product or variation.
	 * @param ProductRepository $products Product lookups.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private static function with_stored_variation_mode( WC_Product $product, ProductRepository $products ): WC_Product {
		if ( ! $product instanceof WC_Product_Variation ) {
			return $product;
		}

		$mode    = $products->stored_meta( $product->get_id(), RequirementResolver::VARIATION_MODE_META, true );
		$current = clone $product;

		if ( null === $mode ) {
			$current->delete_meta_data( RequirementResolver::VARIATION_MODE_META );
		} else {
			$current->update_meta_data( RequirementResolver::VARIATION_MODE_META, $mode );
		}

		return $current;
	}

	/**
	 * Token of everything making `$units` units depends on: the needs of the recipe, the stock and status of every
	 * component and of the ready units item, and the stock held for unpaid orders on the components. Pass it to
	 * {@see make()} to refuse the batch when any of that changed since it was read (a stale preview).
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Product or variation in `ready_and_items`.
	 * @param int        $units   Whole units, at least 1.
	 * @return string 40 hex characters.
	 *
	 * @throws ValidationException When units is below 1 or the product does not count ready units.
	 */
	public function make_token( WC_Product $product, int $units ): string {
		if ( $units < 1 ) {
			throw new ValidationException( array( 'units' => 'invalid' ) );
		}

		$ready = $this->resolver->is_managed( $product ) ? $this->ready->counted_item( $product ) : null;

		if ( null === $ready ) {
			throw new ValidationException( array( 'stock_mode' => 'not_ready_and_items' ) );
		}

		$needs = $this->resolver->for_product( $product )->consumption( Quantity::from_int( $units ) );
		$items = $this->items->find_many( array_keys( $needs ) );

		return self::state_token( $needs, $items, $ready, $this->holds->active_totals( array_keys( $needs ) ) );
	}

	/**
	 * The state token from already read rows.
	 *
	 * @param array<int, Quantity>  $needs   Consumption by item ID.
	 * @param array<int, StockItem> $items   Component (and possibly ready) items by ID; a missing one counts as gone.
	 * @param StockItem             $ready   Ready units item.
	 * @param array<int, Quantity>  $on_hold Held quantities by item ID.
	 */
	private static function state_token( array $needs, array $items, StockItem $ready, array $on_hold ): string {
		ksort( $needs );
		$parts = array( 'r:' . $ready->id . ':' . $ready->stock->to_string() . ':' . $ready->status->value );

		foreach ( $needs as $item_id => $need ) {
			$item    = $items[ $item_id ] ?? null;
			$parts[] = implode(
				':',
				array(
					$item_id,
					$need->to_string(),
					null === $item ? '-' : $item->stock->to_string(),
					null === $item ? '-' : $item->status->value,
					( $on_hold[ $item_id ] ?? Quantity::zero() )->to_string(),
				)
			);
		}

		return sha1( implode( '|', $parts ) );
	}
}
