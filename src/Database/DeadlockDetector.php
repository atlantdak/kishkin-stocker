<?php
/**
 * Stocker - Deadlock detection.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Recognizes a retryable MySQL/MariaDB InnoDB conflict from a driver error message: a deadlock
 * (error 1213) or, on MariaDB 11.6+ with `innodb_snapshot_isolation`, a locking read of a row
 * changed since the snapshot (error 1020, "Record has changed since last read").
 *
 * Detection is a plain substring match against the English driver message. `$wpdb->dbh` (the
 * underlying mysqli connection, whose `errno` would carry the numeric code) is readable via
 * `wpdb::__get()` (`wp-includes/class-wpdb.php`), but by the time a `DatabaseException` reaches
 * the retry loop, later statements — the rollback `Transaction::run()` issues after the callback
 * throws — have already replaced the driver's last error with their own (or none, on success), so
 * matching the message captured at the point of failure (see `StockItemRepository::lock_stock()`)
 * is used instead. Known, deliberately parked limitations of this approach:
 * - A localized MySQL/MariaDB server (a non-English `lc_messages`) will not be recognized.
 * - A deadlock reported by the final COMMIT of a transaction (rather than by one of its
 *   statements) is not detected either: `Transaction::query()`'s generic control-statement
 *   failure message never embeds the driver text, only `'Transaction statement failed.'`.
 *
 * Deliberately does NOT match a lock wait timeout (error 1205, "Lock wait timeout exceeded; try
 * restarting transaction"): unlike a deadlock, which InnoDB detects and reports near-instantly,
 * a lock wait timeout only surfaces after the full `innodb_lock_wait_timeout` (50 seconds by
 * default) has elapsed — three retry attempts could add up to 150 seconds to a single checkout
 * request, which is unacceptable.
 *
 * @since 1.0.0
 */
final class DeadlockDetector {

	/**
	 * The distinctive, short prefix of MySQL/MariaDB's English error 1213 message ("Deadlock
	 * found when trying to get lock; try restarting transaction"). Kept short (not the full
	 * message) so it also works as a synthetic MySQL identifier name in tests (MySQL identifiers
	 * are limited to 64 characters; the full message exceeds that).
	 */
	private const SIGNATURE = 'Deadlock found';

	/**
	 * The distinctive prefix of MariaDB's English error 1020 message ("Record has changed since
	 * last read in table 'x'"), raised under `innodb_snapshot_isolation` (default since 11.6) when
	 * a locking read meets a row committed after the transaction's snapshot. Restarting the
	 * transaction takes a fresh snapshot, exactly as for a deadlock.
	 */
	private const SNAPSHOT_SIGNATURE = 'Record has changed since last read';

	/**
	 * Whether a driver error message reports an InnoDB deadlock (1213) or a snapshot-isolation
	 * conflict (1020) — not a lock wait timeout (1205), a syntax error, or any other failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Driver error text (e.g. `$wpdb->last_error`, captured by the
	 *                        repository at the point of failure — see the class docblock for why
	 *                        it cannot be read later from a caught exception's handler).
	 */
	public static function reported_in( string $message ): bool {
		return false !== strpos( $message, self::SIGNATURE ) || false !== strpos( $message, self::SNAPSHOT_SIGNATURE );
	}
}
