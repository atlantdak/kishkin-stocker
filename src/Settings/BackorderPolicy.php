<?php
/**
 * Stocker - Backorder policy.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Settings;

use Stocker\Contracts\Registrable;
use Stocker\Integration\Logger;
use Stocker\Requirements\ManagedProductFinder;
use Stocker\Requirements\RequirementResolver;
use Stocker\Stock\MaterializationService;
use Throwable;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Whether stock items limit sales of products that allow WooCommerce backorders.
 *
 * Soft (default): WooCommerce's backorder setting wins, like its own reservations. Strict: a product Stocker
 * Stocker manages reports backorders as off in the `view` context, so WooCommerce computes its stock status,
 * cart checks, reservations and lookup table as for any product without backorders, while the value the
 * merchant saved (`edit` context) stays untouched.
 *
 * @since 1.0.0
 */
final class BackorderPolicy implements Registrable {

	public const OPTION = 'stocker_backorder_policy';

	public const SOFT = 'soft';

	public const STRICT = 'strict';

	public const POLICIES = array( self::SOFT, self::STRICT );

	/**
	 * True while `is_managed()` runs inside the getter, so a filter that reads backorders again gets the saved value.
	 *
	 * @var bool
	 */
	private bool $resolving = false;

	/**
	 * Constructor.
	 *
	 * @param RequirementResolver    $resolver        Counting rule (mode-aware `is_managed()`, Group 0).
	 * @param ManagedProductFinder   $finder          Counting products (mode-aware finder, Group 0).
	 * @param MaterializationService $materialization Product stock writer.
	 */
	public function __construct(
		private readonly RequirementResolver $resolver,
		private readonly ManagedProductFinder $finder,
		private readonly MaterializationService $materialization
	) {
	}

	/**
	 * Hooks the backorders getters and the option change.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_get_backorders', array( $this, 'filter_backorders' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_backorders', array( $this, 'filter_backorders' ), 10, 2 );
		add_action( 'add_option_' . self::OPTION, array( $this, 'on_policy_changed' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION, array( $this, 'on_policy_changed' ), 10, 0 );
	}

	/**
	 * Current policy; `soft` when unset or unknown.
	 *
	 * @since 1.0.0
	 */
	public function current(): string {
		$policy = get_option( self::OPTION, self::SOFT );

		return is_string( $policy ) && in_array( $policy, self::POLICIES, true ) ? $policy : self::SOFT;
	}

	/**
	 * Whether the strict policy is on.
	 *
	 * @since 1.0.0
	 */
	public function is_strict(): bool {
		return self::STRICT === $this->current();
	}

	/**
	 * `view`-context backorders: `no` for managed products under the strict policy. Never throws: a failed
	 * managed-product lookup is logged and the saved value is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $backorders Saved value (`no`, `notify`, `yes`).
	 * @param mixed $product    Product or variation.
	 * @return mixed
	 */
	public function filter_backorders( mixed $backorders, mixed $product ): mixed {
		if ( 'no' === $backorders || $this->resolving || ! $product instanceof WC_Product || ! $this->is_strict() ) {
			return $backorders;
		}

		$this->resolving = true;

		try {
			return $this->resolver->is_managed( $product ) ? 'no' : $backorders;
		} catch ( Throwable $e ) {
			Logger::error( sprintf( 'Could not apply the strict backorder setting to product %d', $product->get_id() ), $e, array( 'product_id' => $product->get_id() ) );

			return $backorders;
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * Whether the strict policy currently overrides the product's own backorder setting.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @throws \Stocker\Database\DatabaseException When the requirements cannot be read.
	 */
	public function overrides( WC_Product $product ): bool {
		return $this->is_strict() && 'no' !== $product->get_backorders( 'edit' ) && $this->resolver->is_managed( $product );
	}

	/**
	 * Re-materializes every counting product, so WooCommerce recomputes stock statuses; products in `off` are not
	 * touched. Large sets go to Action Scheduler (`MaterializationService::sync()`). Never throws.
	 *
	 * @since 1.0.0
	 */
	public function on_policy_changed(): void {
		try {
			$this->materialization->sync( array_map( static fn ( WC_Product $product ): int => $product->get_id(), $this->finder->find() ) );
		} catch ( Throwable $e ) {
			Logger::error( 'Could not recalculate products after the backorder setting changed', $e );
		}
	}
}
