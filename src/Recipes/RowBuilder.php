<?php
/**
 * Stocker - Rows of the recipe batch endpoints.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use Closure;
use Stocker\Api;
use Stocker\Domain\Requirement;
use Stocker\Domain\StockItem;
use stdClass;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the products x stock items matrix: one row per product, one column per stock item, the cells being the
 * quantities of each product's own stored lines.
 *
 * Every request reads the stored lines of all its rows with a single `Api::stored_lines()` call.
 *
 * @phpstan-type Column array{id: int, name: string, unit: string, status: string}
 *
 * @since 1.0.0
 */
final class RowBuilder {

	/**
	 * Most item columns one request shows.
	 */
	public const MAX_COLUMNS = 12;

	/**
	 * Most variations a parent row carries; the rest load through the variations route.
	 */
	public const MAX_VARIATIONS = 50;

	/**
	 * Most IDs one `Api::composition_fingerprints()` / `Api::stock_modes()` call accepts.
	 */
	private const BATCH = 500;

	/**
	 * Constructor.
	 *
	 * @param Closure $core Returns the core's API; called only when rows are built.
	 * @phpstan-param Closure(): Api $core
	 */
	public function __construct( private readonly Closure $core ) {
	}

	/**
	 * Rows of a page of parents, each variable parent carrying its first variations, and the columns they use.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parents Simple products and variable parents.
	 * @param array $columns Item IDs to show as columns; empty picks the materials the rows use most.
	 * @return array
	 *
	 * @phpstan-param list<WC_Product> $parents
	 * @phpstan-param list<int> $columns
	 * @phpstan-return array{rows: list<array<string, mixed>>, columns: list<Column>}
	 */
	public function page( array $parents, array $columns ): array {
		$variations = array();
		$ids        = array();

		foreach ( $parents as $parent ) {
			$ids[] = $parent->get_id();

			if ( $parent instanceof WC_Product_Variable ) {
				$children                        = array_values( array_map( 'intval', $parent->get_children() ) );
				$shown                           = $this->variation_products( array_slice( $children, 0, self::MAX_VARIATIONS ) );
				$variations[ $parent->get_id() ] = array(
					'total'    => count( $children ),
					'products' => $shown,
				);

				foreach ( $shown as $variation ) {
					$ids[] = $variation->get_id();
				}
			}
		}

		$api    = $this->api();
		$stored = $api->stored_lines( $ids );
		$reads  = $this->batch_reads( $ids );
		$items  = array() === $columns ? $this->default_columns( $stored ) : $this->explicit_columns( $columns );
		$keep   = array_keys( $items );
		$rows   = array();

		foreach ( $parents as $parent ) {
			$sub = null;

			if ( isset( $variations[ $parent->get_id() ] ) ) {
				$sub = array(
					'total' => $variations[ $parent->get_id() ]['total'],
					'rows'  => array_map(
						fn ( WC_Product_Variation $variation ): array => $this->row( $variation, $stored, $reads, $keep, null ),
						$variations[ $parent->get_id() ]['products']
					),
				);
			}

			$rows[] = $this->row( $parent, $stored, $reads, $keep, $sub );
		}

		return array(
			'rows'    => $rows,
			'columns' => array_values( array_map( array( $this, 'column' ), $items ) ),
		);
	}

	/**
	 * Rows of one page of a variable parent's variations.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product_Variable $variable Variable parent.
	 * @param int                 $page     Page, from 1.
	 * @param int                 $per_page Variations per page.
	 * @param array               $columns  Item IDs to show as cells; lines of other items count as `other_lines`.
	 * @param array|null          $only     Variation IDs to return, in the variation order, instead of the page; the
	 *                                      total is then their count. IDs of other products are ignored.
	 * @return array
	 *
	 * @phpstan-param list<int> $columns
	 * @phpstan-param list<int>|null $only
	 * @phpstan-return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function variations( WC_Product_Variable $variable, int $page, int $per_page, array $columns, ?array $only = null ): array {
		$children = array_values( array_map( 'intval', $variable->get_children() ) );

		if ( null !== $only ) {
			$children = array_values( array_intersect( $children, $only ) );
			$page     = 1;
			$per_page = max( 1, count( $children ) );
		}

		$products = $this->variation_products( array_slice( $children, ( $page - 1 ) * $per_page, $per_page ) );
		$ids      = array_map( static fn ( WC_Product_Variation $variation ): int => $variation->get_id(), $products );
		$stored   = $this->api()->stored_lines( $ids );
		$reads    = $this->batch_reads( $ids );
		$keep     = array_values( array_unique( $columns ) );
		$rows     = array();

		foreach ( $products as $variation ) {
			$rows[] = $this->row( $variation, $stored, $reads, $keep, null );
		}

		return array(
			'rows'  => $rows,
			'total' => count( $children ),
		);
	}

	/**
	 * The fingerprints and resolved stock modes of the rows: a constant number of queries per BATCH IDs.
	 *
	 * @param array $ids Product and variation IDs.
	 * @return array
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return array{fingerprints: array<int, string>, modes: array<int, string>}
	 */
	private function batch_reads( array $ids ): array {
		$api          = $this->api();
		$fingerprints = array();
		$modes        = array();

		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $chunk ) {
			$fingerprints += $api->composition_fingerprints( $chunk );
			$modes        += $api->stock_modes( $chunk );
		}

