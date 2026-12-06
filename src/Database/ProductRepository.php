<?php
/**
 * Stocker - Product lookups on WordPress posts.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Database;

use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Batched product lookups that would otherwise load one `WC_Product` per ID.
 *
 * Products and variations are WordPress posts in every WooCommerce order storage mode (HPOS moves
 * only orders), so these queries read `wp_posts` directly.
 *
 * @since 1.0.0
 */
final class ProductRepository {

	/**
	 * Constructor.
	 *
	 * @param wpdb $wpdb Database connection.
	 */
	public function __construct( private readonly wpdb $wpdb ) {
	}

	/**
	 * Variations of the given variable products, in one query.
	 *
	 * Matches what `WC_Product_Variable::get_children()` returns (`read_children()` in
	 * `class-wc-product-variable-data-store-cpt.php`): `product_variation` posts in `publish` or
	 * `private` status. IDs that are not variable products simply have no such children.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parent_ids Product IDs.
	 * @return array Variation IDs, ascending.
	 *
	 * @phpstan-param list<int> $parent_ids
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function variation_ids_for_parents( array $parent_ids ): array {
		$parent_ids = array_values( array_unique( array_map( 'intval', $parent_ids ) ) );

		if ( array() === $parent_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $parent_ids.
		$sql = $this->wpdb->prepare( "SELECT ID FROM %i WHERE post_parent IN ({$placeholders}) AND post_type = %s AND post_status IN (%s, %s) ORDER BY ID ASC", $this->wpdb->posts, ...array_merge( $parent_ids, array( 'product_variation', 'publish', 'private' ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$ids = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read product variations' );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Which of the given IDs are still products or variations (any post status), filtering out IDs
	 * of deleted posts and of posts of any other type.
	 *
	 * Used to drop requirement lines that outlive their product: `RequirementService::on_post_deleted()`
	 * clears a deleted product's lines on a best-effort basis, so an orphaned line referencing a
	 * since-deleted product is an expected state elsewhere in the plugin.
	 *
	 * @since 1.0.0
	 *
	 * @param array $ids Candidate product or variation IDs.
	 * @return array Existing IDs, ascending.
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<int>
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function existing_ids( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $ids.
		$sql = $this->wpdb->prepare( "SELECT ID FROM %i WHERE ID IN ({$placeholders}) AND post_type IN (%s, %s) ORDER BY ID ASC", $this->wpdb->posts, ...array_merge( $ids, array( 'product', 'product_variation' ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$existing = $this->wpdb->get_col( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read existing products' );

		return array_map( 'intval', (array) $existing );
	}

	/**
	 * Locks a product's or variation's post row (`SELECT … FOR UPDATE`) and returns its post type; the stable
	 * per-product lock target of the composition save. Must run inside a transaction.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string|null Post type, null when no product or variation has this ID.
	 *
	 * @throws DatabaseException When the query fails.
	 */
	public function lock_post( int $product_id ): ?string {
		$sql = $this->wpdb->prepare( 'SELECT ID, post_type FROM %i WHERE ID = %d AND post_type IN (%s, %s) FOR UPDATE', $this->wpdb->posts, $product_id, 'product', 'product_variation' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$row = $this->wpdb->get_row( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not lock the product' );

		return is_array( $row ) && isset( $row['post_type'] ) ? (string) $row['post_type'] : null;
	}

	/**
	 * Stored value of a post meta key, read straight from the table (never the meta cache).
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $locking Read with `LOCK IN SHARE MODE`: the latest committed value, never a transaction's older
	 *                        snapshot (inside a transaction only; since 1.3.0).
	 * @return string|null Value, null when the post has no such meta.
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function stored_meta( int $post_id, string $key, bool $locking = false ): ?string {
		$sql = $this->wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1', $this->wpdb->postmeta, $post_id, $key ) . ( $locking ? ' LOCK IN SHARE MODE' : '' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$value = $this->wpdb->get_var( $sql );
		QueryGuard::check( $this->wpdb, 'Could not read post meta' );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Stored values of a post meta key for several posts, read straight from the table in one query (never the
	 * meta cache). The first stored row of a post wins, as in {@see stored_meta()}.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $post_ids Post IDs.
	 * @param string $key      Meta key.
	 * @return array<int, string> Keyed by post ID; posts without that meta are omitted.
	 *
	 * @phpstan-param list<int> $post_ids
	 *
	 * @throws DatabaseException When the read fails.
	 */
	public function stored_meta_many( array $post_ids, string $key ): array {
		$post_ids = array_values( array_unique( array_map( 'intval', $post_ids ) ) );

		if ( array() === $post_ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are generated above and their count varies with $post_ids.
		$sql = $this->wpdb->prepare( "SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND post_id IN ({$placeholders}) ORDER BY meta_id ASC", $this->wpdb->postmeta, $key, ...$post_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared via $this->wpdb->prepare() above; the sniff only recognises the $wpdb global by name.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		QueryGuard::check( $this->wpdb, 'Could not read post meta' );

		$values = array();

		foreach ( (array) $rows as $row ) {
			$post_id = (int) $row['post_id'];

			if ( ! isset( $values[ $post_id ] ) && is_string( $row['meta_value'] ) ) {
				$values[ $post_id ] = $row['meta_value'];
			}
		}

		return $values;
	}
}
