<?php
/**
 * Stocker - Stock item repository.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Stocker\Domain\NotFoundException;
use Stocker\Domain\Page;
use Stocker\Domain\Quantity;
use Stocker\Domain\StockItem;
use Stocker\Domain\StockItemData;
use Stocker\Domain\StockItemQuery;
use Stocker\Domain\StockItemStatus;
use Stocker\Domain\StockState;
use Stocker\Domain\ValidationException;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes stock items. Stock values change only through increment_stock().
 *
 * @since 1.0.0
 */
final class StockItemRepository {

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
	 * Finds one item.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Item ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function find( int $id ): ?StockItem {
		$sql = $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock item' );

		return is_array( $row ) ? $this->map( $row ) : null;
	}

	/**
	 * Finds several items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $ids Item IDs.
	 * @return array<int, StockItem> Keyed by ID, ascending.
	 *
	 * @phpstan-param list<int> $ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function find_many( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$placeholders}) ORDER BY id ASC", $this->table(), ...$ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock items' );

		$items = array();

		foreach ( (array) $rows as $row ) {
			$item               = $this->map( $row );
			$items[ $item->id ] = $item;
		}

		return $items;
	}

	/**
	 * Finds items by SKU. Matching follows the table's case-insensitive collation, like the UNIQUE `sku` key.
	 *
	 * @since 1.0.0
	 *
	 * @param array $skus SKUs.
	 * @return array<string, StockItem> Keyed by `mb_strtolower()` of the stored SKU.
	 *
	 * @phpstan-param list<string> $skus
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function find_by_skus( array $skus ): array {
		$skus  = array_values( array_unique( array_filter( $skus, static fn ( string $sku ): bool => '' !== $sku ) ) );
		$items = array();

		foreach ( array_chunk( $skus, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $chunk.
			$sql = $this->wpdb->prepare( "SELECT * FROM %i WHERE sku IN ({$placeholders})", $this->table(), ...$chunk );

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
			$rows = $this->wpdb->get_results( $sql, ARRAY_A );
			QueryGuard::check( $this->wpdb, 'Could not read stock items by SKU' );

			foreach ( (array) $rows as $row ) {
				$item = $this->map( $row );

				if ( null !== $item->sku ) {
					$items[ mb_strtolower( $item->sku ) ] = $item;
				}
			}
		}

		return $items;
	}

	/**
	 * Lists stock items.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItemQuery $query Query.
	 * @return Page<StockItem>
	 *
	 * @throws DatabaseException When a read fails.
	 */
	public function query( StockItemQuery $query ): Page {
		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $query->search ) {
			$like     = '%' . $this->wpdb->esc_like( $query->search ) . '%';
			$where[]  = '(name LIKE %s OR sku LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}

		if ( null !== $query->status ) {
			$where[]  = 'status = %s';
			$params[] = $query->status->value;
		}

		if ( null !== $query->stock_state ) {
			$where[] = match ( $query->stock_state ) {
				StockState::Out => 'stock <= 0',
				StockState::Low => '(stock > 0 AND low_stock IS NOT NULL AND stock <= low_stock)',
				StockState::In  => '(stock > 0 AND (low_stock IS NULL OR stock > low_stock))',
			};
		}

		if ( 'material' === $query->type ) {
			$where[] = 'product_id IS NULL';
		} elseif ( 'ready' === $query->type ) {
			$where[] = 'product_id IS NOT NULL';
		}

		$where_sql = implode( ' AND ', $where );
		$direction = 'desc' === $query->order ? 'DESC' : 'ASC';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WHERE fragments and direction are built from constants above; values use placeholders; $this->wpdb->prepare() is invisible to the NotPrepared sniff (see docs/learnings/2026-09-14-m1-schema-and-transactions.md); param count varies with the active filters.
		$total = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", $this->table(), ...$params )
		);
		QueryGuard::check( $this->wpdb, 'Could not count stock items' );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE {$where_sql} ORDER BY %i {$direction}, id ASC LIMIT %d OFFSET %d",
				$this->table(),
				...array_merge( $params, array( $query->orderby, $query->per_page, $query->offset() ) )
			),
			ARRAY_A
		);
		QueryGuard::check( $this->wpdb, 'Could not read stock items' );
		// phpcs:enable

		$items = array();

		foreach ( (array) $rows as $row ) {
			$items[] = $this->map( $row );
		}

		return new Page( $items, $total, $query->page, $query->per_page );
	}

	/**
	 * Item counts by status and stock state (states count active items only).
	 *
	 * @since 1.0.0
	 *
	 * @return array{total: int, active: int, archived: int, in: int, low: int, out: int, materials: int}
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function counts(): array {
		$sql = $this->wpdb->prepare(
			"SELECT COUNT(*) AS total,
				COALESCE( SUM( status = 'active' ), 0 ) AS active,
				COALESCE( SUM( status = 'archived' ), 0 ) AS archived,
				COALESCE( SUM( status = 'active' AND stock <= 0 ), 0 ) AS out_count,
				COALESCE( SUM( status = 'active' AND stock > 0 AND low_stock IS NOT NULL AND stock <= low_stock ), 0 ) AS low_count,
				COALESCE( SUM( status = 'active' AND product_id IS NULL ), 0 ) AS materials
			FROM %i",
			$this->table()
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock item counts' );

		$row    = is_array( $row ) ? $row : array();
		$active = (int) ( $row['active'] ?? 0 );
		$low    = (int) ( $row['low_count'] ?? 0 );
		$out    = (int) ( $row['out_count'] ?? 0 );

		return array(
			'total'     => (int) ( $row['total'] ?? 0 ),
			'active'    => $active,
			'archived'  => (int) ( $row['archived'] ?? 0 ),
			'in'        => $active - $low - $out,
			'low'       => $low,
			'out'       => $out,
			'materials' => (int) ( $row['materials'] ?? 0 ),
		);
	}

	/**
	 * Inserts an item with zero stock.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItemData $data Fields.
	 *
	 * @throws ValidationException When the SKU is taken.
	 * @throws DatabaseException   When the insert fails.
	 */
	public function insert( StockItemData $data ): StockItem {
		if ( $this->sku_taken( $data->sku, 0 ) ) {
			throw new ValidationException( array( 'sku' => 'duplicate' ) );
		}

		$now    = current_time( 'mysql', true );
		$result = $this->wpdb->insert(
			$this->table(),
			array_merge(
				$this->fields( $data ),
				array(
					'stock'      => Quantity::zero()->to_db_string(),
					'created_at' => $now,
					'updated_at' => $now,
				)
			)
		);

		if ( false === $result ) {
			throw new DatabaseException( 'Could not insert stock item.' );
		}

		return $this->find_or_fail( (int) $this->wpdb->insert_id );
	}

	/**
	 * Updates editable fields.
	 *
	 * @since 1.0.0
	 *
	 * @param int           $id   Item ID.
	 * @param StockItemData $data Fields.
	 *
	 * @throws NotFoundException   When the item does not exist.
	 * @throws ValidationException When the SKU belongs to another item.
	 * @throws DatabaseException   When the update fails.
	 */
	public function update( int $id, StockItemData $data ): StockItem {
		if ( null === $this->find( $id ) ) {
			throw new NotFoundException( 'Stock item not found.' );
		}

		if ( $this->sku_taken( $data->sku, $id ) ) {
			throw new ValidationException( array( 'sku' => 'duplicate' ) );
		}

		$result = $this->wpdb->update(
			$this->table(),
			array_merge( $this->fields( $data ), array( 'updated_at' => current_time( 'mysql', true ) ) ),
			array( 'id' => $id )
		);

		if ( false === $result ) {
			throw new DatabaseException( 'Could not update stock item.' );
		}

		return $this->find_or_fail( $id );
	}

	/**
	 * Reads a whole item with a row lock. Must run inside Transaction::run().
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Item ID.
	 * @return StockItem|null Null only when the item does not exist; a failed locking read throws instead.
	 *
	 * @throws DatabaseException When the locking read fails (e.g. a deadlock or lock wait timeout).
	 */
	public function lock_item( int $id ): ?StockItem {
		$sql = $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $this->table(), $id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not lock stock item' );

		return is_array( $row ) ? $this->map( $row ) : null;
	}

	/**
	 * Locks several item rows, always in ascending ID order, so transactions locking overlapping sets never wait on
	 * each other in a cycle. IDs without a row are skipped. Must run inside Transaction::run().
	 *
	 * @since 1.0.0
	 *
	 * @param array $ids Item IDs.
	 *
	 * @phpstan-param list<int> $ids
	 *
	 * @throws DatabaseException When the locking read fails (e.g. a deadlock or lock wait timeout).
	 */
	public function lock_many( array $ids ): void {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

		if ( array() === $ids ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT id FROM %i WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE", $this->table(), ...$ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not lock stock items' );
	}

	/**
	 * Reads stock with a row lock. Must run inside Transaction::run().
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Item ID.
	 * @return Quantity|null Null only when the item does not exist; a failed locking read throws instead.
	 *
	 * @throws DatabaseException When the locking read fails (e.g. a deadlock or lock wait timeout).
	 */
	public function lock_stock( int $id ): ?Quantity {
		$sql = $this->wpdb->prepare( 'SELECT stock FROM %i WHERE id = %d FOR UPDATE', $this->table(), $id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$stock = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not lock stock item' );

		return null === $stock ? null : Quantity::from_string( (string) $stock );
	}

	/**
	 * Ledger row that holds an item's opening stock, written by `StockService::create_item()` in the same transaction as
	 * the item; null when the item was created without opening stock or by other means.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Item ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function opening_movement_id( int $id ): ?int {
		$sql = $this->wpdb->prepare( 'SELECT opening_movement_id FROM %i WHERE id = %d', $this->table(), $id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$movement_id = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read the opening movement' );

		return null === $movement_id ? null : (int) $movement_id;
	}

	/**
	 * Marks the ledger row that holds an item's opening stock. Only `StockService::create_item()` calls this, in the
	 * transaction that inserted the item and the movement.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id          Item ID.
	 * @param int $movement_id Movement ID.
	 *
	 * @throws DatabaseException When the write fails.
	 */
	public function set_opening_movement( int $id, int $movement_id ): void {
		$result = $this->wpdb->update( $this->table(), array( 'opening_movement_id' => $movement_id ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not record the opening movement.' );
		}
	}

	/**
	 * Deletes an item row. Only `StockService::discard_if_untouched()` calls this, in the transaction that also removes
	 * the item's opening movement.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Item ID.
	 *
	 * @throws DatabaseException When the delete fails.
	 */
	public function delete( int $id ): void {
		$result = $this->wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not delete the stock item.' );
		}
	}

	/**
	 * Atomically adds a signed delta to stock and returns the new stock.
	 *
	 * Must run inside Transaction::run(). Only StockService may call this in runtime code:
	 * it is the row lock taken by the UPDATE, held until the enclosing transaction commits,
	 * that makes the returned stock this transaction's own committed value rather than a
	 * value a concurrent, uncommitted change could still overwrite. Called outside a
	 * transaction, the UPDATE and the read-back SELECT are two separate, unlocked statements,
	 * so the returned stock can already reflect a change made by someone else in between.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $id    Item ID.
	 * @param Quantity $delta Signed change.
	 *
	 * @throws NotFoundException When the item does not exist.
	 * @throws DatabaseException When the update fails.
	 */
	public function increment_stock( int $id, Quantity $delta ): Quantity {
		$update_sql = $this->wpdb->prepare(
			'UPDATE %i SET stock = stock + %s, updated_at = %s WHERE id = %d',
			$this->table(),
			$delta->to_db_string(),
			current_time( 'mysql', true ),
			$id
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $update_sql ) {
			throw new DatabaseException( 'Could not update stock.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $update_sql );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not update stock.' );
		}

		$select_sql = $this->wpdb->prepare( 'SELECT stock FROM %i WHERE id = %d', $this->table(), $id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$stock = $this->wpdb->get_var( $select_sql );
		QueryGuard::check( $this->wpdb, 'Could not read stock' );

		if ( null === $stock ) {
			throw new NotFoundException( 'Stock item not found.' );
		}

		return Quantity::from_string( (string) $stock );
	}

	/**
	 * Whether another item already uses a SKU.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sku       SKU.
	 * @param int    $except_id Item to ignore.
	 */
	public function sku_exists( string $sku, int $except_id = 0 ): bool {
		return $this->sku_taken( $sku, $except_id );
	}

	/**
	 * Finds an item or throws.
	 *
	 * @param int $id Item ID.
	 *
	 * @throws NotFoundException When the item does not exist.
	 */
	private function find_or_fail( int $id ): StockItem {
		$item = $this->find( $id );

		if ( null === $item ) {
			throw new NotFoundException( 'Stock item not found.' );
		}

		return $item;
	}

	/**
	 * Whether another item already owns the SKU.
	 *
	 * @param string|null $sku        SKU.
	 * @param int         $exclude_id Item allowed to own the SKU.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function sku_taken( ?string $sku, int $exclude_id ): bool {
		if ( null === $sku ) {
			return false;
		}

		$sql = $this->wpdb->prepare( 'SELECT id FROM %i WHERE sku = %s AND id <> %d LIMIT 1', $this->table(), $sku, $exclude_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$owner = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not check stock item SKU' );

		return null !== $owner;
	}

	/**
	 * Column values for editable fields.
	 *
	 * @param StockItemData $data Fields.
	 * @return array<string, string|null>
	 */
	private function fields( StockItemData $data ): array {
		return array(
			'name'      => $data->name,
			'sku'       => $data->sku,
			'unit'      => $data->unit,
			'low_stock' => $data->low_stock?->to_db_string(),
			'status'    => $data->status->value,
			'notes'     => $data->notes,
		);
	}

	/**
	 * Maps a row to an entity.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function map( array $row ): StockItem {
		return new StockItem(
			(int) $row['id'],
			(string) $row['name'],
			null === $row['sku'] ? null : (string) $row['sku'],
			(string) $row['unit'],
			Quantity::from_string( (string) $row['stock'] ),
			null === $row['low_stock'] ? null : Quantity::from_string( (string) $row['low_stock'] ),
			StockItemStatus::tryFrom( (string) $row['status'] ) ?? StockItemStatus::Active,
			(string) $row['notes'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
			null === $row['product_id'] ? null : (int) $row['product_id']
		);
	}

	/**
	 * Inserts the ready units item of a product or variation (unit `pcs`, active, no SKU, zero stock).
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id Product or variation ID.
	 * @param string $name       Product name.
	 *
	 * @throws DatabaseException When the insert fails, including when the product already has one (UNIQUE key).
	 */
	public function insert_ready_item( int $product_id, string $name ): StockItem {
		$data   = StockItemData::create( self::ready_name( $product_id, $name ), null, 'pcs', null, StockItemStatus::Active, '' );
		$now    = current_time( 'mysql', true );
		$result = $this->wpdb->insert(
			$this->table(),
			array_merge(
				$this->fields( $data ),
				array(
					'stock'      => Quantity::zero()->to_db_string(),
					'product_id' => $product_id,
					'created_at' => $now,
					'updated_at' => $now,
				)
			)
		);

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs; callers never show it to shoppers.
			throw new DatabaseException( 'Could not insert ready units item: ' . $this->wpdb->last_error );
		}

		return $this->find_or_fail( (int) $this->wpdb->insert_id );
	}

	/**
	 * Name stored for a ready units item: the trimmed product name, at most 200 characters.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id Product or variation ID (fallback name).
	 * @param string $name       Product name.
	 */
	public static function ready_name( int $product_id, string $name ): string {
		$name = trim( $name );

		return mb_substr( '' === $name ? sprintf( 'Product #%d', $product_id ) : $name, 0, StockItemData::MAX_NAME );
	}

	/**
	 * Ready units item of one product or variation, whatever its status.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function find_by_product( int $product_id ): ?StockItem {
		return $this->find_by_products( array( $product_id ) )[ $product_id ] ?? null;
	}

	/**
	 * Ready units items of several products.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 * @return array<int, StockItem> Keyed by product ID.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function find_by_products( array $product_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT * FROM %i WHERE product_id IN ({$placeholders})", $this->table(), ...$ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read ready units items' );

		$items = array();

		foreach ( (array) $rows as $row ) {
			$item = $this->map( $row );

			if ( null !== $item->product_id ) {
				$items[ $item->product_id ] = $item;
			}
		}

		return $items;
	}

	/**
	 * Products whose ready units items are among the given items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 * @return array Product IDs, ascending.
	 *
	 * @phpstan-param list<int> $item_ids
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function product_ids_for_ready_items( array $item_ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT product_id FROM %i WHERE id IN ({$placeholders}) AND product_id IS NOT NULL ORDER BY product_id ASC", $this->table(), ...$ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$product_ids = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read products of ready units items' );

		return array_map( 'intval', (array) $product_ids );
	}

	/**
	 * Renames, reactivates or archives a ready units item. Never changes stock.
	 *
	 * @since 1.0.0
	 *
	 * @param StockItem       $item   Ready units item.
	 * @param string          $name   Product name.
	 * @param StockItemStatus $status New status.
	 *
	 * @throws NotFoundException When the item is gone or is not a ready units item.
	 * @throws DatabaseException When the update fails.
	 */
	public function update_linked( StockItem $item, string $name, StockItemStatus $status ): StockItem {
		if ( null === $item->product_id ) {
			throw new NotFoundException( 'Not a ready units item.' );
		}

		$sql = $this->wpdb->prepare(
			'UPDATE %i SET name = %s, status = %s, updated_at = %s WHERE id = %d AND product_id IS NOT NULL',
			$this->table(),
			self::ready_name( $item->product_id, $name ),
			$status->value,
			current_time( 'mysql', true ),
			$item->id
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not update ready units item.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		if ( false === $this->wpdb->query( $sql ) ) {
			throw new DatabaseException( 'Could not update ready units item.' );
		}

		return $this->find_or_fail( $item->id );
	}

	/**
	 * Items table name.
	 */
	private function table(): string {
		return $this->schema->table( Schema::ITEMS );
	}
}
