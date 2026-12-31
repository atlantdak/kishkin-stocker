<?php
/**
 * Stocker - Order line reconciliation.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Orders;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Stocker\Contracts\Registrable;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\OrderLineRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Domain\LineSplit;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementReason;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Quantity;
use Stocker\Domain\RequirementSet;
use Stocker\Integration\Logger;
use Stocker\Requirements\RequirementResolver;
use Stocker\Stock\MaterializationService;
use Stocker\Stock\ReadyUnits;
use Stocker\Stock\StockService;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps stock item consumption of order lines in step with WooCommerce `_reduced_stock` and
 * `_restock_refunded_items`.
 *
 * Hook callbacks never let an exception escape into WooCommerce: its order flows would swallow it
 * (`WC_Order::status_transition()` catches exceptions) and skip the rest of the flow — hold releases,
 * emails, `woocommerce_order_status_changed`, the remaining line reductions. A failure is logged
 * (`Logger`) and the order is queued for repair on the `stocker_reconcile_order` Action
 * Scheduler hook, whose callback reconciles the whole order again and may throw (Action Scheduler
 * records the failure). `reconcile_line()` and `reconcile_order()` themselves still throw.
 *
 * @since 1.0.0
 */
final class OrderLineReconciler implements Registrable {

	public const REPAIR_HOOK = 'stocker_reconcile_order';

	public const GROUP = 'stocker';

	/**
	 * Admin actions that edit order lines: the AJAX handlers used by the order-edit screen's
	 * inline item editor, and `woocommerce_process_shop_order_meta` (the classic order screen's
	 * "Update" button, which saves order items via `WC_Meta_Box_Order_Items::save()` →
	 * `wc_save_order_items()`).
	 */
	private const ORDER_EDIT_ACTIONS = array(
		'wp_ajax_woocommerce_save_order_items',
		'wp_ajax_woocommerce_add_order_item',
		'wp_ajax_woocommerce_remove_order_item',
		'woocommerce_process_shop_order_meta',
	);

	/**
	 * Status transitions on which WooCommerce reduces or restores a whole order's stock. A status change saved
	 * from the order edit screen runs inside `woocommerce_process_shop_order_meta`, but it is a cancellation (or
	 * a payment), not an edit: its movements keep the `order` / `restore` label.
	 */
	private const STATUS_STOCK_ACTIONS = array(
		'woocommerce_order_status_cancelled',
		'woocommerce_order_status_pending',
		'woocommerce_order_status_processing',
		'woocommerce_order_status_completed',
		'woocommerce_order_status_on-hold',
		'woocommerce_payment_complete',
	);

	/**
	 * Constructor.
	 *
	 * @param OrderLineRepository    $lines           Order line storage.
	 * @param RequirementResolver    $resolver        Requirement resolver.
	 * @param StockService           $stock           Stock writer.
	 * @param DeadlockRetry          $retry           Transactions retried on deadlock when outermost.
	 * @param MaterializationService $materialization Materialization (batched during order stock operations).
	 * @param ReadyUnits             $ready           Ready units lookups.
	 * @param StockItemRepository    $items           Row locks on stock items.
	 */
	public function __construct(
		private readonly OrderLineRepository $lines,
		private readonly RequirementResolver $resolver,
		private readonly StockService $stock,
		private readonly DeadlockRetry $retry,
		private readonly MaterializationService $materialization,
		private readonly ReadyUnits $ready,
		private readonly StockItemRepository $items
	) {
	}

