<?php
/**
 * Plugin Name:          Kishkin Stocker – Materials & Recipe Inventory for WooCommerce
 * Plugin URI:           https://stocker.kishkin.dev/
 * Description:          Track raw materials, define what each product is made of, and let WooCommerce stock update itself as orders use materials up.
 * Version:              1.0.1
 * Requires at least:    7.0
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Dmytro Kishkin
 * Author URI:           https://kishkin.dev
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          kishkin-stocker
 * WC requires at least: 11.0
 * WC tested up to:      11.3
 *
 * @package Stocker
 */

defined( 'ABSPATH' ) || exit;

define( 'STOCKER_VERSION', '1.0.1' );
define( 'STOCKER_API_VERSION', '1.3' );
define( 'STOCKER_FILE', __FILE__ );
define( 'STOCKER_DIR', plugin_dir_path( __FILE__ ) );

if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
	if ( ! function_exists( 'stocker_php_version_notice' ) ) {
		/**
		 * Prints an admin notice when the running PHP version is too old.
		 *
		 * Defined with plain PHP 5.6-compatible syntax: this file may be parsed
		 * by PHP versions older than the plugin's own minimum.
		 *
		 * @return void
		 */
		function stocker_php_version_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: minimum PHP version. */
						__( 'Stocker requires PHP %s or newer. Please ask your host to upgrade PHP.', 'kishkin-stocker' ),
						'8.1'
					)
				)
			);
		}
	}//end if

	add_action( 'admin_notices', 'stocker_php_version_notice' );

	return;
}//end if

require_once STOCKER_DIR . 'src/Autoloader.php';

\Stocker\Autoloader::register( 'Stocker\\', STOCKER_DIR . 'src' );

register_activation_hook( __FILE__, array( \Stocker\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Stocker\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( \Stocker\Plugin::class, 'load' ), 20 );
