<?php
/**
 * Stocker - PSR-4 autoloader.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal PSR-4 autoloader so the plugin has no runtime Composer dependency.
 *
 * @since 1.0.0
 */
final class Autoloader {

	/**
	 * Registers an autoloader for one namespace prefix.
	 *
	 * @since 1.0.0
	 *
	 * @param string $prefix   Namespace prefix with trailing backslash, e.g. `Stocker\`.
	 * @param string $base_dir Directory that maps to the prefix, without trailing slash.
	 */
	public static function register( string $prefix, string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $prefix, $base_dir ): void {
				if ( ! str_starts_with( $class_name, $prefix ) ) {
					return;
				}

				$relative = substr( $class_name, strlen( $prefix ) );
				$file     = $base_dir . '/' . str_replace( '\\', '/', $relative ) . '.php';

				if ( is_readable( $file ) ) {
					require $file;
				}
			}
		);
	}
}
