<?php
/**
 * Stocker - REST route registration.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Rest;

use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every REST controller on `rest_api_init`.
 *
 * @since 1.0.0
 */
final class RestRoutes implements Registrable {

	/**
	 * Constructor.
	 *
	 * @param array<int, RestController> $controllers Controllers.
	 *
	 * @phpstan-param list<RestController> $controllers
	 */
	public function __construct( private readonly array $controllers ) {
	}

	/**
	 * Hooks route registration.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		// Late (core's own routes use 99), so add-ons' `register_rest_field()` calls at any normal priority
		// are in the registry when the routes take their endpoint args.
		add_action( 'rest_api_init', array( $this, 'register_routes' ), 99 );
	}

	/**
	 * Registers routes of all controllers.
	 *
	 * @since 1.0.0
	 */
	public function register_routes(): void {
		foreach ( $this->controllers as $controller ) {
			$controller->register_routes();
		}
	}
}
