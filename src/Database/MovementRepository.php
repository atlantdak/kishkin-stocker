<?php
/**
 * Stocker - Movement repository.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use DateTimeImmutable;
use DateTimeZone;
use Stocker\Domain\Movement;
use Stocker\Domain\MovementContext;
use Stocker\Domain\MovementQuery;
use Stocker\Domain\MovementReason;
use Stocker\Domain\Page;
use Stocker\Domain\Quantity;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only ledger of stock movements.
 *
 * @since 1.0.0
 */
final class MovementRepository {

	public const MAX_NOTE = 255;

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
	 * Appends a movement.
	 *
	 * @since 1.0.0
	 *
	 * @param int             $item_id     Stock item ID.
	 * @param Quantity        $delta       Signed change.
	 * @param Quantity        $stock_after Stock after the change.
	 * @param MovementContext $context     Context.
	 *
	 * @throws DatabaseException When the insert fails.
	 */
	public function insert( int $item_id, Quantity $delta, Quantity $stock_after, MovementContext $context ): Movement {
		$result = $this->wpdb->insert(
			$this->table(),
			array(
				'item_id'       => $item_id,
				'delta'         => $delta->to_db_string(),
				'stock_after'   => $stock_after->to_db_string(),
				'reason'        => $context->reason->value,
				'order_id'      => $context->order_id,
				'order_item_id' => $context->order_item_id,
				'user_id'       => $context->user_id,
				'note'          => mb_substr( $context->note, 0, self::MAX_NOTE ),
				'created_at'    => current_time( 'mysql', true ),
				'batch_id'      => $context->batch_id,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( false === $result ) {
			throw new DatabaseException( 'Could not record stock movement.' );
		}

		$sql = $this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), (int) $this->wpdb->insert_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );

		if ( ! is_array( $row ) ) {
			throw new DatabaseException( 'Recorded stock movement could not be read back.' );
		}

		return $this->map( $row );
	}

