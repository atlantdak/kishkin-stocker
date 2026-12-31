<?php
/**
 * Stocker - Order line consumption repository.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Stocker\Domain\Quantity;
use Stocker\Domain\RequirementSet;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Per order line snapshot of requirements and the quantity actually consumed.
 *
 * @since 1.0.0
 */
final class OrderLineRepository {

	public const KIND_MATERIAL = 'material';

	public const KIND_READY = 'ready';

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
	 * Locks and returns the rows of an order line. Call inside Transaction::run().
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_item_id Order item ID.
	 * @return array<int, array{kind: string, per_unit: Quantity, consumed: Quantity, units: Quantity, restocked: Quantity}> Keyed by stock item ID, ascending.
	 *
	 * @throws DatabaseException When the query fails, for example on a lock wait timeout.
	 */
	public function lock( int $order_item_id ): array {
		$sql = $this->wpdb->prepare( 'SELECT item_id, kind, per_unit, consumed, units, restocked FROM %i WHERE order_item_id = %d ORDER BY item_id ASC FOR UPDATE', $this->table(), $order_item_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not lock order line' );

		$lines = array();

		foreach ( (array) $rows as $row ) {
			$lines[ (int) $row['item_id'] ] = array(
				'kind'      => self::KIND_READY === (string) $row['kind'] ? self::KIND_READY : self::KIND_MATERIAL,
				'per_unit'  => Quantity::from_string( (string) $row['per_unit'] ),
				'consumed'  => Quantity::from_string( (string) $row['consumed'] ),
				'units'     => Quantity::from_string( (string) $row['units'] ),
				'restocked' => Quantity::from_string( (string) $row['restocked'] ),
			);
		}

		return $lines;
	}

	/**
	 * Records the per-unit requirements of an order line once (and its ready row, when it takes ready units);
	 * existing rows are kept.
	 *
	 * @since 1.0.0
	 *
	 * @param int            $order_item_id Order item ID.
	 * @param int            $order_id      Order ID.
	 * @param RequirementSet $set           Requirements per unit at the time of first reduction.
	 * @param int|null       $ready_item_id Ready units item, when the product counted ready units.
	 * @param Quantity|null  $restocked     `_restock_refunded_items` at snapshot time; earlier refunds never count.
	 *
	 * @throws DatabaseException When a query fails.
	 */
	public function snapshot( int $order_item_id, int $order_id, RequirementSet $set, ?int $ready_item_id = null, ?Quantity $restocked = null ): void {
		$restocked = $restocked ?? Quantity::zero();

		foreach ( $set->all() as $item_id => $requirement ) {
			$this->insert_row( $order_item_id, $item_id, $order_id, self::KIND_MATERIAL, $requirement->quantity, $restocked );
		}

		if ( null !== $ready_item_id ) {
			$this->insert_row( $order_item_id, $ready_item_id, $order_id, self::KIND_READY, Quantity::from_int( 1 ), $restocked );
		}
	}

	/**
	 * Inserts one snapshot row unless it exists.
	 *
	 * @param int      $order_item_id Order item ID.
	 * @param int      $item_id       Stock item ID.
	 * @param int      $order_id      Order ID.
	 * @param string   $kind          Row kind.
	 * @param Quantity $per_unit      Per product unit.
	 * @param Quantity $restocked     Refund counter baseline.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	private function insert_row( int $order_item_id, int $item_id, int $order_id, string $kind, Quantity $per_unit, Quantity $restocked ): void {
		$sql = $this->wpdb->prepare(
			'INSERT IGNORE INTO %i (order_item_id, item_id, order_id, kind, per_unit, consumed, units, restocked) VALUES (%d, %d, %d, %s, %s, %s, %s, %s)',
			$this->table(),
			$order_item_id,
			$item_id,
			$order_id,
			$kind,
			$per_unit->to_db_string(),
			Quantity::zero()->to_db_string(),
			Quantity::zero()->to_db_string(),
			$restocked->to_db_string()
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not snapshot order line.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		if ( false === $this->wpdb->query( $sql ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; order flow listeners log it and never show it to shoppers.
			throw new DatabaseException( 'Could not snapshot order line: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Kind of a snapshotted line without locking: `ready` when it has a ready row, `material` when it has only
	 * material rows, null when it has no snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_item_id Order item ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function line_kind( int $order_item_id ): ?string {
		$sql = $this->wpdb->prepare( "SELECT MAX( kind = 'ready' ) FROM %i WHERE order_item_id = %d", $this->table(), $order_item_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$value = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read order line' );

		if ( null === $value ) {
			return null;
		}

		return '1' === (string) $value ? self::KIND_READY : self::KIND_MATERIAL;
	}

	/**
	 * Stores what one row of an order line accounts for. Call inside Transaction::run(), after lock().
	 *
	 * @since 1.0.0
	 *
	 * @param int      $order_item_id Order item ID.
	 * @param int      $item_id       Stock item ID.
	 * @param Quantity $consumed      Net quantity taken from the item (audit).
	 * @param Quantity $units         Product units this row accounts for (made units, or units taken from ready).
	 * @param Quantity $restocked     `_restock_refunded_items` last reconciled.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function update_row( int $order_item_id, int $item_id, Quantity $consumed, Quantity $units, Quantity $restocked ): void {
		$sql = $this->wpdb->prepare(
			'UPDATE %i SET consumed = %s, units = %s, restocked = %s WHERE order_item_id = %d AND item_id = %d',
			$this->table(),
			$consumed->to_db_string(),
			$units->to_db_string(),
			$restocked->to_db_string(),
			$order_item_id,
			$item_id
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not update order line.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		if ( false === $this->wpdb->query( $sql ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; order flow listeners log it and never show it to shoppers.
			throw new DatabaseException( 'Could not update order line: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Deletes every row of an order line. Call inside Transaction::run(), after lock().
	 *
	 * @since 1.0.6
	 *
	 * @param int $order_item_id Order item ID.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function delete_line( int $order_item_id ): void {
		if ( false === $this->wpdb->delete( $this->table(), array( 'order_item_id' => $order_item_id ), array( '%d' ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; never shown to shoppers.
			throw new DatabaseException( 'Could not delete order line: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Consumption of all lines of an order.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array<int, Quantity>> Order item ID => stock item ID => consumed.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function consumed_for_order( int $order_id ): array {
		$sql = $this->wpdb->prepare( 'SELECT order_item_id, item_id, consumed FROM %i WHERE order_id = %d ORDER BY order_item_id ASC, item_id ASC', $this->table(), $order_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read order line consumption' );

		$result = array();

		foreach ( (array) $rows as $row ) {
			$result[ (int) $row['order_item_id'] ][ (int) $row['item_id'] ] = Quantity::from_string( (string) $row['consumed'] );
		}

		return $result;
	}

	/**
	 * Order lines table name.
	 */
	private function table(): string {
		return $this->schema->table( Schema::ORDER_LINES );
	}
}
