<?php
/**
 * Stocker - Managed product finder.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Database\RequirementRepository;
use Stocker\Stock\MaterializationService;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the products and variations whose stock Stocker manages.
 *
 * @since 1.0.0
 */
final class ManagedProductFinder {

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository  $requirements    Requirement storage.
	 * @param MaterializationService $materialization Parent → variation expansion.
	 * @param RequirementResolver    $resolver        Resolver.
	 */
	public function __construct(
		private readonly RequirementRepository $requirements,
		private readonly MaterializationService $materialization,
		private readonly RequirementResolver $resolver
	) {
	}

	/**
	 * Managed products, ascending by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param string $search Case-insensitive substring of the product name; empty = all.
	 * @return list<WC_Product>
	 */
	public function find( string $search = '' ): array {
		return $this->walk_products( $search, fn ( WC_Product $product ): bool => $this->resolver->is_managed( $product ) );
	}

	/**
	 * Products and variations with a non-empty composition, optionally only one stock mode, ascending by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param string $search   Case-insensitive substring of the product name; empty = all.
	 * @param string $counting `any`, `off`, `items` or `ready_and_items`.
	 * @return list<WC_Product>
	 */
	public function with_composition( string $search = '', string $counting = 'any' ): array {
		return $this->walk_products(
			$search,
			function ( WC_Product $product ) use ( $counting ): bool {
				if ( ! $this->resolver->is_supported( $product ) ) {
					return false;
				}

				$set = $this->resolver->for_product( $product );

				if ( $set->is_empty() ) {
					return false;
				}

				// $set is non-empty here, so the effective mode is the stored one, defaulting to `items`
				// (mirrors RequirementResolver::resolve_stock_mode() without parsing the composition again).
				$mode = $this->resolver->stored_stock_mode( $product ) ?? RequirementResolver::STOCK_ITEMS;

				if ( RequirementResolver::STOCK_OFF === $mode ) {
					// `off` rows are never subject to the veto, neither in the `off` branch nor in `any`.
					return 'off' === $counting || 'any' === $counting;
				}

				// Same filter RequirementResolver::is_managed() applies, reusing the composition already
				// resolved above instead of calling is_managed() (which would parse it a second time).
				$managed = (bool) apply_filters( 'stocker_is_managed_product', true, $product );

				if ( ! $managed ) {
					return false;
				}

				return 'any' === $counting || $mode === $counting;
			}
		);
	}

	/**
	 * Shared walk of every product with a stored requirement line, in materialized form (parents expanded to
	 * their variations), kept when it matches $predicate and, when given, $search.
	 *
	 * @param string   $search    Case-insensitive substring of the product name; empty = all.
	 * @param callable $predicate Membership test for a loaded product.
	 * @return list<WC_Product>
	 *
	 * @phpstan-param callable( WC_Product ): bool $predicate
	 */
	private function walk_products( string $search, callable $predicate ): array {
		$search   = strtolower( trim( $search ) );
		$products = array();

		foreach ( $this->materialization->affected_product_ids( $this->requirements->product_ids() ) as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( ! $product instanceof WC_Product || ! $predicate( $product ) ) {
				continue;
			}

			if ( '' !== $search && ! str_contains( strtolower( $product->get_name() ), $search ) ) {
				continue;
			}

			$products[] = $product;
		}

		return $products;
	}
}
