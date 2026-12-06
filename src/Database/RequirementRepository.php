<?php
/**
 * Stocker - Requirement repository.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use Stocker\Domain\Quantity;
use Stocker\Domain\Requirement;
use Stocker\Domain\RequirementSet;
use Stocker\Domain\ValidationException;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which stock items a product or variation consumes per unit.
 *
 * @since 1.0.0
 */
final class RequirementRepository {

	/**
	 * Stored rows of primed products, keyed by product ID; an ID without lines maps to an empty list.
	 *
	 * Filled only by {@see prime()}, dropped by {@see forget_primed()} (which {@see replace()} and
	 * {@see delete_for_product()} call). Lives in this instance only, never in the persistent object cache.
	 *
	 * @var array<int, list<array<string, mixed>>>
	 */
	private array $primed = array();

	/**
	 * Constructor.
	 *
	 * @param wpdb        $wpdb        Database connection.
	 * @param Schema      $schema      Schema.
	 * @param Transaction $transaction Transactions.
	 */
	public function __construct(
		private readonly wpdb $wpdb,
		private readonly Schema $schema,
		private readonly Transaction $transaction
	) {
	}

	/**
	 * Requirement set of one product (empty when it has none).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function for_product( int $product_id ): RequirementSet {
		return $this->for_products( array( $product_id ) )[ $product_id ] ?? RequirementSet::empty();
	}

	/**
	 * Requirement sets of several products.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 * @return array<int, RequirementSet> Keyed by product ID; products without requirements are omitted.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function for_products( array $product_ids ): array {
		$sets = array();

		foreach ( $this->rows( $product_ids ) as $row ) {
			$product_id          = (int) $row['product_id'];
			$sets[ $product_id ] = ( $sets[ $product_id ] ?? RequirementSet::empty() )->with( $this->map( $row ) );
		}

		return $sets;
	}

	/**
	 * Ordered requirement lines of one product, as entered.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array<int, Requirement>
	 *
	 * @phpstan-return list<Requirement>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function lines_for_product( int $product_id ): array {
		return array_map( array( $this, 'map' ), $this->rows( array( $product_id ) ) );
	}

	/**
	 * Ordered requirement lines of several products, as entered, in one query.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 * @return array<int, list<Requirement>> Keyed by product ID, ascending; products without lines are omitted.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function lines_for_products( array $product_ids ): array {
		$lines = array();

		foreach ( $this->rows( $product_ids ) as $row ) {
			$lines[ (int) $row['product_id'] ][] = $this->map( $row );
		}

		return $lines;
	}

	/**
	 * Ordered lines a product stores itself, read straight from the table.
	 *
	 * Never served from the {@see prime()} memo: the locked composition save compares what is stored right now.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array<int, Requirement>
	 *
	 * @phpstan-return list<Requirement>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function read_own_lines( int $product_id ): array {
		return array_map( array( $this, 'map' ), $this->query_rows( array( $product_id ) ) );
	}

	/**
	 * Ordered lines several products store themselves, read straight from the table in one query.
	 *
	 * Never served from the {@see prime()} memo, like {@see read_own_lines()}.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 * @return array<int, list<Requirement>> Keyed by product ID, ascending; products without lines are omitted.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function read_own_lines_many( array $product_ids ): array {
		$lines = array();

		foreach ( $this->query_rows( array_values( array_unique( array_map( 'intval', $product_ids ) ) ) ) as $row ) {
			$lines[ (int) $row['product_id'] ][] = $this->map( $row );
		}

		return $lines;
	}

	/**
	 * Loads the stored lines of products and of the parents of their variations in one query into an
	 * in-instance memo.
	 *
	 * From then on `for_product()`, `for_products()`, `lines_for_product()` and `lines_for_products()` serve
	 * a primed ID from the memo (a primed ID without lines memoizes an empty list) and query as before for
	 * any other ID. `replace()` and `delete_for_product()` drop the memo entry of the product they touch. The memo
	 * is scoped to the work that primed it: that caller ends with {@see forget_primed()}, so nothing outlives it.
	 * Parents are found through the post cache, so prime the posts first (`_prime_post_caches()`) when many
	 * variations are involved.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product_ids Product or variation IDs.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function prime( array $product_ids ): void {
		$ids = array_map( 'intval', $product_ids );

		foreach ( $ids as $product_id ) {
			$parent_id = (int) wp_get_post_parent_id( $product_id );

			if ( $parent_id > 0 ) {
				$ids[] = $parent_id;
			}
		}

		$ids = array_values( array_unique( $ids ) );

		if ( array() === $ids ) {
			return;
		}

		$fresh = array_fill_keys( $ids, array() );

		foreach ( $this->query_rows( $ids ) as $row ) {
			$fresh[ (int) $row['product_id'] ][] = $row;
		}

		$this->primed = $fresh + $this->primed;
	}

	/**
	 * Memoizes the lines of products with a locking read (`LOCK IN SHARE MODE`), so the reads that follow see the
	 * latest committed lines, never a transaction's older snapshot, and no save can add, change or drop a line of
	 * these products until the transaction ends. Must run inside a transaction; drop the memo with
	 * {@see forget_primed()} once it ends.
	 *
	 * @since 1.3.0
	 *
	 * @param array $product_ids Product or variation IDs; a variation's parent is not added, pass it.
	 *
	 * @phpstan-param list<int> $product_ids
	 *
	 * @throws DatabaseException When the locking read fails (e.g. a deadlock or lock wait timeout).
	 */
	public function prime_locked( array $product_ids ): void {
		$ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );

