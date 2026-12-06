<?php
/**
 * Stocker - The page of products the recipe batch endpoints list.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Recipes;

use Closure;
use Stocker\Api;
use stdClass;
use WC_Data_Store;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Finds one page of simple products and variable parents for the recipe endpoints.
 *
 * Search, composition and counting filters are resolved to product ID sets first and handed to `wc_get_products()` as
 * `include` / `exclude`, so the pagination totals count exactly the matching parents.
 *
 * @phpstan-type Filters array{page: int, per_page: int, search: string, category: string, type: string, has_composition: string, counting: string}
 * @phpstan-type Page array{products: list<WC_Product>, total: int, pages: int}
 *
 * @since 1.0.0
 */
final class CompositionQuery {

	public const TYPES = array( 'simple', 'variable', 'any' );

	public const HAS_COMPOSITION = array( 'yes', 'no', 'any' );

	public const COUNTING = array( 'off', 'items', 'ready_and_items', 'any' );

	/**
	 * Most IDs one `Api::stock_modes()` call accepts.
	 */
	private const BATCH = 500;

	/**
	 * Most products the counting filter resolves per request, after search and category narrowed them. Past it the
	 * filter answers with CountingFilterTooLarge rather than read every variation of every candidate.
	 */
	public const MAX_COUNTING_CANDIDATES = 1000;

	/**
	 * Filter on that limit, for a site that wants it tighter or looser, and for tests.
	 */
	public const LIMIT_FILTER = 'stocker_recipes_counting_filter_limit';

	/**
	 * Constructor.
	 *
	 * @param Closure $core Returns the core's API; called only when a page is read.
	 * @phpstan-param Closure(): Api $core
	 */
	public function __construct( private readonly Closure $core ) {
	}

	/**
	 * One page of parents (simple products and variable parents) in title order.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Validated filters.
	 *
	 * @phpstan-param Filters $filters
	 * @phpstan-return Page
	 *
	 * @throws CountingFilterTooLarge When the counting filter has more candidates than it may resolve.
	 */
	public function parents( array $filters ): array {
		$none    = array(
			'products' => array(),
			'total'    => 0,
			'pages'    => 0,
		);
		$include = null;
		$exclude = array();

		if ( '' !== $filters['search'] ) {
			$include = $this->matching( $filters['search'] );
		}

		if ( 'any' !== $filters['has_composition'] ) {
			$with = $this->api()->product_ids_with_lines();

			if ( 'yes' === $filters['has_composition'] ) {
				$include = $this->intersect( $include, $with );
			} else {
				$exclude = array_merge( $exclude, $with );
			}
		}

		if ( 'any' !== $filters['counting'] ) {
			$counting = $this->counting_ids( $filters['counting'], $include, $filters['category'] );

			if ( 'off' === $filters['counting'] ) {
				$exclude = array_merge( $exclude, $counting );
			} else {
				$include = $this->intersect( $include, $counting );
			}
		}

		$args = array(
			'type'     => 'any' === $filters['type'] ? array( 'simple', 'variable' ) : $filters['type'],
			'status'   => array( 'publish', 'private', 'draft', 'pending' ),
			'paginate' => true,
			'limit'    => $filters['per_page'],
			'page'     => $filters['page'],
			'orderby'  => 'title',
			'order'    => 'ASC',
		);

		if ( '' !== $filters['category'] ) {
			$args['category'] = array( $filters['category'] );
		}

		if ( null !== $include ) {
			$include = array_values( array_diff( $include, $exclude ) );

			// An empty `include` would mean "no restriction" to WooCommerce.
			if ( array() === $include ) {
				return $none;
			}

			$args['include'] = $include;
		} elseif ( array() !== $exclude ) {
			$args['exclude'] = array_values( array_unique( $exclude ) );
		}

		$result = wc_get_products( $args );

		if ( ! $result instanceof stdClass || ! is_array( $result->products ) ) {
			return $none;
		}

		return array(
			'products' => array_values( array_filter( $result->products, static fn ( $product ): bool => $product instanceof WC_Product ) ),
			'total'    => is_numeric( $result->total ) ? (int) $result->total : 0,
			'pages'    => is_numeric( $result->max_num_pages ) ? (int) $result->max_num_pages : 0,
		);
	}

