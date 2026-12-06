<?php
/**
 * Stocker - Stock service.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Stock;

use Stocker\Database\DatabaseException;
use Stocker\Database\DeadlockRetry;
use Stocker\Database\MovementRepository;
use Stocker\Database\RequirementRepository;
use Stocker\Database\StockItemRepository;
use Stocker\Database\Transaction;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementContext;
use Stocker\Domain\NotFoundException;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemData;
use Stocker\Domain\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * The only writer of stock values: atomic change plus ledger row in one transaction, retried on
 * deadlock when it is the outermost transaction (`DeadlockRetry`).
 *
 * @since 1.0.0
 */
final class StockService {

	/**
	 * Constructor.
	 *
	 * @param StockItemRepository   $items        Items.
	 * @param MovementRepository    $movements    Ledger.
	 * @param Transaction           $transaction  Transactions.
	 * @param DeadlockRetry         $retry        Transactions retried on deadlock when outermost.
	 * @param RequirementRepository $requirements Recipe lines, read for the unit lock.
	 */
	public function __construct(
		private readonly StockItemRepository $items,
		private readonly MovementRepository $movements,
		private readonly Transaction $transaction,
		private readonly DeadlockRetry $retry,
		private readonly RequirementRepository $requirements
	) {
	}

	/**
	 * Whether an item's unit can no longer change: a recipe uses it, or it has a movement other than the opening
	 * stock written when it was created (R11). The opening stock is the movement `create_item()` recorded in
	 * `opening_movement_id`; an item without that marker and with any movement counts as moved.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItem $item Item.
	 *
	 * @throws DatabaseException When a read fails.
	 */
	public function unit_locked( StockItem $item ): bool {
		if ( array() !== $this->requirements->product_ids_for_items( array( $item->id ) ) ) {
			return true;
		}

		$movements = $this->movements->for_item( $item->id, 2 );

		if ( array() === $movements ) {
			return false;
		}

		if ( count( $movements ) > 1 ) {
			return true;
		}

		return $movements[0]->id !== $this->items->opening_movement_id( $item->id );
	}