		if ( array() === $ids ) {
			return;
		}

		$fresh = array_fill_keys( $ids, array() );

		foreach ( $this->query_rows( $ids, true ) as $row ) {
			$fresh[ (int) $row['product_id'] ][] = $row;
		}

		$this->primed = $fresh + $this->primed;
	}

	/**
	 * Drops memoized lines, so the next read queries the table again.
	 *
	 * @since 1.0.0
	 *
	 * @param array|null $product_ids Product or variation IDs to drop; null drops the whole memo.
	 *
	 * @phpstan-param list<int>|null $product_ids
	 */
	public function forget_primed( ?array $product_ids = null ): void {
		if ( null === $product_ids ) {
			$this->primed = array();

			return;
		}

		foreach ( $product_ids as $product_id ) {
			unset( $this->primed[ (int) $product_id ] );
		}
	}

	/**
	 * Replaces all requirement lines of a product atomically; the list order becomes the position.
	 *
	 * Deletes only the lines the new list drops, by their `(product_id, item_id)` key, and upserts
	 * the rest on the `product_item` unique key, so a kept line keeps its row (the same pattern as
	 * `HoldRepository::replace_for_order()`, which avoids a blanket range delete).
	 *
	 * A `DatabaseException` propagates when a query or the transaction itself fails (a failed
	 * insert, the delete that clears previous lines, or a rollback failure after either); it is
	 * thrown from inside the closure passed to `Transaction::run()`, so it is not counted by the
	 * doc-comment sniff and is not listed in `@throws` below, but nothing is written when it
	 * happens — the transaction rolls back.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $product_id   Product or variation ID.
	 * @param array $requirements Lines; each stock item at most once.
	 *
	 * @phpstan-param list<Requirement> $requirements
	 *
	 * @throws ValidationException When a stock item appears more than once.
	 */
	public function replace( int $product_id, array $requirements ): void {
		$seen = array();

		foreach ( $requirements as $requirement ) {
			if ( isset( $seen[ $requirement->item_id ] ) ) {
				throw new ValidationException( array( 'requirements' => 'duplicate_item' ) );
			}

			$seen[ $requirement->item_id ] = true;
		}

		// Dropped before the write: a failed or rolled back write must never leave a memoized copy behind.
		$this->forget_primed( array( $product_id ) );

		$this->transaction->run(
			function () use ( $product_id, $requirements ): void {
				$kept  = array_map( static fn ( Requirement $requirement ): int => $requirement->item_id, $requirements );
				$stale = array_values( array_diff( $this->item_ids_for_product( $product_id ), $kept ) );

				if ( array() !== $stale ) {
					$this->delete_items( $product_id, $stale );
				}

				$position = 0;

				foreach ( $requirements as $requirement ) {
					$this->upsert( $product_id, $requirement, $position );
					++$position;
				}
			}
		);
	}

	/**
	 * Stock item IDs of a product's stored lines.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return array Stock item IDs.
	 *
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function item_ids_for_product( int $product_id ): array {
		$sql = $this->wpdb->prepare( 'SELECT item_id FROM %i WHERE product_id = %d', $this->table(), $product_id );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$ids = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read requirements' );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Deletes specific lines of a product by their `(product_id, item_id)` key.
	 *
	 * @param int   $product_id Product or variation ID.
	 * @param array $item_ids   Stock item IDs to delete, non-empty.
	 *
	 * @phpstan-param non-empty-list<int> $item_ids
	 *
	 * @throws DatabaseException When the query fails.
	 */
	private function delete_items( int $product_id, array $item_ids ): void {
		$placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
		$sql          = "DELETE FROM %i WHERE product_id = %d AND item_id IN ({$placeholders})";

		$prepared = $this->wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are generated above and their count varies with $item_ids.
			$sql,
			$this->table(),
			$product_id,
			...$item_ids
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $prepared ) {
			throw new DatabaseException( 'Could not delete requirements.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $prepared );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; never shown to shoppers.
			throw new DatabaseException( 'Could not delete requirements: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Inserts one line, or updates its quantity and position when the product already has a line
	 * for the item (`product_item` unique key); the row keeps its ID.
	 *
	 * @param int         $product_id  Product or variation ID.
	 * @param Requirement $requirement Line.
	 * @param int         $position    Position in the product's list.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	private function upsert( int $product_id, Requirement $requirement, int $position ): void {
		$sql = $this->wpdb->prepare(
			'INSERT INTO %i (product_id, item_id, quantity, position) VALUES (%d, %d, %s, %d)
				ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), position = VALUES(position)',
			$this->table(),
			$product_id,
			$requirement->item_id,
			$requirement->quantity->to_db_string(),
			$position
		);

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not save requirement.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $sql );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- driver text for logs and deadlock detection; never shown to shoppers.
			throw new DatabaseException( 'Could not save requirement: ' . $this->wpdb->last_error );
		}
	}

	/**
	 * Products and variations that directly require any of the items.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 * @return array<int, int> Unique product IDs, ascending.
	 *
	 * @phpstan-param list<int> $item_ids
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function product_ids_for_items( array $item_ids ): array {
		$item_ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );

		if ( array() === $item_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $item_ids.
		$sql = $this->wpdb->prepare( "SELECT DISTINCT product_id FROM %i WHERE item_id IN ({$placeholders}) ORDER BY product_id ASC", $this->table(), ...$item_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$ids = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read products requiring stock items' );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Distinct stored-line product IDs of several items, one query for all of them.
	 *
	 * Same "used by" definition as {@see product_ids_for_items()} (own stored lines; no expansion
	 * of a variable parent to its variations, no filtering of orphaned lines of deleted products —
	 * `Rest\ItemsController::product_counts()` does that with `ProductRepository::existing_ids()`
	 * over the union of every item's IDs, so a caller with many item IDs still runs one query here
	 * instead of one per item.
	 *
	 * @since 1.0.0
	 *
	 * @param array $item_ids Stock item IDs.
	 * @return array<int, array<int, int>> Item ID => unique product IDs, ascending; items without
	 *                                      lines are omitted.
	 *
	 * @phpstan-param list<int> $item_ids
	 * @phpstan-return array<int, list<int>>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function product_ids_by_item( array $item_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $item_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT DISTINCT item_id, product_id FROM %i WHERE item_id IN ({$placeholders}) ORDER BY item_id ASC, product_id ASC", $this->table(), ...$ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read requirement product IDs' );

		$grouped = array();

		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row['item_id'] ][] = (int) $row['product_id'];
		}

		return $grouped;
	}

	/**
	 * Removes all requirement lines of a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function delete_for_product( int $product_id ): void {
		$this->forget_primed( array( $product_id ) );

		$sql = $this->wpdb->prepare( 'DELETE FROM %i WHERE product_id = %d', $this->table(), $product_id );

		// wpdb::prepare() is typed string|null; it can only return null for an empty/invalid
		// format string, which this fixed literal never is, so the guard is unreachable at
		// runtime and exists solely to satisfy PHPStan's argument type check on query().
		if ( null === $sql ) {
			throw new DatabaseException( 'Could not delete requirements.' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$result = $this->wpdb->query( $sql );

		if ( false === $result ) {
			throw new DatabaseException( 'Could not delete requirements.' );
		}
	}

	/**
	 * All products, variable parents and variations that have requirement lines.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 *
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function product_ids(): array {
		$sql = $this->wpdb->prepare( 'SELECT DISTINCT product_id FROM %i ORDER BY product_id ASC', $this->table() );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$ids = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read requirement product IDs' );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Raw rows for products ordered by product, position, ID; primed IDs come from the memo, the rest from one query.
	 *
	 * @param array $product_ids Product IDs.
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return list<array<string, mixed>>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function rows( array $product_ids ): array {
		$product_ids = array_values( array_unique( array_map( 'intval', $product_ids ) ) );

		if ( array() === $this->primed ) {
			return $this->query_rows( $product_ids );
		}

		$rows   = array();
		$unread = array();

		foreach ( $product_ids as $product_id ) {
			if ( isset( $this->primed[ $product_id ] ) ) {
				array_push( $rows, ...$this->primed[ $product_id ] );
			} else {
				$unread[] = $product_id;
			}
		}

		$rows = array_merge( $rows, $this->query_rows( $unread ) );

		// The sort is stable (PHP 8), so the position order within a product survives.
		usort( $rows, static fn ( array $a, array $b ): int => (int) $a['product_id'] <=> (int) $b['product_id'] );

		return $rows;
	}

	/**
	 * Queries the stored rows of products, ordered by product, position, ID.
	 *
	 * @param array $product_ids Unique product IDs.
	 * @param bool  $locking     Read with `LOCK IN SHARE MODE` (inside a transaction only).
	 * @return array<int, array<string, mixed>>
	 *
	 * @phpstan-param list<int> $product_ids
	 * @phpstan-return list<array<string, mixed>>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	private function query_rows( array $product_ids, bool $locking = false ): array {
		if ( array() === $product_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		$lock         = $locking ? ' LOCK IN SHARE MODE' : '';

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders and the lock clause are generated above; the placeholder count varies with $product_ids.
		$sql = $this->wpdb->prepare( "SELECT product_id, item_id, quantity FROM %i WHERE product_id IN ({$placeholders}) ORDER BY product_id ASC, position ASC, id ASC{$lock}", $this->table(), ...$product_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read requirements' );

		return array_values( array_filter( (array) $rows, 'is_array' ) );
	}

	/**
	 * Maps a row to a requirement.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private function map( array $row ): Requirement {
		return new Requirement( (int) $row['item_id'], Quantity::from_string( (string) $row['quantity'] ) );
	}

	/**
	 * Requirements table name.
	 */
	private function table(): string {
		return $this->schema->table( Schema::REQUIREMENTS );
	}
}