	/**
	 * Exactly the given parents (simple products and variable parents), in title order, whatever the other filters
	 * would say. IDs of other products, of variations and of deleted or trashed products are left out.
	 *
	 * @since 1.0.0
	 *
	 * @param array $ids Product IDs.
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return Page
	 */
	public function by_ids( array $ids ): array {
		$ids = array_values( array_unique( $ids ) );

		if ( array() === $ids ) {
			return array(
				'products' => array(),
				'total'    => 0,
				'pages'    => 0,
			);
		}

		$result = wc_get_products(
			array(
				'type'     => array( 'simple', 'variable' ),
				'status'   => array( 'publish', 'private', 'draft', 'pending' ),
				'include'  => $ids,
				'limit'    => count( $ids ),
				'orderby'  => 'title',
				'order'    => 'ASC',
				'paginate' => false,
			)
		);
		$found  = array_values( array_filter( is_array( $result ) ? $result : array(), static fn ( $product ): bool => $product instanceof WC_Product ) );

		return array(
			'products' => $found,
			'total'    => count( $found ),
			'pages'    => array() === $found ? 0 : 1,
		);
	}

	/**
	 * Simple products and variable parents that count their stock in any mode (a variable parent when any variation
	 * does), for the Products list's counting filter.
	 *
	 * @since 1.1.0
	 *
	 * @return array
	 *
	 * @phpstan-return list<int>
	 *
	 * @throws CountingFilterTooLarge When too many candidates remain.
	 */
	public function counting_parent_ids(): array {
		return $this->counting_ids( 'off', null, '' );
	}

