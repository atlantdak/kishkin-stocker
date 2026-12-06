<?php
/**
 * Stocker - Stock management admin notice.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Warns shop managers that Stocker needs WooCommerce stock management.
 *
 * @since 1.0.0
 */
final class StockManagementNotice implements Registrable {

	/**
	 * Screens the notice is allowed to print on, so it does not appear on every admin page
	 * (WordPress.org guideline 11: notices must be limited in scope).
	 */
	private const ALLOWED_SCREENS = array(
		'plugins',
		'toplevel_page_stocker',
		'product',
		'edit-product',
		'woocommerce_page_wc-settings',
	);

	/**
	 * Hooks the notice.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Prints the notice when WooCommerce stock management is disabled, on relevant screens only.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'yes' === get_option( 'woocommerce_manage_stock', 'yes' ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! $screen instanceof WP_Screen || ! in_array( $screen->id, self::ALLOWED_SCREENS, true ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Stocker cannot update product stock while WooCommerce stock management is disabled.', 'kishkin-stocker' ),
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=inventory' ) ),
			esc_html__( 'Enable stock management', 'kishkin-stocker' )
		);
	}
}
