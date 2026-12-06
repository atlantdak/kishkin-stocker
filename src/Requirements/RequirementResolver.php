<?php
/**
 * Stocker - Requirement resolver.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Requirements;

use Stocker\Database\RequirementRepository;
use Stocker\Domain\RequirementSet;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the effective requirements of a WooCommerce product or variation.
 *
 * @since 1.0.0
 */
final class RequirementResolver {

	public const VARIATION_MODE_META = '_stocker_variation_mode';

	public const MODE_INHERIT = 'inherit';

	public const MODE_EXTEND = 'extend';

	public const MODE_OVERRIDE = 'override';

	public const STOCK_MODE_META = '_stocker_stock_mode';

	public const STOCK_OFF = 'off';

	public const STOCK_ITEMS = 'items';

	public const STOCK_READY = 'ready_and_items';

	public const STOCK_MODES = array( self::STOCK_OFF, self::STOCK_ITEMS, self::STOCK_READY );

	/**
	 * Product-level mode of a variable product whose variations do not all share one stock mode.
	 */
	public const PRODUCT_MIXED = 'mixed';

	/**
	 * Product types Stocker can manage by default.
	 */
	private const DEFAULT_SUPPORTED_TYPES = array( 'simple', 'variation' );

	/**
	 * Constructor.
	 *
	 * @param RequirementRepository $requirements Requirement storage.
	 */
	public function __construct( private readonly RequirementRepository $requirements ) {
	}

