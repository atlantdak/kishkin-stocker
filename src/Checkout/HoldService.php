<?php
/**
 * Stocker - Checkout holds.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Checkout;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
use Stocker\Contracts\Registrable;
use Stocker\Database\DatabaseException;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\HoldRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\Quantity;
use Stocker\Domain\Shortage;
use Stocker\Domain\ShortageCalculator;
use Stocker\Integration\Logger;
use Stocker\Requirements\ConsumptionCalculator;
use Stocker\Stock\AvailabilityService;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Holds stock items for orders awaiting payment, alongside WooCommerce's product reservations.
 *
 * @since 1.0.0
 */
final class HoldService implements Registrable {

	public const OPTION = 'stocker_hold_stock';

	public const CLEANUP_HOOK = 'stocker_cleanup_holds';

	public const GROUP = 'stocker';

	/**
	 * Order events that release this plugin's holds, at priority 11 (after WooCommerce's own stock
	 * reduction). WooCommerce releases its own reservations on all of them except `failed`
	 * (`wc-stock-functions.php:492-497`); holds are released on `failed` too, since a failed order
	 * no longer awaits payment (WooCommerce's reserved stock query counts only `pending` and
	 * `checkout-draft` orders).
	 */
	private const RELEASE_HOOKS = array(
		'woocommerce_payment_complete',
		'woocommerce_order_status_cancelled',
		'woocommerce_order_status_completed',
		'woocommerce_order_status_processing',
		'woocommerce_order_status_on-hold',
		'woocommerce_order_status_failed',
	);

	/**
	 * Order IDs successfully held earlier in the current request, awaiting a REST response that
	 * might still report an error for them. See `release_on_rest_error()`.
	 *
	 * @var array<int, true>
	 */
	private array $held_this_request = array();

	/**
	 * Constructor.
	 *
	 * @param HoldRepository        $holds        Holds.
	 * @param StockItemRepository   $items        Items.
	 * @param AvailabilityService   $availability Availability.
	 * @param ConsumptionCalculator $consumption  Stock item consumption of order lines.
	 * @param ShortageCalculator    $calculator   Shortage calculator.
	 * @param DeadlockRetry         $retry        Transactions retried on deadlock when outermost.
	 */
	public function __construct(
		private readonly HoldRepository $holds,
		private readonly StockItemRepository $items,
		private readonly AvailabilityService $availability,
		private readonly ConsumptionCalculator $consumption,
		private readonly ShortageCalculator $calculator,
		private readonly DeadlockRetry $retry
	) {
	}

	/**
	 * Hooks reservation, release and cleanup.
	 *
	 * `hold_for_order()` is registered at PHP_INT_MAX so it always sees the final `$minutes`
	 * value after every other `woocommerce_order_hold_stock_minutes` callback ran: if a later
	 * filter (at a lower priority) reduces minutes to 0 to skip WooCommerce's own reservation for
	 * an order, this callback must see that same final 0 and skip creating our holds too, rather
	 * than committing holds WooCommerce itself will never track or release.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_order_hold_stock_minutes', array( $this, 'hold_for_order' ), PHP_INT_MAX, 2 );

		foreach ( self::RELEASE_HOOKS as $hook ) {
			add_action( $hook, array( $this, 'release' ), 11, 1 );
		}

		add_action( 'woocommerce_checkout_order_exception', array( $this, 'release' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'release' ), 10, 1 );

		/*
		 * Classic (non-REST) checkout failures stay covered by woocommerce_checkout_order_exception
		 * above. Store API/Agentic checkout routes convert a failure into a REST error response
		 * instead of firing any action wc_release_stock_for_order() would be hooked to, so this
		 * filter is the only shared observation point for that class of failure; see
		 * release_on_rest_error()'s own docblock for the scope this does, and deliberately does
		 * not, cover.
		 */
		add_filter( 'rest_post_dispatch', array( $this, 'release_on_rest_error' ), 10, 3 );

		// Store API cart item removal releases the draft order's reservation without firing a hook
		// (CartRemoveItem::maybe_release_stock()); WC_Cart::remove_cart_item() fires this first.
		add_action( 'woocommerce_cart_item_removed', array( $this, 'release_current_order' ), 10, 0 );

		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup' ) );