	/**
	 * Updates an item's editable fields from a patch built against the row as it is under the row lock.
	 *
	 * The row is locked and re-read inside the transaction (retried on deadlock when outermost), and `$build` turns
	 * that fresh row into the fields to save, so a value the caller did not change is never written back from an
	 * older read. A unit change is rejected while the unit is locked, judged under the same lock (R11): a movement or
	 * recipe line committed by a concurrent transaction is seen, and one still waiting for the lock finds the new
	 * unit.
	 *
	 * @since 1.0.0
	 *
	 * @param int                                $id    Item ID.
	 * @param callable(StockItem): StockItemData $build Builds the fields to save from the locked row.
	 *
	 * Throws `NotFoundException` when the item does not exist, and `ValidationException` when the unit changes while
	 * locked (`unit: locked`), the SKU belongs to another item (`sku: duplicate`) or `$build` rejects the fields.
	 */
	public function update_item( int $id, callable $build ): StockItem {
		return $this->retry->run(
			function () use ( $id, $build ): StockItem {
				$current = $this->items->lock_item( $id );

				if ( null === $current ) {
					throw new NotFoundException( 'Stock item not found.' );
				}

				$data = $build( $current );

				if ( $data->unit !== $current->unit && $this->unit_locked( $current ) ) {
					throw new ValidationException( array( 'unit' => 'locked' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
				}

				try {
					return $this->items->update( $id, $data );
				} catch ( DatabaseException $e ) {
					if ( null !== $data->sku && $this->items->sku_exists( $data->sku, $id ) ) {
						throw new ValidationException( array( 'sku' => 'duplicate' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
					}

					throw $e;
				}
			}
		);
	}

	/**
	 * Adds a signed delta to an item's stock.
	 *
	 * @since 1.0.0
	 *
	 * @param int             $item_id  Stock item ID.
	 * @param Quantity        $delta    Signed change.
	 * @param MovementContext $context  Why and who.
	 * @param Quantity|null   $floor    Lowest allowed result, checked under the row lock; null allows any result.
	 * @param Quantity|null   $expected Stock the caller last saw, checked under the row lock; null skips the check.
	 * @return Movement|null Null when the delta is zero.
	 *
	 * @throws NotFoundException     When the item does not exist.
	 * @throws ValidationException   When the result would be below the floor (`quantity: negative`).
	 * @throws StockChangedException When $expected no longer matches the stock found under the row lock.
	 */
	public function adjust( int $item_id, Quantity $delta, MovementContext $context, ?Quantity $floor = null, ?Quantity $expected = null ): ?Movement {
		if ( $delta->is_zero() && null === $expected ) {
			return null;
		}

		$movement = $this->retry->run(
			function () use ( $item_id, $delta, $context, $floor, $expected ): ?Movement {
				if ( null !== $floor || null !== $expected ) {
					$current = $this->items->lock_stock( $item_id );

					if ( null === $current ) {
						throw new NotFoundException( 'Stock item not found.' );
					}

					if ( null !== $expected && ! $current->equals( $expected ) ) {
						throw new StockChangedException( $this->current_item( $item_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stock item data, not output.
					}

					if ( null !== $floor && $current->add( $delta )->less_than( $floor ) ) {
						throw new ValidationException( array( 'quantity' => 'negative' ) );
					}
				}

				if ( $delta->is_zero() ) {
					return null;
				}

				$stock_after = $this->items->increment_stock( $item_id, $delta );

				return $this->movements->insert( $item_id, $delta, $stock_after, $context );
			}
		);

		if ( null !== $movement ) {
			$this->dispatch_after_commit( $movement );
		}

		return $movement;
	}

	/**
	 * Sets an item's stock to an absolute value, recording the difference.
	 *
	 * @since 1.0.0
	 *
	 * @param int             $item_id  Stock item ID.
	 * @param Quantity        $target   New stock.
	 * @param MovementContext $context  Why and who.
	 * @param Quantity|null   $expected Stock the caller last saw, checked under the row lock; null skips the check.
	 * @return Movement|null Null when the stock already equals the target.
	 *
	 * @throws NotFoundException     When the item does not exist.
	 * @throws StockChangedException When $expected no longer matches the stock found under the row lock.
	 */
	public function set( int $item_id, Quantity $target, MovementContext $context, ?Quantity $expected = null ): ?Movement {
		$movement = $this->retry->run(
			function () use ( $item_id, $target, $context, $expected ): ?Movement {
				$current = $this->items->lock_stock( $item_id );

				if ( null === $current ) {
					throw new NotFoundException( 'Stock item not found.' );
				}

				if ( null !== $expected && ! $current->equals( $expected ) ) {
					throw new StockChangedException( $this->current_item( $item_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Stock item data, not output.
				}

				$delta = $target->subtract( $current );

				if ( $delta->is_zero() ) {
					return null;
				}

				$stock_after = $this->items->increment_stock( $item_id, $delta );

				return $this->movements->insert( $item_id, $delta, $stock_after, $context );
			}
		);

		if ( null !== $movement ) {
			$this->dispatch_after_commit( $movement );
		}

		return $movement;
	}

	/**
	 * Creates an item and, when $initial is non-zero, applies it as the opening stock, both in one
	 * transaction retried on deadlock: the row and its opening stock either both persist or neither
	 * does (spec M2). The insert still writes stock 0; only this class ever applies the starting
	 * value, as a single ledger movement.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItemData   $data    Fields for the new item.
	 * @param Quantity        $initial Starting stock; zero records no movement.
	 * @param MovementContext $context Why and who, used only when $initial is non-zero.
	 */
	public function create_item( StockItemData $data, Quantity $initial, MovementContext $context ): StockItem {
		return $this->retry->run(
			function () use ( $data, $initial, $context ): StockItem {
				try {
					$item = $this->items->insert( $data );
				} catch ( DatabaseException $e ) {
					if ( null !== $data->sku && $this->items->sku_exists( $data->sku, 0 ) ) {
						throw new ValidationException( array( 'sku' => 'duplicate' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Array of field codes, not output.
					}

					throw $e;
				}

				if ( ! $initial->is_zero() ) {
					$opening = $this->set( $item->id, $initial, $context );

					if ( null !== $opening ) {
						$this->items->set_opening_movement( $item->id, $opening->id );
					}

					$item = $this->items->find( $item->id ) ?? $item;
				}

				return $item;
			}
		);
	}

	/**
	 * Deletes an item that was never used: no recipe uses it and its ledger holds nothing but its opening stock. The
	 * item row and that opening movement go in one transaction; judged under the row lock, so a movement or recipe
	 * line committed meanwhile keeps the item. Used by "Remove example" (R17).
	 *
	 * @since 1.1.0
	 *
	 * @param int $item_id Stock item ID.
	 * @return bool Whether the item was deleted; false when it was kept, or does not exist.
	 */
	public function discard_if_untouched( int $item_id ): bool {
		return $this->retry->run(
			function () use ( $item_id ): bool {
				$item = $this->items->lock_item( $item_id );

				if ( null === $item || $this->unit_locked( $item ) ) {
					return false;
				}

				$this->movements->delete_for_item( $item_id );
				$this->items->delete( $item_id );

				return true;
			}
		);
	}

	/**
	 * Current item, for a `StockChangedException` raised under the row lock.
	 *
	 * @param int $item_id Stock item ID.
	 *
	 * @throws NotFoundException When the item does not exist.
	 */
	private function current_item( int $item_id ): StockItem {
		$item = $this->items->find( $item_id );

		if ( null === $item ) {
			throw new NotFoundException( 'Stock item not found.' );
		}

		return $item;
	}

	/**
	 * Fires the stock-changed action once the outermost transaction commits.
	 *
	 * @param Movement $movement Recorded movement.
	 */
	private function dispatch_after_commit( Movement $movement ): void {
		$this->transaction->after_commit(
			function () use ( $movement ): void {
				$item = $this->items->find( $movement->item_id );

				if ( null === $item ) {
					return;
				}

				/**
				 * Fires after a stock item's stock changed and the change was committed.
				 *
				 * @since 1.0.0
				 *
				 * @param \Stocker\Domain\StockItem $item     Item with its current stock.
				 * @param Movement                       $movement The recorded movement.
				 */
				do_action( 'stocker_stock_changed', $item, $movement );
			}
		);
	}
}