	/**
	 * Effective requirements per product unit.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function for_product( WC_Product $product ): RequirementSet {
		return $this->requirement_set( $product, $this->supported_types() );
	}

	/**
	 * Whether Stocker counts this product's stock: supported type, stock mode not `off` and at least one
	 * effective requirement (spec 2026-09-15 §1, R1).
	 *
	 * Runs the `stocker_supported_product_types` and `stocker_product_requirements` filters once each.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function is_managed( WC_Product $product ): bool {
		$types   = $this->supported_types();
		$managed = false;

		if ( in_array( $product->get_type(), $types, true ) ) {
			$set     = $this->requirement_set( $product, $types );
			$managed = ! $set->is_empty() && self::STOCK_OFF !== $this->resolve_stock_mode( $product, $set );
		}

		/**
		 * Filters whether Stocker manages a product's stock.
		 *
		 * @since 1.0.0
		 *
		 * @param bool       $managed Default: supported type, stock mode not `off`, at least one requirement.
		 * @param WC_Product $product Product or variation.
		 */
		return (bool) apply_filters( 'stocker_is_managed_product', $managed, $product );
	}

	/**
	 * Stock mode stored on the product, or null when none (or an unknown value) is stored. Runs no filters.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function stored_stock_mode( WC_Product $product ): ?string {
		$mode = $product->get_meta( self::STOCK_MODE_META, true );

		return is_string( $mode ) && in_array( $mode, self::STOCK_MODES, true ) ? $mode : null;
	}

	/**
	 * Stock mode: the stored one; otherwise `items` when the product has a composition (owner decision 3), else
	 * `off`. Unsupported types (variable parents) are always `off`.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function stock_mode( WC_Product $product ): string {
		$types = $this->supported_types();

		if ( ! in_array( $product->get_type(), $types, true ) ) {
			return self::STOCK_OFF;
		}

		return $this->resolve_stock_mode( $product, $this->requirement_set( $product, $types ) );
	}

	/**
	 * The one stock mode of a product as the merchant sees it: a simple product's or variation's own mode, and for a
	 * variable product the mode all its variations share (storage stays per variation, R12), `mixed` when they differ
	 * and `off` when it has no variations.
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product $product Product, variation or variable product.
	 */
	public function product_mode( WC_Product $product ): string {
		if ( ! $product instanceof WC_Product_Variable ) {
			return $this->stock_mode( $product );
		}

		$modes = array();

		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );

			if ( $variation instanceof WC_Product_Variation ) {
				$modes[] = $this->stock_mode( $variation );
			}
		}

		return self::shared_mode( $modes );
	}

	/**
	 * The one mode a set of variation modes add up to: that mode when they all agree, `mixed` when they differ and
	 * `off` when there are none.
	 *
	 * @since 1.1.0
	 *
	 * @param array $modes Resolved stock modes of the variations.
	 *
	 * @phpstan-param list<string> $modes
	 */
	public static function shared_mode( array $modes ): string {
		$distinct = array_values( array_unique( $modes ) );

		if ( array() === $distinct ) {
			return self::STOCK_OFF;
		}

		return 1 === count( $distinct ) ? $distinct[0] : self::PRODUCT_MIXED;
	}

	/**
	 * Stock mode for an already resolved composition.
	 *
	 * @param WC_Product     $product Product or variation.
	 * @param RequirementSet $set     Effective requirements.
	 */
	private function resolve_stock_mode( WC_Product $product, RequirementSet $set ): string {
		return $this->stored_stock_mode( $product ) ?? ( $set->is_empty() ? self::STOCK_OFF : self::STOCK_ITEMS );
	}

	/**
	 * Whether the product type can be managed.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function is_supported( WC_Product $product ): bool {
		return in_array( $product->get_type(), $this->supported_types(), true );
	}

	/**
	 * Variation mode stored on the product; `inherit` when missing or unknown.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Variation.
	 */
	public function variation_mode( WC_Product $product ): string {
		$mode = $product->get_meta( self::VARIATION_MODE_META, true );

		return is_string( $mode ) && in_array( $mode, array( self::MODE_EXTEND, self::MODE_OVERRIDE ), true ) ? $mode : self::MODE_INHERIT;
	}

	/**
	 * Effective requirements of a product for an already resolved list of supported types.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $types   Supported product type slugs.
	 *
	 * @phpstan-param list<string> $types
	 */
	private function requirement_set( WC_Product $product, array $types ): RequirementSet {
		$set = $this->base_set( $product, $types );

		/**
		 * Filters the requirements of a product or variation per unit sold.
		 *
		 * @since 1.0.0
		 *
		 * @param RequirementSet $set     Requirements resolved from stored lines and variation mode.
		 * @param WC_Product     $product Product or variation.
		 */
		$filtered = apply_filters( 'stocker_product_requirements', $set, $product );

		return $this->coerce_requirement_set( $filtered, $set );
	}

	/**
	 * Requirements from stored lines and the variation mode, before filtering.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param array      $types   Supported product type slugs.
	 *
	 * @phpstan-param list<string> $types
	 */
	private function base_set( WC_Product $product, array $types ): RequirementSet {
		if ( ! in_array( $product->get_type(), $types, true ) ) {
			return RequirementSet::empty();
		}

		if ( ! $product instanceof WC_Product_Variation ) {
			return $this->requirements->for_product( $product->get_id() );
		}

		$parent_id = $product->get_parent_id();
		$sets      = $this->requirements->for_products( array( $parent_id, $product->get_id() ) );
		$parent    = $sets[ $parent_id ] ?? RequirementSet::empty();
		$own       = $sets[ $product->get_id() ] ?? RequirementSet::empty();

		return match ( $this->variation_mode( $product ) ) {
			self::MODE_OVERRIDE => $own,
			self::MODE_EXTEND   => $parent->merge( $own ),
			default             => $parent,
		};
	}

	/**
	 * Product types Stocker can manage, filtered once per call.
	 *
	 * @return array
	 *
	 * @phpstan-return list<string>
	 */
	private function supported_types(): array {
		/**
		 * Filters the product types Stocker can manage.
		 *
		 * @since 1.0.0
		 *
		 * @param list<string> $types Product type slugs.
		 */
		$types = apply_filters( 'stocker_supported_product_types', self::DEFAULT_SUPPORTED_TYPES );

		return $this->coerce_type_list( $types );
	}

	/**
	 * Requirement set from a filtered value, or the fallback when it isn't one.
	 *
	 * @param mixed          $filtered Value returned by the `stocker_product_requirements` filter.
	 * @param RequirementSet $fallback Value to use when $filtered isn't a RequirementSet.
	 */
	private function coerce_requirement_set( mixed $filtered, RequirementSet $fallback ): RequirementSet {
		return $filtered instanceof RequirementSet ? $filtered : $fallback;
	}

	/**
	 * List of type slugs from a filtered value, or the default when it isn't a list of strings.
	 *
	 * @param mixed $types Value returned by the `stocker_supported_product_types` filter.
	 * @return array
	 *
	 * @phpstan-return list<string>
	 */
	private function coerce_type_list( mixed $types ): array {
		if ( ! is_array( $types ) ) {
			return self::DEFAULT_SUPPORTED_TYPES;
		}

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) ) {
				return self::DEFAULT_SUPPORTED_TYPES;
			}
		}

		return array_values( $types );
	}
}