		/*
		 * action_scheduler_ensure_recurring_actions only exists from Action Scheduler 3.9.3
		 * (ActionScheduler_RecurringActionScheduler, the class that fires it); WooCommerce's own
		 * minimum (9.9) may bundle an older release. ActionScheduler_RecurringActionScheduler's
		 * presence is checked directly rather than parsing a version string, since it is the exact
		 * class this plugin depends on — no version-string edge case (e.g. an empty registry before
		 * Action Scheduler finishes loading) can make the check wrong.
		 */
		if ( class_exists( 'ActionScheduler_RecurringActionScheduler' ) ) {
			add_action( 'action_scheduler_ensure_recurring_actions', array( $this, 'schedule_cleanup' ) );
		} else {
			add_action( 'admin_init', array( $this, 'schedule_cleanup' ) );
		}
	}

	/**
	 * Whether checkout holds are enabled.
	 *
	 * @since 1.0.0
	 */
	public function enabled(): bool {
		return 'no' !== get_option( self::OPTION, 'yes' );
	}

	/**
	 * Holds the order's stock items when WooCommerce reserves stock for it (classic and Store API checkout).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $minutes Hold duration from WooCommerce.
	 * @param mixed $order   Order being checked out.
	 * @return mixed The unchanged duration.
	 *
	 * @throws ReserveStockException When the order's stock items are not available (403), or when a
	 *                               database failure prevents holding them (503, generic message; the
	 *                               failure itself is logged).
	 */
	public function hold_for_order( mixed $minutes, mixed $order ): mixed {
		if ( ! $order instanceof WC_Order || ! $this->enabled() || ! is_numeric( $minutes ) || (int) $minutes <= 0 ) {
			return $minutes;
		}

		$order_id = $order->get_id();
		unset( $this->held_this_request[ $order_id ] );

		try {
			$demand = $this->demand_for_order( $order );

			if ( array() === $demand ) {
				$this->holds->release( $order_id );
				return $minutes;
			}

			$shortage = $this->hold( $order_id, $demand, (int) $minutes );
		} catch ( DatabaseException $e ) {
			// Database error text is for the log, never for the shopper.
			Logger::error( sprintf( 'Could not hold stock items for order %d', $order_id ), $e, array( 'order_id' => $order_id ) );
			throw new ReserveStockException( 'stocker_hold_failed', esc_html__( 'We could not reserve stock for your order. Please try again.', 'kishkin-stocker' ), 503 );
		}

		if ( null !== $shortage ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message() already escapes the stock item name with esc_html(); the rest of the string is a plugin-authored literal.
			throw new ReserveStockException( 'woocommerce_product_not_enough_stock', $shortage, 403 );
		}

		$this->held_this_request[ $order_id ] = true;

		return $minutes;
	}

	/**
	 * Locks the required items, then writes the order's holds, or releases them on a shortage.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $demand   Result of ConsumptionCalculator::demand(), non-empty.
	 * @param int   $minutes  Hold duration, positive.
	 * @return string|null Shopper-facing message for the first shortage, or null when the holds were written.
	 *
	 * @phpstan-param array<int, array{units: Quantity, set: \Stocker\Domain\RequirementSet, ready_item_id: int|null}> $demand
	 *
	 * @throws DatabaseException When a query fails and cannot be retried.
	 */
	private function hold( int $order_id, array $demand, int $minutes ): ?string {
		$item_ids   = $this->consumption->item_ids( $demand );
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + $minutes * MINUTE_IN_SECONDS );

		$shortages = $this->retry->run(
			/**
			 * Locks the items, then reads availability, splits ready coverage, checks and writes or releases the holds.
			 *
			 * @return list<Shortage>
			 */
			function () use ( $order_id, $demand, $item_ids, $expires_at ): array {
				// Every lock before the first read (see the existing comment): the ready coverage split below is
				// computed from holds other checkouts have already committed, so two checkouts never cover the same
				// ready units (spec 2026-09-15 §5 invariant).
				//
				// Lock every required item, in ascending ID order (same order everywhere items are
				// locked together, to avoid deadlocks against other holds/reconciliations), before this
				// transaction performs its first non-locking read. Under InnoDB REPEATABLE READ, the
				// transaction's consistent read view is created at that first read, not at
				// START TRANSACTION; taking every lock first forces this transaction to wait behind any
				// other transaction that already holds one of these row locks, so by the time the read
				// view is created every hold those transactions committed is already visible. available()
				// below (via find_many() and active_totals()) therefore always sees the up-to-date,
				// fully-committed state of holds on these items, never a stale snapshot.
				foreach ( $item_ids as $item_id ) {
					$this->items->lock_stock( $item_id );
				}

				$available = $this->availability->available( $item_ids, $order_id );
				$required  = $this->consumption->split( $demand, $available );
				$shortages = $this->calculator->calculate( $required, $available );

				if ( array() === $shortages ) {
					$this->holds->replace_for_order( $order_id, $required, $expires_at );
				} else {
					$this->holds->release( $order_id );
				}

				return $shortages;
			}
		);

		return array() === $shortages ? null : $this->message( $shortages[0] );
	}

	/**
	 * Releases an order's holds.
	 *
	 * Hooked inside WooCommerce order flows (status changes, deletion, checkout exceptions), so it
	 * never throws: a failure is logged and the holds stay until they expire.
	 *
	 * Parked (M2 exit review): the release reads the order's hold keys and deletes them in autocommit,
	 * outside a transaction. If the same order is reserved again concurrently (a new checkout attempt
	 * racing its own release), a hold row that attempt just wrote can be deleted; it is recreated at
	 * the order's next reservation. The worst case is a missing hold, never a stock change.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order Order ID or order.
	 */
	public function release( mixed $order ): void {
		$order_id = $order instanceof WC_Order ? $order->get_id() : absint( $order );

		if ( $order_id > 0 ) {
			unset( $this->held_this_request[ $order_id ] );
			$this->release_safely( $order_id );
		}
	}

	/**
	 * Releases holds committed earlier in this request when the REST response about to be sent
	 * reports an error.
	 *
	 * Covers checkout failures for which WooCommerce fires no hook this plugin could otherwise
	 * observe: `ReserveStock::reserve_stock_for_order()` releases its own reservation internally,
	 * without any action, when a *different* line item in the same order turns out to be out of
	 * stock after this plugin's holds already committed (`ReserveStock.php:149-155`); and the
	 * Store API/Agentic checkout routes convert a later failure (e.g. a payment exception) into a
	 * REST error response rather than firing `woocommerce_checkout_order_exception`
	 * (`Checkout.php:179-184`, `CheckoutSessionsComplete.php:297-301`). Classic (non-REST)
	 * checkout stays covered by `woocommerce_checkout_order_exception` in `register()`.
	 *
	 * Takes and clears `$held_this_request` on *every* call, releasing the snapshot only if this
	 * particular response is an error — never accumulating across calls. This matters because the
	 * Store API's batch endpoint dispatches several sub-requests in one PHP request, and core
	 * applies `rest_post_dispatch` once per sub-request (`class-wp-rest-server.php:1894`, inside
	 * `Batch.php`'s per-request loop, `Batch.php:118-125`) as well as once for the combined batch
	 * response: a successful checkout (order A, 200) followed by an unrelated failing sub-request
	 * (e.g. a bad coupon, 400) in the same batch must release only what was held *since* A's own
	 * 200 was dispatched, not A's already-successful holds. Clearing unconditionally on every
	 * call, not only on an error, is what makes that scoping correct.
	 *
	 * A failing Store API checkout submission (`POST /wc/store/v1/checkout`) also releases the
	 * session's Store API draft order (`CurrentOrder::draft_order_id()`, never `order_awaiting_payment`
	 * — see that method's docblock): its holds may have been committed by an earlier request (a
	 * previous checkout attempt), so they are not in this request's remembered list. A classic
	 * `order_awaiting_payment` order may still be paid through the pay-for-order link or a delayed
	 * gateway callback, so it is never released here — WooCommerce itself keeps that reservation too.
	 * Store API cart item removal is handled by `release_current_order()`.
	 *
	 * Deliberately out of scope: a server-side `rest_do_request()` checkout dispatch, which never
	 * reaches `rest_post_dispatch` at all (see the learnings file); its holds expire.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $response REST response about to be sent.
	 * @param mixed $server   REST server; unused, part of the `rest_post_dispatch` signature.
	 * @param mixed $request  REST request; unused, part of the `rest_post_dispatch` signature.
	 * @return mixed The response, unchanged.
	 */
	public function release_on_rest_error( mixed $response, mixed $server, mixed $request ): mixed {
		$release                 = $this->held_this_request;
		$this->held_this_request = array();

		if ( ! $this->is_error_response( $response ) ) {
			return $response;
		}

		if ( $this->is_checkout_submission( $request ) ) {
			$draft_order_id = CurrentOrder::draft_order_id();

			if ( $draft_order_id > 0 ) {
				$release[ $draft_order_id ] = true;
			}
		}

		foreach ( array_keys( $release ) as $order_id ) {
			$this->release_safely( $order_id );
		}

		return $response;
	}

	/**
	 * Releases the holds of the session's Store API draft order (`CurrentOrder::draft_order_id()`)
	 * after a cart item was removed, matching WooCommerce's own
	 * `CartRemoveItem::maybe_release_stock()`, which releases only that draft order's reservation
	 * (`get_draft_order_id()`, never `order_awaiting_payment`). A classic `order_awaiting_payment`
	 * order may still be paid through the pay-for-order link or a delayed gateway callback, so it
	 * must never be released here — releasing it would expose its shared items to overselling while
	 * WooCommerce itself still keeps that order's own reservation. The holds are recreated when the
	 * order is next reserved. Never throws.
	 *
	 * @since 1.0.0
	 */
	public function release_current_order(): void {
		$order_id = CurrentOrder::draft_order_id();

		if ( $order_id > 0 ) {
			$this->release( $order_id );
		}
	}

	/**
	 * Releases an order's holds, logging instead of throwing on failure (the holds then expire).
	 *
	 * @param int $order_id Order ID.
	 */
	private function release_safely( int $order_id ): void {
		try {
			$this->holds->release( $order_id );
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not release the stock item holds of order %d', $order_id ), $e, array( 'order_id' => $order_id ) );
		}
	}

	/**
	 * Deletes expired holds.
	 *
	 * @since 1.0.0
	 */
	public function cleanup(): void {
		$this->holds->delete_expired();
	}

	/**
	 * Schedules the hourly cleanup when it is missing.
	 *
	 * Hooked in `register()` to Action Scheduler's own `action_scheduler_ensure_recurring_actions`
	 * (fired once daily so extensions can verify their recurring actions are still scheduled) when
	 * that mechanism is available, so the schedule survives a lost/failed recurring action without
	 * depending on an admin page load; falls back to `admin_init` on an older bundled Action
	 * Scheduler where that hook does not exist. `$unique = true` additionally guards against a
	 * duplicate being queued if this ever runs concurrently with itself.
	 *
	 * @since 1.0.0
	 */
	public function schedule_cleanup(): void {
		if ( ! as_has_scheduled_action( self::CLEANUP_HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::CLEANUP_HOOK, array(), self::GROUP, true );
		}
	}

	/**
	 * Whether a `rest_post_dispatch` request is a Store API checkout submission: `POST` to the
	 * checkout route, registered both as `/wc/store/v1/checkout` and `/wc/store/checkout`
	 * (`Automattic\WooCommerce\StoreApi\RoutesController`).
	 *
	 * @param mixed $request Value of the filter's third argument.
	 */
	private function is_checkout_submission( mixed $request ): bool {
		return $request instanceof WP_REST_Request
			&& 'POST' === $request->get_method()
			&& 1 === preg_match( '#^/wc/store(?:/v1)?/checkout$#', $request->get_route() );
	}

	/**
	 * Whether a `rest_post_dispatch` value reports an error response.
	 *
	 * @param mixed $response Value of the filter's first argument.
	 */
	private function is_error_response( mixed $response ): bool {
		if ( $response instanceof WP_Error ) {
			return true;
		}

		return $response instanceof WP_REST_Response && $response->is_error();
	}

	/**
	 * Stock item demand of an order's product lines, with the quantity WooCommerce reserves for each line.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array{units: Quantity, set: \Stocker\Domain\RequirementSet, ready_item_id: int|null}>
	 */
	private function demand_for_order( WC_Order $order ): array {
		$lines = array();

		foreach ( $order->get_items() as $line ) {
			if ( ! $line instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $line->get_product();

			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			/** This filter is documented in WooCommerce includes/wc-stock-functions.php */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- re-invoking WooCommerce's own filter (not a hook this plugin defines) to match the quantity wc_reserve_stock_for_order() would reserve for this line.
			$quantity = apply_filters( 'woocommerce_order_item_quantity', $line->get_quantity(), $order, $line );

			if ( is_numeric( $quantity ) && $quantity > 0 ) {
				$lines[] = array( $product, 0 + $quantity );
			}
		}

		// Managed and not exempted by backorders (ReserveStock.php:122) is checked by demand().
		return $this->consumption->demand( $lines );
	}

	/**
	 * Shopper-facing checkout error.
	 *
	 * @param Shortage $shortage First shortage.
	 */
	private function message( Shortage $shortage ): string {
		$item = $this->items->find( $shortage->item_id );

		return sprintf(
			/* translators: %s: stock item name. */
			__( 'Sorry, there is not enough %s in stock to complete your order. Please adjust your cart and try again.', 'kishkin-stocker' ),
			esc_html( null === $item ? '#' . $shortage->item_id : $item->name )
		);
	}
}