	/**
	 * IDs of the products whose name, description or SKU match, in any status, a matching variation counting for its
	 * parent. WooCommerce's own admin product search.
	 *
	 * @param string $term Search term.
	 * @return array
	 *
	 * @phpstan-return list<int>
	 */
	private function matching( string $term ): array {
		// The data store forwards methods it does not declare to its implementation.
		$ids = WC_Data_Store::load( 'product' )->__call( 'search_products', array( $term, '', true, true ) );

		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * IDs of the products that count their stock (`$mode` `off`: any counting mode; otherwise exactly `$mode`).
	 *
	 * Only products with stored lines (own, or a variation's) can count, so the candidates are
	 * `Api::product_ids_with_lines()`, narrowed to what the search and the other filters already allow. If more than
	 * the limit remain, the category narrows them further, and past the limit still it throws: resolving the modes
	 * reads every variation of every candidate. A simple product counts by its own resolved stock mode. A variable
	 * parent is always `off` itself, so it counts by its variations: it matches `items` when any variation counts as
	 * `items`, and `ready_and_items` the same way, so a mixed parent matches both; it is excluded from `off` when any
	 * variation counts. A product with a stored counting mode but no lines at all is `off` here (it behaves as `off`,
	 * stock modes rule R1), though its row still reads its stored mode.
	 *
	 * The result may include candidates outside the category: the caller's `wc_get_products()` call applies it again.
	 *
	 * @param string     $mode     `off`, `items` or `ready_and_items`.
	 * @param array|null $allowed  Products the other filters allow; null means every product.
	 * @param string     $category Category slug, or an empty string.
	 * @return array
	 *
	 * @phpstan-param list<int>|null $allowed
	 * @phpstan-return list<int>
	 *
	 * @throws CountingFilterTooLarge When too many candidates remain.
	 */
	private function counting_ids( string $mode, ?array $allowed, string $category ): array {
		$candidates = $this->intersect( $allowed, $this->api()->product_ids_with_lines() );
		$limit      = $this->candidate_limit();

		if ( count( $candidates ) > $limit && '' !== $category ) {
			$candidates = $this->in_category( $candidates, $category );
		}

		if ( count( $candidates ) > $limit ) {
			throw new CountingFilterTooLarge( count( $candidates ), $limit ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Two integers for the log, never output.
		}

		if ( array() === $candidates ) {
			return array();
		}

		// get_posts() already skips the posts_* query filters (its `suppress_filters` defaults to true), which is what
		// an ID lookup wants; the argument is left out because Plugin Check refuses an explicit `true`.
		$children = get_posts(
			array(
				'post_type'       => 'product_variation',
				'post_status'     => array( 'publish', 'private' ),
				'post_parent__in' => $candidates,
				'fields'          => 'ids',
				'posts_per_page'  => -1,
				'orderby'         => 'ID',
				'order'           => 'ASC',
				'no_found_rows'   => true,
			)
		);
		$owner    = array();

		_prime_post_caches( array_map( 'intval', $children ), false, false );

		foreach ( $children as $child_id ) {
			$owner[ (int) $child_id ] = (int) wp_get_post_parent_id( (int) $child_id );
		}

		$modes    = $this->stock_modes( array_merge( $candidates, array_keys( $owner ) ) );
		$counting = array();

		foreach ( $candidates as $id ) {
			$counting[ $id ] = array();
		}

		foreach ( $modes as $id => $resolved ) {
			if ( 'off' === $resolved ) {
				continue;
			}

			$counting[ $owner[ $id ] ?? $id ][ $resolved ] = true;
		}

		$ids = array();

		foreach ( $counting as $id => $counts ) {
			if ( 'off' === $mode ? array() !== $counts : isset( $counts[ $mode ] ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * The most candidates the counting filter resolves.
	 */
	private function candidate_limit(): int {
		$limit = apply_filters( self::LIMIT_FILTER, self::MAX_COUNTING_CANDIDATES ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The constant holds the prefixed name.

		return is_numeric( $limit ) ? max( 1, (int) $limit ) : self::MAX_COUNTING_CANDIDATES;
	}

	/**
	 * The given products that are in a category (an ID query, no product objects).
	 *
	 * @param array  $ids      Product IDs.
	 * @param string $category Category slug.
	 * @return array
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<int>
	 */
	private function in_category( array $ids, string $category ): array {
		$found = wc_get_products(
			array(
				'type'     => array( 'simple', 'variable' ),
				'status'   => array( 'publish', 'private', 'draft', 'pending' ),
				'include'  => $ids,
				'category' => array( $category ),
				'limit'    => -1,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'return'   => 'ids',
			)
		);

		return is_array( $found ) ? array_values( array_map( 'intval', $found ) ) : array();
	}

	/**
	 * Resolved stock modes of many products, within the API's per-call cap.
	 *
	 * @param array $ids Product and variation IDs.
	 * @return array<int, string> Keyed by product ID; IDs without a product are omitted.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function stock_modes( array $ids ): array {
		$modes = array();

		foreach ( array_chunk( array_values( array_unique( $ids ) ), self::BATCH ) as $chunk ) {
			$modes += $this->api()->stock_modes( $chunk );
		}

		return $modes;
	}

	/**
	 * Narrows an optional ID set.
	 *
	 * @param array|null $current The set so far; null means unrestricted.
	 * @param array      $ids     IDs to keep.
	 * @return array
	 *
	 * @phpstan-param list<int>|null $current
	 * @phpstan-param list<int> $ids
	 * @phpstan-return list<int>
	 */
	private function intersect( ?array $current, array $ids ): array {
		return null === $current ? $ids : array_values( array_intersect( $current, $ids ) );
	}

	/**
	 * The core's API.
	 */
	private function api(): Api {
		return ( $this->core )();
	}
}
