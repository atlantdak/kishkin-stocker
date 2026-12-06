<?php
/**
 * Stocker - WooCommerce logger bridge.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Integration;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Logs failures the plugin catches instead of letting them escape into WooCommerce flows.
 *
 * Records go to `wc_get_logger()` with source `stocker` (WooCommerce › Status › Logs).
 *
 * @since 1.0.0
 */
final class Logger {

	public const SOURCE = 'stocker';

	/**
	 * Logs a caught failure at error level, with the exception class and message.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $what    What failed, naming the order, line, product or item involved.
	 * @param Throwable            $error   The caught failure.
	 * @param array<string, mixed> $context IDs for log handlers.
	 */
	public static function error( string $what, Throwable $error, array $context = array() ): void {
		wc_get_logger()->error(
			sprintf( '%1$s: %2$s: %3$s', $what, get_class( $error ), $error->getMessage() ),
			array_merge( $context, array( 'source' => self::SOURCE ) )
		);
	}
}
