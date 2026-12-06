<?php
/**
 * Stocker - Contract for services that register WordPress hooks.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A service that attaches its WordPress hooks when the plugin boots.
 *
 * @since 1.0.0
 */
interface Registrable {

	/**
	 * Adds actions and filters.
	 *
	 * @since 1.0.0
	 */
	public function register(): void;
}
