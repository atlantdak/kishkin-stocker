<?php
/**
 * Stocker - Admin router.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves `module`, `view`, `id` and `tab` request arguments.
 *
 * @since 1.0.0
 */
final class AdminRouter {

	/**
	 * Constructor.
	 *
	 * @param AdminRouteRegistry $registry Routes.
	 */
	public function __construct( private readonly AdminRouteRegistry $registry ) {
	}

	/**
	 * Resolves the current request.
	 *
	 * @since 1.0.0
	 */
	public function current(): RouteResolution {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing arguments; every value is sanitized in resolve(). Verified in docs/learnings/2026-09-19-phpcs-strict-suppression-audit.md §3.
		return $this->resolve( wp_unslash( $_GET ) );
	}

	/**
	 * Resolves request arguments.
	 *
	 * @since 1.0.0
	 *
	 * @param array<mixed> $query Unslashed query arguments.
	 */
	public function resolve( array $query ): RouteResolution {
		$module = $this->key( $query['module'] ?? '' );
		$module = '' === $module ? 'home' : $module;
		$tab    = $this->key( $query['tab'] ?? '' );
		$id     = $this->id( $query['id'] ?? null );
		$route  = $this->registry->get( $module );

		if ( null === $route ) {
			return new RouteResolution( RouteResolution::STATUS_UNKNOWN_MODULE, null, $module, '', $id, $tab, true );
		}

		$requested = $this->key( $query['view'] ?? '' );
		$view      = $route->has_view( $requested ) ? $requested : $route->default_view;
		$canonical = '' === $requested ? 1 === count( $route->views ) : $route->has_view( $requested );
		$status    = current_user_can( $route->capability ) ? RouteResolution::STATUS_OK : RouteResolution::STATUS_DENIED;

		return new RouteResolution( $status, $route, $module, $view, $id, $tab, $canonical );
	}

	/**
	 * Sanitized key or empty string.
	 *
	 * @param mixed $value Raw value.
	 */
	private function key( mixed $value ): string {
		return is_string( $value ) ? sanitize_key( $value ) : '';
	}

	/**
	 * Positive integer, `new`, or null. The exact `new` sentinel is matched before `absint()`, which only runs on
	 * digit strings without a leading zero.
	 *
	 * @param mixed $value Raw value.
	 */
	private function id( mixed $value ): int|string|null {
		if ( 'new' === $value ) {
			return 'new';
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]*$/', $value ) ) {
			return absint( $value );
		}

		return null;
	}
}
