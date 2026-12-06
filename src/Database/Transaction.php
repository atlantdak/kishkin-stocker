<?php
/**
 * Stocker - Database transactions.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Nestable transactions (savepoints for inner levels) with after-commit callbacks.
 *
 * This class must own the outermost MySQL transaction: its depth-1 START TRANSACTION
 * implicitly commits any transaction another plugin opened on the same connection, and
 * after-commit callbacks fire when its own COMMIT succeeds. Savepoint mode (filter
 * `stocker_db_savepoints`) exists for test harnesses that already hold a transaction;
 * there, callbacks fire on release of the plugin's outermost savepoint.
 *
 * After-commit listeners run once the change is already committed: a listener exception
 * never undoes the change, and it never stops the remaining listeners from running — each
 * runs in isolation and a failure is only reported via wp_trigger_error().
 *
 * Never catch DatabaseException inside a callback passed to run() and continue: a failed
 * savepoint rollback can mean the server already rolled back the whole transaction (a lost
 * savepoint after a deadlock, for example), so later statements in that callback would run
 * outside any transaction.
 *
 * @since 1.0.0
 */
final class Transaction {

	/**
	 * Current nesting depth.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * After-commit callbacks per depth level.
	 *
	 * @var array<int, list<callable(): void>>
	 */
	private array $callbacks = array();

	/**
	 * Constructor.
	 *
	 * @param wpdb $wpdb           Database connection.
	 * @param bool $use_savepoints Use SAVEPOINT at depth 0 too (for code already inside a transaction).
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly bool $use_savepoints = false
	) {
	}

	/**
	 * Runs the callback in a transaction; rolls back and rethrows on any throwable.
	 *
	 * @since 1.0.0
	 *
	 * @template T
	 * @param callable(): T $callback Work.
	 * @return T
	 *
	 * @throws Throwable Whatever the callback throws.
	 * @throws DatabaseException When the callback threw and the rollback statement then also fails; wraps the original throwable.
	 */
	public function run( callable $callback ): mixed {
		$this->begin();

		try {
			$result = $callback();
		} catch ( Throwable $e ) {
			if ( null !== $this->try_rollback() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the chained previous exception (for debugging), not printed output.
				throw new DatabaseException( 'Transaction rollback failed after the callback threw.', 0, $e );
			}

			throw $e;
		}

		$this->commit();

		return $result;
	}

	/**
	 * Current nesting depth: 0 when no transaction or savepoint is currently open.
	 *
	 * @since 1.0.0
	 */
	public function depth(): int {
		return $this->depth;
	}

	/**
	 * Whether this instance always uses SAVEPOINT, even at depth 0 (the `stocker_db_savepoints`
	 * filter). True here means some other, uncontrolled transaction may already be open on the
	 * connection (a test harness's own wrapping transaction, typically), so even a depth-0 call is
	 * not a true outermost MySQL transaction.
	 *
	 * @since 1.0.0
	 */
	public function uses_savepoints(): bool {
		return $this->use_savepoints;
	}

	/**
	 * Runs the callback after the outermost commit, or immediately when no transaction is open.
	 * Callbacks registered inside a rolled back level are discarded.
	 *
	 * @since 1.0.0
	 *
	 * @param callable(): void $callback Callback.
	 */
	public function after_commit( callable $callback ): void {
		if ( 0 === $this->depth ) {
			$this->run_callbacks( array( $callback ) );
			return;
		}

		$this->callbacks[ $this->depth ][] = $callback;
	}

	/**
	 * Opens a transaction or savepoint.
	 *
	 * Depth and the callback queue are only updated once the control
	 * statement succeeds, so a failure here leaves the transaction state
	 * exactly as it was (nothing to undo).
	 */
	private function begin(): void {
		$depth = $this->depth + 1;

		if ( 1 === $depth && ! $this->use_savepoints ) {
			$this->query( 'START TRANSACTION' );
		} else {
			$this->query( 'SAVEPOINT ' . $this->savepoint( $depth ) );
		}

		$this->depth               = $depth;
		$this->callbacks[ $depth ] = array();
	}

