<?php
/**
 * Stocker - Failed query detection.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a failed `$wpdb` read into a `DatabaseException` instead of an empty result.
 *
 * `wpdb::get_var()`, `get_row()`, `get_results()` and `get_col()` return null or an empty array
 * both for "no rows" and for a failed query. `wpdb::query()` calls `flush()`, which resets
 * `last_error` to `''`, at the start of every statement (`wp-includes/class-wpdb.php`), so a
 * non-empty `last_error` read right after a read can only be that read's own failure.
 *
 * @since 1.0.0
 */
final class QueryGuard {

	/**
	 * Throws when the statement that just ran on the connection failed.
	 *
	 * The driver error text is appended to the message: repositories keep it for logs and for
	 * `DeadlockDetector`. It is not shopper-safe; shopper-facing callers (`HoldService`,
	 * `CartValidator`) log the exception and show a generic message instead.
	 *
	 * @since 1.0.0
	 *
	 * @param wpdb   $wpdb    Connection the statement ran on.
	 * @param string $message What failed, without trailing punctuation.
	 *
	 * @throws DatabaseException When the last statement failed.
	 */
	public static function check( wpdb $wpdb, string $message ): void {
		if ( '' !== $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; shopper-facing callers log it and show a generic message instead.
			throw new DatabaseException( $message . ': ' . $wpdb->last_error );
		}
	}
}