		return array(
			'fingerprints' => $fingerprints,
			'modes'        => $modes,
		);
	}

	/**
	 * The variations among the IDs, in the order given; vanished ones are skipped.
	 *
	 * @param array $ids Variation IDs.
	 * @return array
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<WC_Product_Variation>
	 */
	private function variation_products( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		_prime_post_caches( $ids, true, true );

		$products = array();

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( $product instanceof WC_Product_Variation ) {
				$products[] = $product;
			}
		}

		return $products;
	}

	/**
	 * The requested columns, in the order asked: stock items that exist and are materials (a ready units item never
	 * holds a composition line).
	 *
	 * @param array $ids Item IDs.
	 * @return array<int, StockItem> Keyed by item ID.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function explicit_columns( array $ids ): array {
		$ids   = array_values( array_unique( $ids ) );
		$found = $this->api()->items( $ids );
		$out   = array();

		foreach ( $ids as $id ) {
			if ( isset( $found[ $id ] ) && ! $found[ $id ]->is_ready_units() ) {
				$out[ $id ] = $found[ $id ];
			}
		}

		return $out;
	}

	/**
	 * The materials the rows use most, ties by item ID, at most MAX_COLUMNS.
	 *
	 * @param array $stored Stored lines by product ID.
	 * @return array<int, StockItem> Keyed by item ID.
	 *
	 * @phpstan-param array<int, list<Requirement>> $stored
	 */
	private function default_columns( array $stored ): array {
		$uses = array();

		foreach ( $stored as $lines ) {
			foreach ( $lines as $line ) {
				$uses[ $line->item_id ] = ( $uses[ $line->item_id ] ?? 0 ) + 1;
			}
		}

		if ( array() === $uses ) {
			return array();
		}

		$materials = array();

		foreach ( $this->api()->items( array_keys( $uses ) ) as $id => $item ) {
			if ( ! $item->is_ready_units() ) {
				$materials[ $id ] = $item;
			}
		}

		uksort(
			$materials,
			static fn ( int $a, int $b ): int => array( $uses[ $b ], $a ) <=> array( $uses[ $a ], $b )
		);

		return array_slice( $materials, 0, self::MAX_COLUMNS, true );
	}

	/**
	 * A column of the matrix.
	 *
	 * @param StockItem $item Stock item.
	 * @return array
	 *
	 * @phpstan-return Column
	 */
	private function column( StockItem $item ): array {
		return array(
			'id'     => $item->id,
			'name'   => $item->name,
			'unit'   => $item->unit,
			'status' => $item->status->value,
		);
	}

	/**
	 * One row.
	 *
	 * @param WC_Product $product    Simple product, variable parent or variation.
	 * @param array      $stored     Stored lines by product ID.
	 * @param array      $reads      Fingerprints and stock modes by product ID.
	 * @param array      $columns    Item IDs shown as cells.
	 * @param array|null $variations A variable parent's `total` and shown `rows`; null for any other product.
	 * @return array
	 *
	 * @phpstan-param array<int, list<Requirement>> $stored
	 * @phpstan-param array{fingerprints: array<int, string>, modes: array<int, string>} $reads
	 * @phpstan-param list<int> $columns
	 * @phpstan-param array{total: int, rows: list<array<string, mixed>>}|null $variations
	 * @phpstan-return array<string, mixed>
	 */
	private function row( WC_Product $product, array $stored, array $reads, array $columns, ?array $variations ): array {
		$api       = $this->api();
		$id        = $product->get_id();
		$is_child  = $product instanceof WC_Product_Variation;
		$parent_id = $is_child ? $product->get_parent_id() : null;
		$lines     = array();
		$other     = 0;

		foreach ( $stored[ $id ] ?? array() as $line ) {
			if ( in_array( $line->item_id, $columns, true ) ) {
				$lines[ $line->item_id ] = $line->quantity->to_string();
			} else {
				++$other;
			}
		}

		return array(
			'product_id'        => $id,
			'parent_id'         => $parent_id,
			'type'              => $is_child ? 'variation' : $product->get_type(),
			'name'              => $product->get_name(),
			'sku'               => $product->get_sku( 'edit' ),
			'edit_url'          => add_query_arg(
				array(
					'post'   => $parent_id ?? $id,
					'action' => 'edit',
				),
				admin_url( 'post.php' )
			),
			'stock_mode'        => $reads['modes'][ $id ] ?? 'off',
			'stored_stock_mode' => $api->stored_stock_mode( $product ),
			'variation_mode'    => $is_child ? $api->variation_mode( $product ) : null,
			'fingerprint'       => $reads['fingerprints'][ $id ] ?? '',
			// An empty PHP array would encode as a JSON list; the contract is an object keyed by item ID.
			'lines'             => array() === $lines ? new stdClass() : $lines,
			'other_lines'       => $other,
			'variations'        => $variations,
		);
	}

	/**
	 * The core's API.
	 */
	private function api(): Api {
		return ( $this->core )();
	}
}