	/**
	 * Commits the current level.
	 *
	 * If the COMMIT/RELEASE statement fails, the level is treated as failed:
	 * its callbacks are discarded (never run) and depth is still decremented
	 * before the failure is rethrown, so the transaction state stays
	 * consistent with the database.
	 *
	 * @throws Throwable Whatever query() throws for the COMMIT/RELEASE statement (a DatabaseException in practice).
	 */
	private function commit(): void {
		$depth = $this->depth;

		try {
			if ( 1 === $depth && ! $this->use_savepoints ) {
				$this->query( 'COMMIT' );
			} else {
				$this->query( 'RELEASE SAVEPOINT ' . $this->savepoint( $depth ) );
			}
		} catch ( Throwable $e ) {
			unset( $this->callbacks[ $depth ] );
			--$this->depth;
			throw $e;
		}

		$level = $this->callbacks[ $depth ];
		unset( $this->callbacks[ $depth ] );
		--$this->depth;

		if ( $this->depth > 0 ) {
			$this->callbacks[ $this->depth ] = array_merge( $this->callbacks[ $this->depth ], $level );
			return;
		}

		$this->run_callbacks( $level );
	}

	/**
	 * Runs each callback in its own try/catch so one throwing never skips the rest.
	 *
	 * Called only after the outermost commit succeeded, so a callback failure is reported,
	 * not rethrown: the change it reacts to is already committed and cannot be undone here.
	 *
	 * @param array $callbacks Callbacks to run, in order.
	 *
	 * @phpstan-param list<callable(): void> $callbacks
	 */
	private function run_callbacks( array $callbacks ): void {
		foreach ( $callbacks as $callback ) {
			try {
				$callback();
			} catch ( Throwable $e ) {
				wp_trigger_error(
					__METHOD__,
					sprintf(
						'An after-commit callback threw %1$s: %2$s. The transaction was already committed; the change was not undone.',
						get_class( $e ),
						$e->getMessage()
					),
					E_USER_WARNING
				);
			}
		}
	}

	/**
	 * Rolls back the current level.
	 *
	 * Bookkeeping (unsetting the level and decrementing depth) always runs,
	 * even if the rollback statement itself fails, so the transaction never
	 * gets stuck thinking a level is still open.
	 */
	private function rollback(): void {
		$depth = $this->depth;

		try {
			if ( 1 === $depth && ! $this->use_savepoints ) {
				$this->query( 'ROLLBACK' );
			} else {
				$this->query( 'ROLLBACK TO SAVEPOINT ' . $this->savepoint( $depth ) );
			}
		} finally {
			unset( $this->callbacks[ $depth ] );
			--$this->depth;
		}
	}

	/**
	 * Attempts to roll back the current level, swallowing any failure instead of throwing.
	 *
	 * Kept separate from run()'s own try/catch (rather than nesting one there) so that a
	 * rethrow of the original throwable stays a direct, immediately-preceding-catch rethrow
	 * that static analysis tools can follow.
	 *
	 * @return Throwable|null The rollback failure, or null on success.
	 */
	private function try_rollback(): ?Throwable {
		try {
			$this->rollback();
			return null;
		} catch ( Throwable $e ) {
			return $e;
		}
	}

	/**
	 * Savepoint name for a depth.
	 *
	 * @param int $depth Nesting depth.
	 */
	private function savepoint( int $depth ): string {
		return 'stocker_' . $depth;
	}

	/**
	 * Runs a control statement.
	 *
	 * @param string $sql Statement without user input.
	 *
	 * @throws DatabaseException When the statement fails.
	 */
	private function query( string $sql ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed control statements only.
		if ( false === $this->wpdb->query( $sql ) ) {
			throw new DatabaseException( 'Transaction statement failed.' );
		}
	}
}
