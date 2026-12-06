<?php
/**
 * Stocker - Environment requirement checks.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

defined( 'ABSPATH' ) || exit;

/**
 * Checks PHP and WooCommerce versions before the plugin boots.
 *
 * @since 1.0.0
 */
final class Requirements {

	public const MIN_PHP = '8.1.0';

	public const MIN_WOOCOMMERCE = '11.0.0';

	/**
	 * Returns blocking error codes for the given environment.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $php_version Running PHP version.
	 * @param string|null $wc_version  Active WooCommerce version, null when WooCommerce is not loaded.
	 * @return list<string> Error codes: `php_version`, `woocommerce_missing`, `woocommerce_version`.
	 */
	public static function check( string $php_version, ?string $wc_version ): array {
		$errors = array();

		if ( version_compare( $php_version, self::MIN_PHP, '<' ) ) {
			$errors[] = 'php_version';
		}

		if ( null === $wc_version ) {
			$errors[] = 'woocommerce_missing';
		} elseif ( version_compare( $wc_version, self::MIN_WOOCOMMERCE, '<' ) ) {
			$errors[] = 'woocommerce_version';
		}

		return $errors;
	}
}
