<?php
/**
 * Stocker - Versioned PHP API for add-ons.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

use InvalidArgumentException;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\MovementRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\RequirementSet;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemQuery;
use Stocker\Domain\ValidationException;
use Stocker\Requirements\ProductBreakdown;
use Stocker\Requirements\ProductSnapshot;
use Stocker\Requirements\RequirementResolver;
use Stocker\Requirements\RequirementService;
use Stocker\Stock\AvailabilityService;
use Stocker\Stock\CanMakeService;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ProductStockService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * The stable PHP contract add-ons build on. Obtain it with `Plugin::api()` inside `stocker_booted`.
 *
 * API version 1.3 (see `STOCKER_API_VERSION`; 1.2 added `batch_id` to the {@see make()} result, 1.3 added {@see make_token()} and its `make()` check): methods and result keys are only added within a major version. Every read can
 * throw `Database\DatabaseException` when a query fails; callers catch `\RuntimeException`. The only stock write is
 * {@see make()}, which goes through `StockService`; {@see atomic()} lets an add-on commit its own rows with it.
 *
 * @api
 *
 * @since 1.0.0
 */
final class Api {

	private const STATUSES = array( 'active', 'archived', 'any' );

	/**
	 * Most product IDs one batch read takes.
	 */
	private const MAX_BATCH_IDS = 500;

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository    $items           Stock items.
	 * @param AvailabilityService    $availability    Stock minus holds.
	 * @param RequirementResolver    $resolver        Effective compositions and modes.
	 * @param RequirementRepository  $requirements    Stored composition lines.
	 * @param RequirementService     $composition     Composition writes and fingerprints.
	 * @param MaterializationService $materialization Product stock materialization.
	 * @param ProductBreakdown       $breakdown       Per-product breakdown.
	 * @param ProductSnapshot        $snapshot        Materialized product rows.
	 * @param MovementRepository     $movements       Stock movements.
	 * @param CanMakeService         $can_make        "Can make" read model.
	 * @param ProductStockService    $product_stock   Make N units.
	 * @param DeadlockRetry          $retry           Transactions that retry on a deadlock.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly AvailabilityService $availability,
		private readonly RequirementResolver $resolver,
		private readonly RequirementRepository $requirements,
		private readonly RequirementService $composition,
		private readonly MaterializationService $materialization,
		private readonly ProductBreakdown $breakdown,
		private readonly ProductSnapshot $snapshot,
		private readonly MovementRepository $movements,
		private readonly CanMakeService $can_make,
		private readonly ProductStockService $product_stock,
		private readonly DeadlockRetry $retry
	) {
	}

	/**
	 * The API version (`major.minor`), not the plugin version.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 */
	public function version(): string {
		return STOCKER_API_VERSION;
	}

	/**
	 * Stock items by ID.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $ids Item IDs.
	 * @return array<int, StockItem> Keyed by ID; missing IDs are omitted.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function items( array $ids ): array {
		return $this->items->find_many( $ids );
	}

	/**
	 * Every stock item matching a status and a type, ordered by ID.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param string $status `active`, `archived` or `any`.
	 * @param string $type   `material`, `ready` or `any`.
	 * @return array
	 *
	 * @phpstan-return list<StockItem>
	 *
	 * @throws InvalidArgumentException When `$status` or `$type` is not one of the listed values.
	 */
	public function all_items( string $status = 'active', string $type = 'any' ): array {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'Unknown status: ' . esc_html( $status ) );
		}

		if ( ! in_array( $type, StockItemQuery::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Unknown type: ' . esc_html( $type ) );
		}

		$all  = array();
		$page = 1;

		while ( true ) {
			$result = $this->items->query(
				StockItemQuery::from_array(
					array(
						'status'   => $status,
						'type'     => $type,
						'orderby'  => 'id',
						'order'    => 'asc',
						'page'     => $page,
						'per_page' => StockItemQuery::MAX_PER_PAGE,
					)
				)
			);
			$all    = array_merge( $all, $result->items );
			$read   = count( $all );

			if ( array() === $result->items || $read >= $result->total ) {
				break;
			}

			++$page;
		}//end while

		return $all;
	}

	/**
	 * Stock minus active holds, per item.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Item IDs.
	 * @return array<int, Quantity> Keyed by every requested ID; unknown and archived items are zero.
	 *
	 * @phpstan-param list<int> $item_ids
	 */
	public function available( array $item_ids ): array {
		return $this->availability->available( $item_ids );
	}

	/**
	 * Effective per-unit requirements of a product or variation: stored lines, variation mode and the
	 * `stocker_product_requirements` filter.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function composition( WC_Product $product ): RequirementSet {
		return $this->resolver->for_product( $product );
	}

	/**
	 * The lines products store themselves, as entered, in position order.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 * @return array<int, list<Requirement>> Keyed by product ID; products without lines are omitted.
	 *
	 * @phpstan-param list<int> $product_ids
	 */
	public function stored_lines( array $product_ids ): array {
		return $this->requirements->lines_for_products( $product_ids );
	}

	/**
	 * Variation mode: `inherit`, `extend` or `override`.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $variation Variation.
	 */
	public function variation_mode( WC_Product $variation ): string {
		return $this->resolver->variation_mode( $variation );
	}

	/**
	 * Resolved stock mode: `off`, `items` or `ready_and_items`.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function stock_mode( WC_Product $product ): string {
		return $this->resolver->stock_mode( $product );
	}

	/**
	 * Resolved stock mode of many products and variations: one requirements query and primed post, meta and term
	 * caches, so the queries of this plugin stay constant. WooCommerce still reads each loaded product's custom meta
	 * itself (one query per product).
	 *
	 * Every value equals {@see stock_mode()} of the same product. The requirements memo lives only for this call.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs: positive integers, duplicates ignored, at most 500.
	 * @return array<int, string> Keyed by product ID in the given order; IDs without a product are omitted.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws ValidationException With `product_ids` => `invalid` or `too_many`.
	 */
	public function stock_modes( array $product_ids ): array {
		$ids = $this->batch_ids( $product_ids );

		if ( array() === $ids ) {
			return array();
		}

		_prime_post_caches( $ids, true, true );

		$all = $ids;

		foreach ( $ids as $id ) {
			$parent_id = (int) wp_get_post_parent_id( $id );

			if ( $parent_id > 0 ) {
				$all[] = $parent_id;
			}
		}

		$all = array_values( array_unique( $all ) );

		if ( count( $all ) > count( $ids ) ) {
			_prime_post_caches( $all, true, true );
		}

		update_meta_cache( 'post', $all );

		$modes = array();

		// The memo serves this read only: dropped on the way out, so a long-lived process never reads stale lines.
		try {
			$this->requirements->prime( $ids );

			foreach ( $ids as $id ) {
				$product = wc_get_product( $id );

				if ( $product instanceof WC_Product ) {
					$modes[ $id ] = $this->resolver->stock_mode( $product );
				}
			}
		} finally {
			$this->requirements->forget_primed();
		}

		return $modes;
	}

	/**
	 * How many units products can make from their components now, and which component limits each. Plain stock:
	 * checkout holds are not subtracted. A variable product reports the range over its counting variations (the
	 * smallest number, with its limiting component), never a sum. Constant number of queries against this plugin's
	 * tables, whatever the number of IDs.
	 *
	 * @api
	 *
	 * @since 1.1.0
	 *
	 * @param array $product_ids Product, variation or variable product IDs: positive integers, duplicates ignored, at
	 *                           most 100.
	 * @return array<int, array<string, mixed>> Keyed by product ID in the given order; IDs without a product are
	 *                                          omitted. Each row has `can_make` (int, or null while the product does
	 *                                          not count), `limited_by` (`item_id`, `name`, `stock`, `unit`, or null),
	 *                                          `mode` and, for a variable product with counting variations, `range`
	 *                                          (`min`, `max`).
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return array<int, array{can_make: int|null, limited_by: array{item_id: int, name: string|null, stock: string, unit: string|null}|null, mode: string, range?: array{min: int, max: int}}>
	 *
	 * @throws ValidationException With `product_ids` => `invalid` or `too_many`.
	 */
	public function can_make( array $product_ids ): array {
		return $this->can_make->for_products( $product_ids );
	}

	/**
	 * The stock mode stored on the product; null when it was never chosen.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function stored_stock_mode( WC_Product $product ): ?string {
		return $this->resolver->stored_stock_mode( $product );
	}

	/**
	 * The one stock mode of a product as the merchant sees it: `off`, `items`, `ready_and_items`, or for a variable
	 * product `mixed` when its variations do not share one. Storage stays per variation.
	 *
	 * @api
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product $product Product, variation or variable product.
	 */
	public function product_mode( WC_Product $product ): string {
		return $this->resolver->product_mode( $product );
	}

	/**
	 * Whether Stocker counts the product's stock.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function is_counting( WC_Product $product ): bool {
		return $this->resolver->is_managed( $product );
	}

	/**
	 * Simple products and variable parents whose own lines, or any variation's lines, are stored.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 *
	 * @phpstan-return list<int>
	 */
	public function product_ids_with_lines(): array {
		$ids = array();

		foreach ( $this->requirements->product_ids() as $product_id ) {
			$parent_id = (int) wp_get_post_parent_id( $product_id );
			$id        = $parent_id > 0 ? $parent_id : $product_id;

			$ids[ $id ] = $id;
		}

		$ids = array_values( $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * Products and variations whose effective composition may use any of the items (variations of using parents
	 * included).
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Item IDs.
	 * @return array
	 *
	 * @phpstan-param list<int> $item_ids
	 * @phpstan-return list<int>
	 */
	public function product_ids_using_items( array $item_ids ): array {
		return $this->materialization->affected_product_ids( $this->requirements->product_ids_for_items( $item_ids ) );
	}

	/**
	 * Per-product breakdown: managed flag, buildable units, bottleneck, one row per requirement, stock mode and
	 * ready units.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array{managed: bool, buildable: int|null, bottleneck: array{item_id: int, name: string|null, stock: string, unit: string|null, stock_state: string|null}|null, rows: list<array{item_id: int, name: string|null, unit: string|null, per_unit: string, stock: string, enough_for: int, limits: bool, held?: string}>, stock_mode: string, ready: int|null, shop_stock: int|null}
	 */
	public function breakdown( WC_Product $product ): array {
		return $this->breakdown->for_product( $product );
	}

	/**
	 * One row per product or variation that Stocker counts or has a composition for.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-return list<array{product_id: int, stock_mode: string, counting: bool, shop_stock: int|null, ready: int, buildable: int|null}>
	 */
	public function product_snapshot(): array {
		return $this->snapshot->rows();
	}

	/**
	 * Daily counts of consuming and receiving movements, oldest first (UTC).
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Days including today; clamped to 1..365.
	 * @return list<array{date: string, consumed: int, received: int}>
	 */
	public function daily_activity( int $days ): array {
		return $this->movements->daily_activity( max( 1, min( 365, $days ) ) );
	}

	/**
	 * Net use per item since a moment (never negative).
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param string         $since_gmt `Y-m-d H:i:s` UTC.
	 * @param list<int>|null $item_ids  Null = every item with matching rows.
	 * @return array<int, Quantity> With `$item_ids` every requested ID is present (zero when there are no rows);
	 *                              with null only items with rows, so read a missing one as zero.
	 */
	public function consumption( string $since_gmt, ?array $item_ids = null ): array {
		return $this->movements->consumption_by_item( $since_gmt, $item_ids );
	}

	/**
	 * Fingerprint of the product's own stored lines and variation mode (40 characters).
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product, variable parent or variation ID.
	 */
	public function composition_fingerprint( int $product_id ): string {
		return $this->composition->fingerprint( $product_id );
	}

	/**
	 * {@see composition_fingerprint()} of many products in two queries (own lines, stored variation modes).
	 *
	 * Every value equals the one-by-one result, read from the tables now (never a memo or the meta cache). An ID
	 * without a product gets the fingerprint of the empty composition, as the single method returns.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product, variable parent or variation IDs: positive integers, duplicates ignored,
	 *                           at most 500.
	 * @return array<int, string> Keyed by every given ID in the given order, first occurrence.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws ValidationException With `product_ids` => `invalid` or `too_many`.
	 */
	public function composition_fingerprints( array $product_ids ): array {
		$ids = $this->batch_ids( $product_ids );

		return array() === $ids ? array() : $this->composition->fingerprints( $ids );
	}

	/**
	 * Replaces a product's composition lines (and optionally its variation mode) in one locked transaction.
	 *
	 * Never call it inside a database transaction of your own. See `RequirementService::save_composition()`.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param int         $product_id           Product, variable parent or variation ID.
	 * @param array       $lines                The new ordered lines.
	 * @param string|null $variation_mode       `inherit`, `extend`, `override`; null keeps the stored mode.
	 * @param string|null $expected_fingerprint {@see composition_fingerprint()} the caller read; null skips the check.
	 * @return string The new fingerprint.
	 *
	 * @phpstan-param list<Requirement> $lines
	 *
	 * @throws Domain\NotFoundException           When the product does not exist.
	 * @throws Domain\CompositionChangedException When the stored composition no longer matches `$expected_fingerprint`.
	 * @throws Domain\ValidationException         With `requirements` or `variation_mode` error codes.
	 */
	public function save_composition( int $product_id, array $lines, ?string $variation_mode = null, ?string $expected_fingerprint = null ): string {
		return $this->composition->save_composition( $product_id, $lines, $variation_mode, $expected_fingerprint );
	}

	/**
	 * Runs a callback with product stock materialization deferred, then syncs every collected product once, also
	 * when the callback throws. Opens no database transaction. Nested calls flush only at the outermost level.
	 *
	 * @api
	 *
	 * @since 1.0.0
	 *
	 * @param callable $callback Work to run.
	 * @return mixed The callback's result.
	 */
	public function batch( callable $callback ): mixed {
		if ( $this->materialization->is_deferred() ) {
			return $callback();
		}

		$this->materialization->defer();

		try {
			return $callback();
		} finally {
			$this->materialization->flush();
		}
	}

	/**
	 * Makes units of a Ready + components product: every component goes down by the recipe quantity times `$units`
	 * and the product's ready units go up by `$units`, in one transaction, through `StockService`. Refuses when a
	 * component has less than needed, so stock never goes below 0 because of it. Components held by unpaid orders may
	 * be used; they are reported in `held`. Movements are written with the reason `production`, the current user and
	 * the note.
	 *
	 * Inside {@see atomic()} the stock writes join the caller's transaction (savepoints) and commit with it.
	 *
	 * @api
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product    $product        Product or variation in `ready_and_items`.
	 * @param int           $units          Whole units made, at least 1.
	 * @param Quantity|null $expected_ready Ready units the caller saw; null skips the check.
	 * @param string        $note           Movement note (255 characters at most are stored); empty uses "Made N".
	 * @param string|null   $expected_token {@see make_token()} the caller read (since 1.3); null skips the check.
	 * @return array{ready: StockItem, movements: list<Movement>, held: list<array{item_id: int, name: string, unit: string, held: string}>, batch_id: string}
	 *               `batch_id` is the UUID stored on every movement of the batch (`GET /movements?batch_id=`).
	 *
	 * @throws ValidationException                    With `units` => `invalid` or `stock_mode` => `not_ready_and_items`.
	 * @throws Stock\InsufficientStockException       When a component has less than needed.
	 * @throws Stock\ReadyUnitsChangedException      When the ready units differ from `$expected_ready`.
	 * @throws Stock\MakeStateChangedException       When the state differs from `$expected_token` (since 1.3).
	 * @throws Domain\NotFoundException               When the ready units item is gone.
	 */
	public function make( WC_Product $product, int $units, ?Quantity $expected_ready, string $note = '', ?string $expected_token = null ): array {
		$user_id = get_current_user_id();

		return $this->product_stock->make(
			$product,
			$units,
			$expected_ready,
			new MovementContext( MovementReason::Production, $user_id > 0 ? $user_id : null, null, null, $note ),
			$expected_token
		);
	}

	/**
	 * Token of the state {@see make()} depends on for `$units` units: the recipe's needs, the stock and status of every
	 * component and of the ready units item, and the stock held for unpaid orders on the components. Show a preview with
	 * it and pass it back to `make()`, which refuses with `Stock\MakeStateChangedException` when anything changed.
	 *
	 * @api
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Product or variation in `ready_and_items`.
	 * @param int        $units   Whole units, at least 1.
	 * @return string 40 hex characters.
	 *
	 * @throws ValidationException With `units` => `invalid` or `stock_mode` => `not_ready_and_items`.
	 */
	public function make_token( WC_Product $product, int $units ): string {
		return $this->product_stock->make_token( $product, $units );
	}

	/**
	 * Runs a callback in one database transaction that retries the whole callback when InnoDB reports a deadlock, so
	 * an add-on can write its own rows next to {@see make()} and both commit or neither does. A throwable from the
	 * callback rolls everything back and is rethrown. The callback must be safe to run again from the start; never
	 * catch a `Database\DatabaseException` inside it and carry on.
	 *
	 * Materialization of product stock is deferred inside the callback and flushed once after it, like {@see batch()}.
	 *
	 * @api
	 *
	 * @since 1.1.0
	 *
	 * @param callable $callback Work to run.
	 * @return mixed The callback's result.
	 */
	public function atomic( callable $callback ): mixed {
		return $this->batch(
			function () use ( $callback ): mixed {
				return $this->retry->run( $callback );
			}
		);
	}

	/**
	 * Validated, de-duplicated IDs of a batch read, first occurrence order.
	 *
	 * @param array $product_ids Candidate IDs.
	 * @return array
	 *
	 * @phpstan-param array<mixed> $product_ids
	 * @phpstan-return list<int>
	 *
	 * @throws ValidationException When an entry is not a positive integer or there are more than 500 IDs.
	 */
	private function batch_ids( array $product_ids ): array {
		$ids = array();

		foreach ( $product_ids as $product_id ) {
			if ( ! is_int( $product_id ) || $product_id < 1 ) {
				throw new ValidationException( array( 'product_ids' => 'invalid' ) );
			}

			$ids[ $product_id ] = $product_id;
		}

		if ( count( $ids ) > self::MAX_BATCH_IDS ) {
			throw new ValidationException( array( 'product_ids' => 'too_many' ) );
		}

		return array_values( $ids );
	}
}
