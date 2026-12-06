<?php
/**
 * Stocker - WooCommerce feature compatibility.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Integration;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * Declares compatibility with WooCommerce features.
 *
 * @since 1.0.0
 */
final class WooCommerceCompatibility implements Registrable {

	/**
	 * Hooks the declaration.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'before_woocommerce_init', array( $this, 'declare' ) );
	}

	/**
	 * Declares HPOS and cart/checkout blocks compatibility.
	 *
	 * @since 1.0.0
	 */
	public function declare(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}

		FeaturesUtil::declare_compatibility( 'custom_order_tables', STOCKER_FILE, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', STOCKER_FILE, true );
	}
}