	/**
	 * Hooks order line saves and order-level stock events.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'woocommerce_new_order_item', array( $this, 'on_order_item_saved' ), 20, 3 );
		add_action( 'woocommerce_update_order_item', array( $this, 'on_order_item_saved' ), 20, 3 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'begin_batch' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_can_restore_order_stock', array( $this, 'begin_batch' ), PHP_INT_MAX, 1 );
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'on_order_stock_changed' ), 20, 1 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'on_order_stock_changed' ), 20, 1 );
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'end_batch' ), 30, 0 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'end_batch' ), 30, 0 );
		add_action( self::REPAIR_HOOK, array( $this, 'repair_order' ), 10, 1 );
	}

	/**
	 * Starts a materialization batch when WooCommerce is about to change an order's product stock.
	 *
	 * WooCommerce normally fires `woocommerce_reduce_order_stock` / `woocommerce_restore_order_stock` after this
	 * filter returns true, which ends the batch (`end_batch()`). It does not when a later filter at PHP_INT_MAX
	 * returns false or an exception escapes its reduction loop (parked, M2 exit review): the batch then stays
	 * open and products materialize late, when `MaterializationService::flush_all()` runs at request shutdown or
	 * after the current Action Scheduler action.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $allowed Whether WooCommerce may change the order's stock.
	 * @return mixed Unchanged.
	 */
	public function begin_batch( mixed $allowed ): mixed {
		if ( $allowed ) {
			$this->materialization->defer();
		}

		return $allowed;
	}

	/**
	 * Ends the materialization batch of an order stock operation.
	 *
	 * @since 1.0.0
	 */
	public function end_batch(): void {
		$this->materialization->flush();
	}

	/**
	 * Order item saved: reconciles the line; a failure is logged and the order queued for repair.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $item_id  Order item ID.
	 * @param mixed $item     Order item.
	 * @param mixed $order_id Order ID.
	 */
	public function on_order_item_saved( mixed $item_id, mixed $item = null, mixed $order_id = 0 ): void {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		try {
			$this->reconcile_line( $item );
		} catch ( Throwable $e ) {
			$this->log_and_queue_repair(
				$item->get_order_id(),
				sprintf( 'Could not reconcile order %1$d line %2$d', $item->get_order_id(), $item->get_id() ),
				$e,
				array(
					'order_id'      => $item->get_order_id(),
					'order_item_id' => $item->get_id(),
				)
			);
		}
	}

	/**
	 * WooCommerce reduced or restored an order's stock: reconciles every line (safety net); a
	 * failure is logged and the order queued for repair.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order Order.
	 */
	public function on_order_stock_changed( mixed $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		try {
			$this->reconcile_order( $order );
		} catch ( Throwable $e ) {
			$this->log_and_queue_repair(
				$order->get_id(),
				sprintf( 'Could not reconcile order %d', $order->get_id() ),
				$e,
				array( 'order_id' => $order->get_id() )
			);
		}
	}

	/**
	 * Action Scheduler callback of `stocker_reconcile_order`: reconciles every line of the
	 * order. Throws on failure, so Action Scheduler marks the action failed.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order_id Order ID.
	 */
	public function repair_order( mixed $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );

		if ( $order instanceof WC_Order ) {
			$this->reconcile_order( $order );
		}
	}

	/**
	 * Reconciles every product line of an order. Throws when a line cannot be reconciled.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $order Order.
	 */
	public function reconcile_order( mixed $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		foreach ( $order->get_items() as $line ) {
			if ( $line instanceof WC_Order_Item_Product ) {
				$this->reconcile_line( $line );
			}
		}
	}

	/**
	 * Puts back items consumed by the lines of an order's refunds.
	 *
	 * Version 1.0.4 and older counted those lines as sales on WooCommerce 11.4+ (see `snapshot_candidate()`). Runs only
	 * from the repair tools, never on its own: a merchant may already have corrected the stock by hand. The rows are
	 * deleted with the return, so a second run finds nothing. Movements carry the order's ID, not the refund's.
	 *
	 * @since 1.0.6
	 *
	 * @param WC_Order $order Order whose refunds are checked.
	 *
	 * @throws \Stocker\Database\DatabaseException When a query fails and cannot be retried.
	 */
	public function release_refund_lines( WC_Order $order ): void {
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items() as $line ) {
				if ( $line instanceof WC_Order_Item_Product && null !== $this->lines->line_kind( $line->get_id() ) ) {
					$this->release_line( $line->get_id(), $order->get_id() );
				}
			}
		}
	}

	/**
	 * Returns everything a line consumed and forgets the line.
	 *
	 * @param int $line_id  Order item ID.
	 * @param int $order_id Order ID recorded in the ledger.
	 */
	private function release_line( int $line_id, int $order_id ): void {
		$this->retry->run(
			function () use ( $line_id, $order_id ): void {
				$user_id = get_current_user_id();

				foreach ( $this->lines->lock( $line_id ) as $item_id => $row ) {
					if ( $row['consumed']->is_zero() ) {
						continue;
					}

					try {
						$this->stock->adjust( $item_id, $row['consumed'], new MovementContext( MovementReason::Restore, $user_id > 0 ? $user_id : null, $order_id, $line_id ) );
					} catch ( NotFoundException $e ) {
						Logger::error( sprintf( 'Could not return deleted stock item %1$d for order %2$d', $item_id, $order_id ), $e, array( 'order_id' => $order_id ) );
					}
				}

				$this->lines->delete_line( $line_id );
			}
		);
	}

	/**
	 * Applies WooCommerce's current `_reduced_stock` and `_restock_refunded_items` to one line (spec 2026-09-15 §4.3).
	 *
	 * Opens no transaction when there is nothing to do: a line with no snapshot whose product WooCommerce has not
	 * reduced, or that does not count, returns before `Transaction::run()` (a depth-1 `START TRANSACTION` would commit
	 * a foreign transaction). Everything that runs filters — the snapshot's requirements and whether a ready line may
	 * still take ready units — is resolved before the transaction.
	 *
	 * Lock order inside the transaction (global rule, spec §4.3): the snapshot `INSERT IGNORE`, then this line's rows
	 * (`SELECT … FOR UPDATE`), then stock items in ascending ID order — explicitly with `lock_stock()` before reading
	 * ready stock for an increase, otherwise through `StockService::adjust()` in the same order. Retried on a
	 * deadlock when outermost (`DeadlockRetry`).
	 *
	 * Refunds are detected from the persisted counter, never from in-memory state, so a queued repair reaches the
	 * same result; a repair after several failed inline runs applies their aggregate net change (spec §4.4).
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order_Item_Product $line Order line.
	 *
	 * @throws \Stocker\Database\DatabaseException When a query fails and cannot be retried.
	 */
	public function reconcile_line( WC_Order_Item_Product $line ): void {
		$line_id = $line->get_id();

		if ( $line_id <= 0 ) {
			return;
		}

		$kind       = $this->lines->line_kind( $line_id );
		$snapshot   = null;
		$take_ready = false;

		if ( null === $kind ) {
			$snapshot = $this->snapshot_candidate( $line, $line_id );

			if ( null === $snapshot ) {
				return;
			}

			$take_ready = null !== $snapshot['ready_item_id'];
		} elseif ( OrderLineRepository::KIND_READY === $kind ) {
			$take_ready = $this->takes_ready_units( $line );
		}

		$this->retry->run(
			function () use ( $line, $line_id, $snapshot, $take_ready ): void {
				if ( null !== $snapshot ) {
					$this->lines->snapshot( $line_id, $line->get_order_id(), $snapshot['set'], $snapshot['ready_item_id'], $snapshot['restocked'] );
				}

				$rows = $this->lines->lock( $line_id );

				if ( array() !== $rows ) {
					$this->apply( $line, $line_id, $rows, $take_ready );
				}
			}
		);
	}

	/**
	 * Moves stock for one locked line and stores its next split.
	 *
	 * @param WC_Order_Item_Product $line       Order line.
	 * @param int                   $line_id    Order item ID.
	 * @param array                 $rows       Locked rows, keyed by stock item ID ascending.
	 * @param bool                  $take_ready Whether an increase may take ready units.
	 *
	 * @phpstan-param array<int, array{kind: string, per_unit: Quantity, consumed: Quantity, units: Quantity, restocked: Quantity}> $rows
	 */
	private function apply( WC_Order_Item_Product $line, int $line_id, array $rows, bool $take_ready ): void {
		$ready_item_id = null;
		$ready         = Quantity::zero();
		$made          = null;
		$restocked     = Quantity::zero();

		// $restocked always comes from the same row $made is read from (the first material row, or the
		// ready row when there is none): both describe the same line, and reading them from different
		// rows would let them disagree if a row ever fell out of step (audit finding #7, moved from 4.6).
		foreach ( $rows as $item_id => $row ) {
			if ( OrderLineRepository::KIND_READY === $row['kind'] ) {
				$ready_item_id = $item_id;
				$ready         = $row['units'];

				if ( null === $made ) {
					$restocked = $row['restocked'];
				}
			} elseif ( null === $made ) {
				$made      = $row['units'];
				$restocked = $row['restocked'];
			}
		}

		$state       = new LineSplit( $ready, $made ?? Quantity::zero(), $restocked );
		$reduced     = $this->meta_units( $line_id, '_reduced_stock' );
		$ready_stock = Quantity::zero();

		if ( null !== $ready_item_id && $take_ready && $reduced->greater_than( $state->ready->add( $state->made ) ) ) {
			foreach ( array_keys( $rows ) as $item_id ) {
				$locked = $this->items->lock_stock( $item_id );

				if ( $item_id === $ready_item_id && null !== $locked ) {
					$ready_stock = $locked;
				}
			}
		}

		$change  = $state->next( $reduced, $this->meta_units( $line_id, '_restock_refunded_items' ), null !== $ready_item_id, $take_ready, $ready_stock );
		$user_id = get_current_user_id();

		foreach ( $rows as $item_id => $row ) {
			$is_ready = OrderLineRepository::KIND_READY === $row['kind'];
			$moves    = $is_ready
				? array(
					array( $change->take_ready->negate(), $this->reason( true ) ),
					array( $change->refund_to_ready, MovementReason::Refund ),
					array( $change->return_ready, $this->reason( false ) ),
				)
				: array(
					array( $row['per_unit']->multiply( $change->make )->negate(), $this->reason( true ) ),
					array( $row['per_unit']->multiply( $change->refund_materials ), MovementReason::Refund ),
					array( $row['per_unit']->multiply( $change->return_materials ), $this->reason( false ) ),
				);
			$consumed = $row['consumed'];

			foreach ( $moves as list( $delta, $reason ) ) {
				if ( $delta->is_zero() ) {
					continue;
				}

				// A hard-deleted stock item (never through this plugin's own UI, but a row can still go
				// missing) must not turn this into a permanently failing repair: there is no stock left to
				// move, so the failure is logged and this move alone is skipped; the line's own bookkeeping
				// (below) still advances, so a queued repair does not keep repeating the same dead move.
				try {
					$this->stock->adjust( $item_id, $delta, new MovementContext( $reason, $user_id > 0 ? $user_id : null, $line->get_order_id(), $line_id ) );
					$consumed = $consumed->subtract( $delta );
				} catch ( NotFoundException $e ) {
					Logger::error(
						sprintf( 'Could not move deleted stock item %1$d for order %2$d line %3$d', $item_id, $line->get_order_id(), $line_id ),
						$e,
						array(
							'order_id'      => $line->get_order_id(),
							'order_item_id' => $line_id,
							'item_id'       => $item_id,
						)
					);
				}
			}//end foreach

			$units = $is_ready ? $change->next->ready : $change->next->made;

			if ( ! $consumed->equals( $row['consumed'] ) || ! $units->equals( $row['units'] ) || ! $change->next->restocked->equals( $row['restocked'] ) ) {
				$this->lines->update_row( $line_id, $item_id, $consumed, $units, $change->next->restocked );
			}
		}//end foreach
	}

	/**
	 * Logs a reconciliation failure and queues the order for repair once (unique pending action).
	 * Never throws: a failure to queue is logged too.
	 *
	 * @param int                  $order_id Order to repair; nothing is queued when not positive.
	 * @param string               $what     What failed.
	 * @param Throwable            $error    The caught failure.
	 * @param array<string, mixed> $context  IDs for log handlers.
	 */
	private function log_and_queue_repair( int $order_id, string $what, Throwable $error, array $context ): void {
		Logger::error( $what, $error, $context );

		if ( $order_id <= 0 ) {
			return;
		}

		try {
			$args = array( $order_id );

			if ( ! as_has_scheduled_action( self::REPAIR_HOOK, $args, self::GROUP ) ) {
				as_enqueue_async_action( self::REPAIR_HOOK, $args, self::GROUP, true );
			}
		} catch ( Throwable $queue_error ) {
			Logger::error( sprintf( 'Could not queue the reconciliation of order %d', $order_id ), $queue_error, array( 'order_id' => $order_id ) );
		}
	}

	/**
	 * Snapshot for a line that has none yet, or null when it needs none: WooCommerce has not reduced it, it belongs
	 * to a refund, or its product does not count. Runs outside any transaction (filters run here).
	 *
	 * @param WC_Order_Item_Product $line    Order line.
	 * @param int                   $line_id Order item ID.
	 * @return array{set: RequirementSet, ready_item_id: int|null, restocked: Quantity}|null
	 */
	private function snapshot_candidate( WC_Order_Item_Product $line, int $line_id ): ?array {
		if ( ! $this->meta_units( $line_id, '_reduced_stock' )->is_positive() ) {
			return null;
		}

		// WooCommerce 11.4+ copies `_reduced_stock` from the order line to the refund's own line. That line consumed
		// nothing: the refund reaches the order line through `_restock_refunded_items`.
		if ( 'shop_order_refund' === OrderUtil::get_order_type( $line->get_order_id() ) ) {
			return null;
		}

		$product = $line->get_product();

		if ( ! $product instanceof WC_Product || ! $this->resolver->is_managed( $product ) ) {
			return null;
		}

		return array(
			'set'           => $this->resolver->for_product( $product ),
			'ready_item_id' => $this->ready->counted_item( $product )?->id,
			'restocked'     => $this->meta_units( $line_id, '_restock_refunded_items' ),
		);
	}

	/**
	 * Whether a ready line's product still counts ready units (spec §4.6). Runs outside any transaction.
	 *
	 * @param WC_Order_Item_Product $line Order line.
	 */
	private function takes_ready_units( WC_Order_Item_Product $line ): bool {
		$product = $line->get_product();

		return $product instanceof WC_Product && $this->resolver->is_managed( $product ) && null !== $this->ready->counted_item( $product );
	}

	/**
	 * A persisted order item meta as a quantity, read by item ID (never from a possibly stale item instance,
	 * see the M2 learnings); non-numeric is 0. Negative values are passed on; `LineSplit` counts them as 0.
	 *
	 * @param int    $order_item_id Order item ID.
	 * @param string $key           `_reduced_stock` or `_restock_refunded_items`.
	 */
	private function meta_units( int $order_item_id, string $key ): Quantity {
		$meta = wc_get_order_item_meta( $order_item_id, $key, true );

		return is_numeric( $meta ) ? Quantity::from_number( 0 + $meta ) : Quantity::zero();
	}

	/**
	 * Ledger label for a non-refund change: `order` / `restore` inside a status transition (also one saved from the
	 * order edit screen), `order_edit` inside the other admin order edit actions, otherwise `order` for
	 * consumption and `restore` for a return. Refunds are always labelled `refund` by the caller.
	 *
	 * @param bool $consume True when stock is taken.
	 */
	private function reason( bool $consume ): MovementReason {
		foreach ( self::STATUS_STOCK_ACTIONS as $action ) {
			if ( doing_action( $action ) ) {
				return $consume ? MovementReason::Order : MovementReason::Restore;
			}
		}

		foreach ( self::ORDER_EDIT_ACTIONS as $action ) {
			if ( doing_action( $action ) ) {
				return MovementReason::OrderEdit;
			}
		}

		return $consume ? MovementReason::Order : MovementReason::Restore;
	}
}
