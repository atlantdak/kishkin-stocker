<?php
/**
 * Stocker - Checkout hold repository.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Stocker\Domain\Quantity;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Stores stock item quantities held for orders awaiting payment.
 *
 * @since 1.0.0
 */
final class HoldRepository {

	/**
	 * Order statuses whose holds count, mirroring WooCommerce's reserved stock query.
	 */
	private const HELD_STATUSES = array( 'wc-checkout-draft', 'wc-pending' );

	/**
	 * Constructor.
	 *
	 * @param wpdb   $wpdb   Database connection.
	 * @param Schema $schema Schema.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly Schema $schema
	) {
	}

	/**
	 * Replaces the holds of an order. Call inside Transaction::run(), after locking every
	 * requested item (see `HoldService::hold_for_order()`).
	 *
	 * Deletes only the rows that no longer belong (an item this call drops, or sets to a
	 * non-positive quantity) by their exact `(order_id, item_id)` key, then upserts every
	 * positive quantity. Deliberately never runs a blanket `DELETE ... WHERE order_id = ...`:
	 * that range delete takes a gap lock across every item_id for this order, which can
	 * deadlock (MySQL error 1213) against a concurrent order's INSERT into the same gap when
	 * two checkouts reserve overlapping items at once. Deleting and upserting by the specific
	 * keys this call already knows about takes only row/key locks on those keys.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $order_id   Order ID.
	 * @param array<int, Quantity> $quantities Stock item ID => quantity; non-positive quantities are skipped.
	 * @param string               $expires_at GMT datetime `Y-m-d H:i:s`.
	 *
	 * @throws DatabaseException When a query fails.
	 */
	public function replace_for_order( int $order_id, array $quantities, string $expires_at ): void {
		$existing_ids = array_keys( $this->for_order( $order_id ) );
		$keep_ids     = array();

		foreach ( $quantities as $item_id => $quantity ) {
			if ( $quantity->is_positive() ) {
				$keep_ids[] = $item_id;
			}
		}

		$stale_ids = array_values( array_diff( $existing_ids, $keep_ids ) );

		if ( array() !== $stale_ids ) {
			$this->delete_keys( $order_id, $stale_ids );
		}

		foreach ( $quantities as $item_id => $quantity ) {
			if ( $quantity->is_positive() ) {
				$this->upsert( $order_id, $item_id, $quantity, $expires_at );
			}
		}
	}

	/**
	 * Holds of one order.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, Quantity> Stock item ID => held quantity, ascending by item.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function for_order( int $order_id ): array {
		$sql = $this->wpdb->prepare( 'SELECT item_id, quantity FROM %i WHERE order_id = %d ORDER BY item_id ASC', $this->table(), $order_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read holds' );

		$holds = array();

		foreach ( (array) $rows as $row ) {
			$holds[ (int) $row['item_id'] ] = Quantity::from_string( (string) $row['quantity'] );
		}

		return $holds;
	}

	/**
	 * Deletes the holds of an order, by the specific keys read for it (see `replace_for_order()`
	 * for why this never runs a blanket `WHERE order_id = ...` range delete).
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id Order ID.
	 * @return list<int> Stock item IDs that had holds, ascending.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function release( int $order_id ): array {
		$item_ids = array_keys( $this->for_order( $order_id ) );

		if ( array() !== $item_ids ) {
			$this->delete_keys( $order_id, $item_ids );
		}

		return $item_ids;
	}

	/**
	 * Active held totals per item.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids         Stock item IDs.
	 * @param int   $exclude_order_id Order whose holds are ignored.
	 * @param bool  $current          Read the latest committed rows with a shared lock (`LOCK IN SHARE MODE`) instead of
	 *                                the transaction's snapshot; only inside a transaction that must see holds committed
	 *                                after it began. The locks are held until it ends.
	 * @return array<int, Quantity> Only items with active holds.
	 *
	 * @phpstan-param list<int> $item_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function active_totals( array $item_ids, int $exclude_order_id = 0, bool $current = false ): array {
		$item_ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );

		if ( array() === $item_ids ) {
			return array();
		}

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$orders_table  = $this->wpdb->prefix . 'wc_orders';
			$id_column     = 'id';
			$status_column = 'status';
		} else {
			$orders_table  = $this->wpdb->posts;
			$id_column     = 'ID';
			$status_column = 'post_status';
		}

		$item_placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
		$sql               = "SELECT h.item_id, SUM( h.quantity ) AS total FROM %i h INNER JOIN %i o ON h.order_id = o.%i WHERE h.item_id IN ({$item_placeholders}) AND h.order_id <> %d AND h.expires_at > %s AND o.%i IN (%s, %s) GROUP BY h.item_id" . ( $current ? ' LOCK IN SHARE MODE' : '' );

		$prepared = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are generated above and their count varies with $item_ids.
			$sql,
			$this->table(),
			$orders_table,
			$id_column,
			...array_merge(
				$item_ids,
				array( $exclude_order_id, current_time( 'mysql', true ), $status_column ),
				self::HELD_STATUSES
			)
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $prepared, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read active holds' );

		$totals = array();

		foreach ( (array) $rows as $row ) {
			$totals[ (int) $row['item_id'] ] = Quantity::from_string( (string) $row['total'] );
		}

		return $totals;
	}

	/**
	 * Deletes expired holds.
	 *
	 * @since 1.0.0
	 *
	 * @return int Rows deleted.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function delete_expired(): int {
		$sql = $this->wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %s', $this->table(), current_time( 'mysql', true ) );

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not delete expired holds.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $sql );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not delete expired holds.' );
		}

		return (int) $result;
	}

	/**
	 * Deletes specific `(order_id, item_id)` rows. Never a blanket `WHERE order_id = ...` range
	 * delete; see `replace_for_order()`'s docblock for why.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $item_ids Stock item IDs to delete, non-empty.
	 *
	 * @phpstan-param non-empty-list<int> $item_ids
	 *
	 * @throws DatabaseException When the query fails.
	 */
	private function delete_keys( int $order_id, array $item_ids ): void {
		$placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
		$sql          = "DELETE FROM %i WHERE order_id = %d AND item_id IN ({$placeholders})";

		$prepared = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are generated above and their count varies with $item_ids.
			$sql,
			$this->table(),
			$order_id,
			...$item_ids
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $prepared ) {
			throw new DatabaseException( 'Could not delete holds.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $prepared );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; shopper-facing callers (HoldService) log it and show a generic message instead.
			throw new DatabaseException( 'Could not delete holds: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Inserts or refreshes one hold row, keyed by the table's `(order_id, item_id)` primary key.
	 *
	 * @param int      $order_id   Order ID.
	 * @param int      $item_id    Stock item ID.
	 * @param Quantity $quantity   Held quantity; must be positive.
	 * @param string   $expires_at GMT datetime `Y-m-d H:i:s`.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	private function upsert( int $order_id, int $item_id, Quantity $quantity, string $expires_at ): void {
		$sql = $this->wpdb->prepare(
			'INSERT INTO %i (order_id, item_id, quantity, expires_at) VALUES (%d, %d, %s, %s)
				ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), expires_at = VALUES(expires_at)',
			$this->table(),
			$order_id,
			$item_id,
			$quantity->to_db_string(),
			$expires_at
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not save hold.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $sql );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; shopper-facing callers (HoldService) log it and show a generic message instead.
			throw new DatabaseException( 'Could not save hold: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Holds table name.
	 */
	private function table(): string {
		return $this->schema->table( Schema::HOLDS );
	}
}