	/**
	 * Lists movements, newest first.
	 *
	 * @since 1.0.0
	 *
	 * @param MovementQuery $query Query.
	 * @return Page<Movement>
	 *
	 * @throws DatabaseException When a read fails.
	 */
	public function query( MovementQuery $query ): Page {
		$where  = array( '1=1' );
		$params = array();

		$id_filters = array(
			'm.item_id'  => $query->item_id,
			'm.order_id' => $query->order_id,
			'm.user_id'  => $query->user_id,
		);

		foreach ( $id_filters as $column => $value ) {
			if ( null !== $value ) {
				$where[]  = "{$column} = %d";
				$params[] = $value;
			}
		}

		if ( null !== $query->batch_id ) {
			$where[]  = 'm.batch_id = %s';
			$params[] = $query->batch_id;
		}

		if ( null !== $query->reason ) {
			$where[]  = 'm.reason = %s';
			$params[] = $query->reason->value;
		}

		if ( null !== $query->before_id ) {
			$where[]  = 'm.id < %d';
			$params[] = $query->before_id;
		}

		if ( null !== $query->date_from ) {
			$where[]  = 'm.created_at >= %s';
			$params[] = $query->date_from;
		}

		if ( null !== $query->date_to ) {
			$where[]  = 'm.created_at <= %s';
			$params[] = $query->date_to;
		}

		if ( null !== $query->product_id ) {
			$where[] = $this->product_condition();
			$params  = array_merge( $params, $this->product_params( $query->product_id ) );
		}

		$where_sql = implode( ' AND ', $where );
		// Keyset paging (CSV export) walks IDs from its first page on; lists sort by the full movement timestamp.
		$order_sql = $query->id_order ? 'm.id DESC' : 'm.created_at DESC, m.id DESC';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WHERE fragments use fixed column names; values use placeholders; $this->wpdb->prepare() is invisible to the NotPrepared sniff (see docs/learnings/2026-09-14-m1-schema-and-transactions.md); param count varies with the active filters.
		$total = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM %i m WHERE {$where_sql}", $this->table(), ...$params )
		);
		QueryGuard::check( $this->wpdb, 'Could not count stock movements' );

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i m WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
				$this->table(),
				...array_merge( $params, array( $query->per_page, $query->offset() ) )
			),
			ARRAY_A
		);
		QueryGuard::check( $this->wpdb, 'Could not read stock movements' );
		// phpcs:enable

		return new Page( $this->map_all( $rows ), $total, $query->page, $query->per_page );
	}

	/**
	 * SQL condition for the product filter: movements of order items for the product (or any of its variations) and
	 * production batches of the product's ready-units items. A production batch writes its movements in one
	 * transaction with one timestamp, user and note, so siblings of the ready-units movement are matched on those.
	 *
	 * @since 1.1.0
	 *
	 * @phpstan-return literal-string
	 */
	private function product_condition(): string {
		return '( m.order_item_id IN ( SELECT oim.order_item_id FROM %i oim WHERE oim.meta_key IN ( \'_product_id\', \'_variation_id\' ) AND oim.meta_value = %s )'
			. ' OR ( m.reason = %s AND EXISTS ( SELECT 1 FROM %i p INNER JOIN %i i ON i.id = p.item_id'
			. ' WHERE p.reason = %s AND p.created_at = m.created_at AND p.note = m.note AND p.user_id <=> m.user_id'
			. ' AND ( i.product_id = %d OR i.product_id IN ( SELECT v.ID FROM %i v WHERE v.post_parent = %d AND v.post_type = \'product_variation\' ) ) ) ) )';
	}

	/**
	 * Placeholder values for {@see product_condition()}.
	 *
	 * @since 1.1.0
	 *
	 * @param int $product_id Product or variation ID.
	 * @return list<int|string>
	 */
	private function product_params( int $product_id ): array {
		return array(
			$this->wpdb->prefix . 'woocommerce_order_itemmeta',
			(string) $product_id,
			MovementReason::Production->value,
			$this->table(),
			$this->schema->table( Schema::ITEMS ),
			MovementReason::Production->value,
			$product_id,
			$this->wpdb->posts,
			$product_id,
		);
	}

	/**
	 * Movements of one item, newest first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $item_id Stock item ID.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return list<Movement>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function for_item( int $item_id, int $limit = 50, int $offset = 0 ): array {
		$sql = $this->wpdb->prepare(
			'SELECT * FROM %i WHERE item_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
			$this->table(),
			$item_id,
			max( 1, $limit ),
			max( 0, $offset )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock item movements' );

		return $this->map_all( $rows );
	}

	/**
	 * Deletes every movement of an item. Only `StockService::discard_if_untouched()` calls this, for an item whose
	 * ledger holds nothing but its opening stock, in the transaction that deletes the item.
	 *
	 * @since 1.1.0
	 *
	 * @param int $item_id Stock item ID.
	 *
	 * @throws DatabaseException When the delete fails.
	 */
	public function delete_for_item( int $item_id ): void {
		$result = $this->wpdb->delete( $this->table(), array( 'item_id' => $item_id ), array( '%d' ) );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not delete the item movements.' );
		}
	}

	/**
	 * Whether the ledger holds a movement other than an item's opening stock: an order, a receipt, an adjustment.
	 * The Overview setup checklist reads it to know that stock has moved.
	 *
	 * @since 1.1.0
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function has_activity(): bool {
		$sql = $this->wpdb->prepare(
			'SELECT 1 FROM %i m WHERE NOT EXISTS ( SELECT 1 FROM %i i WHERE i.opening_movement_id = m.id ) LIMIT 1',
			$this->table(),
			$this->schema->table( Schema::ITEMS )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$found = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read the stock activity' );

		return null !== $found;
	}

	/**
	 * Movements caused by one order, oldest first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id Order ID.
	 * @return list<Movement>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function for_order( int $order_id ): array {
		$sql = $this->wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC', $this->table(), $order_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read order movements' );

		return $this->map_all( $rows );
	}

	/**
	 * Stock consumed by orders since a moment.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $item_id   Item ID.
	 * @param string $since_gmt `Y-m-d H:i:s` UTC.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function consumed_since( int $item_id, string $since_gmt ): Quantity {
		$sql = $this->wpdb->prepare(
			"SELECT COALESCE( SUM( delta ), 0 ) FROM %i WHERE item_id = %d AND delta < 0 AND reason IN ( 'order', 'order_edit' ) AND created_at >= %s",
			$this->table(),
			$item_id,
			$since_gmt
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$sum = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read consumed stock' );

		$total = Quantity::from_string( is_scalar( $sum ) ? (string) $sum : '0' );

		return $total->is_negative() ? $total->negate() : Quantity::zero();
	}

	/**
	 * Net use per item since a moment: U = max( 0, -S ), where S is the signed sum of the consuming-reason deltas.
	 *
	 * Orders, order edits, restores and refunds count with their sign; production counts only when it consumes
	 * (negative delta). Every other reason is ignored. S is clamped here, never in SQL.
	 *
	 * @api
	 * @since 1.0.0
	 *
	 * @param string         $since_gmt `Y-m-d H:i:s` UTC.
	 * @param list<int>|null $item_ids  Null = every item with rows.
	 * @return array<int, Quantity> With $item_ids every requested ID is present (Quantity::zero() when no rows);
	 *                              with null only items with matching rows.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function consumption_by_item( string $since_gmt, ?array $item_ids = null ): array {
		$ids = null;

		if ( null !== $item_ids ) {
			$ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );

			if ( array() === $ids ) {
				return array();
			}
		}

		$signed   = array(
			MovementReason::Order->value,
			MovementReason::OrderEdit->value,
			MovementReason::Restore->value,
			MovementReason::Refund->value,
		);
		$reasons  = array_merge( $signed, array( MovementReason::Production->value ) );
		$sign_in  = implode( ',', array_fill( 0, count( $signed ), '%s' ) );
		$all_in   = implode( ',', array_fill( 0, count( $reasons ), '%s' ) );
		$params   = array_merge( $signed, array( MovementReason::Production->value, $this->table(), $since_gmt ), $reasons );
		$id_where = '';

		if ( null !== $ids ) {
			$id_where = ' AND item_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params   = array_merge( $params, $ids );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- generated placeholder lists only; every value is bound; $this->wpdb->prepare() is invisible to the NotPrepared sniff (see docs/learnings/2026-09-14-m1-schema-and-transactions.md); param count varies with the lists.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT item_id, SUM( CASE WHEN reason IN ( {$sign_in} ) THEN delta WHEN reason = %s AND delta < 0 THEN delta ELSE 0 END ) AS signed_sum FROM %i WHERE created_at >= %s AND reason IN ( {$all_in} ){$id_where} GROUP BY item_id",
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable
		QueryGuard::check( $this->wpdb, 'Could not read stock consumption' );

		$result = array();

		foreach ( (array) $rows as $row ) {
			$sum = Quantity::from_string( is_scalar( $row['signed_sum'] ?? null ) ? (string) $row['signed_sum'] : '0' );

			$result[ (int) $row['item_id'] ] = $sum->is_negative() ? $sum->negate() : Quantity::zero();
		}

		if ( null !== $ids ) {
			foreach ( $ids as $id ) {
				$result[ $id ] ??= Quantity::zero();
			}
		}

		return $result;
	}

	/**
	 * Daily counts of consuming and receiving movements for the last days (UTC).
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Number of days including today.
	 * @return list<array{date: string, consumed: int, received: int}> Oldest first.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function daily_activity( int $days ): array {
		$days  = max( 1, $days );
		$today = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
		$start = $today->modify( '-' . ( $days - 1 ) . ' days' );

		$sql = $this->wpdb->prepare(
			'SELECT DATE(created_at) AS day, SUM(delta < 0) AS consumed, SUM(delta > 0) AS received FROM %i WHERE created_at >= %s GROUP BY DATE(created_at)',
			$this->table(),
			$start->format( 'Y-m-d 00:00:00' )
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read daily stock activity' );

		$by_day = array();

		foreach ( (array) $rows as $row ) {
			$by_day[ (string) $row['day'] ] = array( (int) $row['consumed'], (int) $row['received'] );
		}

		$series = array();

		for ( $i = 0; $i < $days; $i++ ) {
			$date     = $start->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
			$series[] = array(
				'date'     => $date,
				'consumed' => $by_day[ $date ][0] ?? 0,
				'received' => $by_day[ $date ][1] ?? 0,
			);
		}

		return $series;
	}

	/**
	 * Movement totals in a UTC range, grouped into 15-minute slots so the caller can bucket them in any time zone
	 * (every zone offset is a multiple of 15 minutes). Aggregated in SQL; one row per slot that saw movement.
	 *
	 * Out is the absolute value of negative movements; `last_after` is the `stock_after` of the slot's last movement
	 * and is only meaningful when one item is asked for.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $from_gmt First instant, inclusive (`Y-m-d H:i:s`, UTC).
	 * @param string   $to_gmt   Last instant, exclusive (`Y-m-d H:i:s`, UTC).
	 * @param int|null $item_id  One item, or null for all.
	 * @return list<array{slot: int, in: Quantity, out: Quantity, in_count: int, out_count: int, last_after: Quantity|null}> Oldest first.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function movement_slots( string $from_gmt, string $to_gmt, ?int $item_id = null ): array {
		$item = $item_id ?? 0;

		if ( $this->is_sqlite() ) {
			return $this->movement_slots_portable( $from_gmt, $to_gmt, $item );
		}

		$sql = $this->wpdb->prepare(
			"SELECT TIMESTAMPDIFF( MINUTE, '1970-01-01 00:00:00', created_at ) DIV 15 AS slot,
				COALESCE( SUM( CASE WHEN delta > 0 THEN delta ELSE 0 END ), 0 ) AS in_sum,
				COALESCE( SUM( CASE WHEN delta < 0 THEN -delta ELSE 0 END ), 0 ) AS out_sum,
				COALESCE( SUM( delta > 0 ), 0 ) AS in_count,
				COALESCE( SUM( delta < 0 ), 0 ) AS out_count,
				IF( %d = 0, NULL, SUBSTRING_INDEX( GROUP_CONCAT( stock_after ORDER BY created_at DESC, id DESC SEPARATOR ',' ), ',', 1 ) ) AS last_after
			FROM %i WHERE created_at >= %s AND created_at < %s AND ( %d = 0 OR item_id = %d )
			GROUP BY slot ORDER BY slot ASC",
			$item,
			$this->table(),
			$from_gmt,
			$to_gmt,
			$item,
			$item
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock movement totals' );

		$slots = array();

		foreach ( (array) $rows as $row ) {
			$slots[] = array(
				'slot'       => (int) $row['slot'],
				'in'         => Quantity::from_string( (string) $row['in_sum'] ),
				'out'        => Quantity::from_string( (string) $row['out_sum'] ),
				'in_count'   => (int) $row['in_count'],
				'out_count'  => (int) $row['out_count'],
				'last_after' => null === $row['last_after'] ? null : Quantity::from_string( (string) $row['last_after'] ),
			);
		}

		return $slots;
	}

	/**
	 * Whether WordPress runs on the SQLite Database Integration (WordPress Playground, the wp.org Live Preview).
	 * Its MySQL emulation lacks TIMESTAMPDIFF, DIV and GROUP_CONCAT ... SEPARATOR.
	 *
	 * @since 1.0.1
	 */
	private function is_sqlite(): bool {
		return ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) || is_a( $this->wpdb, 'WP_SQLite_DB' );
	}

	/**
	 * Same result as movement_slots(), for SQLite: reads the range's rows in time order and folds them into
	 * 15-minute slots in PHP. Only used on SQLite, where sites are small demos.
	 *
	 * @since 1.0.1
	 *
	 * @param string $from_gmt Range start, inclusive (`Y-m-d H:i:s`, UTC).
	 * @param string $to_gmt   Range end, exclusive (`Y-m-d H:i:s`, UTC).
	 * @param int    $item     Item id, 0 for all items.
	 * @return list<array{slot: int, in: Quantity, out: Quantity, in_count: int, out_count: int, last_after: Quantity|null}> Oldest first.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function movement_slots_portable( string $from_gmt, string $to_gmt, int $item ): array {
		$sql = $this->wpdb->prepare(
			'SELECT created_at, delta, stock_after FROM %i WHERE created_at >= %s AND created_at < %s AND ( %d = 0 OR item_id = %d ) ORDER BY created_at ASC, id ASC',
			$this->table(),
			$from_gmt,
			$to_gmt,
			$item,
			$item
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read stock movement totals' );

		$utc   = new DateTimeZone( 'UTC' );
		$slots = array();

		foreach ( (array) $rows as $row ) {
			$slot  = intdiv( ( new DateTimeImmutable( (string) $row['created_at'], $utc ) )->getTimestamp(), 900 );
			$delta = Quantity::from_string( (string) $row['delta'] );
			$sign  = $delta->compare( Quantity::zero() );

			if ( ! isset( $slots[ $slot ] ) ) {
				$slots[ $slot ] = array(
					'slot'       => $slot,
					'in'         => Quantity::zero(),
					'out'        => Quantity::zero(),
					'in_count'   => 0,
					'out_count'  => 0,
					'last_after' => null,
				);
			}

			if ( $sign > 0 ) {
				$slots[ $slot ]['in'] = $slots[ $slot ]['in']->add( $delta );
				++$slots[ $slot ]['in_count'];
			} elseif ( $sign < 0 ) {
				$slots[ $slot ]['out'] = $slots[ $slot ]['out']->subtract( $delta );
				++$slots[ $slot ]['out_count'];
			}

			if ( 0 !== $item ) {
				$slots[ $slot ]['last_after'] = Quantity::from_string( (string) $row['stock_after'] );
			}
		}//end foreach

		return array_values( $slots );
	}

	/**
	 * Stock of an item just before an instant: the `stock_after` of its last earlier movement, zero if none.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $item_id    Item.
	 * @param string $before_gmt Instant, exclusive (`Y-m-d H:i:s`, UTC).
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function level_before( int $item_id, string $before_gmt ): Quantity {
		$sql = $this->wpdb->prepare(
			'SELECT stock_after FROM %i WHERE item_id = %d AND created_at < %s ORDER BY created_at DESC, id DESC LIMIT 1',
			$this->table(),
			$item_id,
			$before_gmt
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$value = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read the opening stock level' );

		return null === $value ? Quantity::zero() : Quantity::from_string( (string) $value );
	}

	/**
	 * Maps result rows.
	 *
	 * @param mixed $rows Rows from get_results().
	 * @return list<Movement>
	 */
	private function map_all( mixed $rows ): array {
		$movements = array();

		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$movements[] = $this->map( $row );
			}
		}

		return $movements;
	}

	/**
	 * Maps a row to a movement.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function map( array $row ): Movement {
		return new Movement(
			(int) $row['id'],
			(int) $row['item_id'],
			Quantity::from_string( (string) $row['delta'] ),
			Quantity::from_string( (string) $row['stock_after'] ),
			MovementReason::tryFrom( (string) $row['reason'] ) ?? MovementReason::Manual,
			null === $row['order_id'] ? null : (int) $row['order_id'],
			null === $row['order_item_id'] ? null : (int) $row['order_item_id'],
			null === $row['user_id'] ? null : (int) $row['user_id'],
			(string) $row['note'],
			(string) $row['created_at'],
			isset( $row['batch_id'] ) && '' !== $row['batch_id'] ? (string) $row['batch_id'] : null
		);
	}

	/**
	 * Movements table name.
	 */
	private function table(): string {
		return $this->schema->table( Schema::MOVEMENTS );
	}
}
