<?php
/**
 * Stocker - Deadlock retry for outermost transactions.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs work in `Transaction::run()` and retries the whole call when InnoDB reports a deadlock.
 *
 * The retry always happens outside the callback: a failed attempt has already rolled back and must
 * re-acquire its locks from a clean state, and callbacks never catch `DatabaseException` themselves
 * (see `Transaction`). Retries happen only when BOTH hold, checked before every attempt:
 * - the call is the true outermost, non-savepoint transaction (`Transaction::depth() === 0` and
 *   not `Transaction::uses_savepoints()`). A nested call, or a savepoint-mode call inside an
 *   uncontrolled outer transaction, cannot release the locks that outer transaction holds, so a
 *   retry would not resolve the contention;
 * - the failure is a deadlock (`DeadlockDetector::reported_in()`). Lock wait timeouts and every
 *   other `DatabaseException` rethrow immediately (see `DeadlockDetector` for why).
 *
 * Used by `HoldService::hold_for_order()`, `OrderLineReconciler::reconcile_line()`,
 * `ProductStockService::make()` and `StockService::adjust()`/`set()`/`create_item()` (so every REST
 * stock write, including `ItemsController::change_stock()` and `create_item()`, retries when it is
 * the outermost transaction).
 *
 * @since 1.0.0
 */
final class DeadlockRetry {

	/**
	 * Total attempts before a deadlock is rethrown.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Bound on how many `getPrevious()` links `is_deadlock()` walks, so a pathological exception
	 * chain cannot make a retry decision loop or take unbounded time.
	 */
	private const MAX_CHAIN_DEPTH = 5;

	/**
	 * Constructor.
	 *
	 * @param Transaction $transaction Transactions.
	 */
	public function __construct( private readonly Transaction $transaction ) {
	}

	/**
	 * Runs the callback in a transaction, retrying the whole transaction on a deadlock.
	 *
	 * @since 1.0.0
	 *
	 * @template T
	 * @param callable(): T $callback Work; must be safe to run again from the start.
	 * @return T
	 *
	 * @throws DatabaseException When every attempt deadlocks, or the failure is not retryable.
	 */
	public function run( callable $callback ): mixed {
		$attempt = 0;

		while ( true ) {
			++$attempt;

			$outermost = $this->is_outermost();

			try {
				return $this->transaction->run( $callback );
			} catch ( DatabaseException $e ) {
				if ( ! $outermost || $attempt >= self::MAX_ATTEMPTS || ! self::is_deadlock( $e ) ) {
					throw $e;
				}
			}
		}
	}

	/**
	 * Whether $e, or any exception in its `getPrevious()` chain, reports a deadlock.
	 *
	 * A deadlock inside a nested savepoint (e.g. `StockService::adjust()` called from
	 * `OrderLineReconciler::reconcile_line()`) surfaces here not as the deadlock itself, but as
	 * `Transaction::run()`'s own `DatabaseException( 'Transaction rollback failed after the callback
	 * threw.' )`: the nested level's `ROLLBACK TO SAVEPOINT` can itself fail once InnoDB has already
	 * rolled back the whole connection's transaction for the deadlock, and that wrapper's message
	 * alone never contains the driver's deadlock signature — only its `getPrevious()` (the original
	 * deadlocked callback's exception) does. Walking the chain, bounded by `MAX_CHAIN_DEPTH`, finds
	 * that signature wherever it landed.
	 *
	 * @param Throwable $e Exception caught from `Transaction::run()`.
	 */
	private static function is_deadlock( Throwable $e ): bool {
		$current = $e;

		for ( $depth = 0; $depth < self::MAX_CHAIN_DEPTH && null !== $current; ++$depth ) {
			if ( $current instanceof DatabaseException && DeadlockDetector::reported_in( $current->getMessage() ) ) {
				return true;
			}

			$current = $current->getPrevious();
		}

		return false;
	}

	/**
	 * Whether the next `Transaction::run()` call is the true outermost, non-savepoint transaction.
	 *
	 * Filterable so integration tests can force it: the suite always runs in savepoint mode inside
	 * the test's own transaction (`tests/Integration/bootstrap.php`), where this is otherwise always
	 * false and the retry path unreachable. Production code has no reason to touch the filter.
	 */
	private function is_outermost(): bool {
		$outermost = 0 === $this->transaction->depth() && ! $this->transaction->uses_savepoints();

		/**
		 * Filters whether a deadlock-retrying transaction counts as the true outermost transaction.
		 * Testing only; see docs/hooks.md.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $outermost Whether the call is genuinely the outermost transaction.
		 */
		return (bool) apply_filters( 'stocker_deadlock_retry_outermost_override', $outermost );
	}
}
