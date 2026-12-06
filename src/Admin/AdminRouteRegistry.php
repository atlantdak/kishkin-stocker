<?php
/**
 * Stocker - Admin route registry.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of admin routes for the submenu, PHP capability checks and the boot payload.
 *
 * @since 1.0.0
 */
final class AdminRouteRegistry {

	public const FILTER = 'stocker_admin_routes';

	public const CORE_MODULES = array( 'home', 'stock', 'addons', 'settings' );

	/**
	 * Built routes.
	 *
	 * @var array<string, AdminRoute>|null
	 */
	private ?array $routes = null;

	/**
	 * All valid routes: home first, settings last, others by position.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, AdminRoute>
	 */
	public function all(): array {
		if ( null === $this->routes ) {
			$this->routes = $this->build();
		}

		return $this->routes;
	}

	/**
	 * Route by module key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $module Module key.
	 */
	public function get( string $module ): ?AdminRoute {
		return $this->all()[ $module ] ?? null;
	}

	/**
	 * Routes the current user may open.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, AdminRoute>
	 */
	public function accessible(): array {
		return array_filter(
			$this->all(),
			static fn ( AdminRoute $route ): bool => current_user_can( $route->capability )
		);
	}

	/**
	 * Forgets built routes so the filter runs again.
	 *
	 * @internal Used by tests.
	 *
	 * @since 1.0.0
	 */
	public function reset(): void {
		$this->routes = null;
	}

	/**
	 * Core routes plus filtered add-on routes.
	 *
	 * @return array<string, AdminRoute>
	 */
	private function build(): array {
		$routes = array();

		foreach ( $this->core_routes() as $route ) {
			$routes[ $route->module ] = $route;
		}

		/**
		 * Filters the Stocker admin routes.
		 *
		 * Add a module with `$routes['sync'] = new AdminRoute( … )`. Invalid entries, duplicate module keys
		 * (core modules included) and keys that differ from the route's module are skipped with `_doing_it_wrong()`.
		 * An add-on module gets one submenu entry (its default view) before Settings.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, AdminRoute> $routes Routes keyed by module.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is the literal, correctly prefixed 'stocker_admin_routes'.
		$filtered = apply_filters( self::FILTER, $routes );

		return $this->ordered( $this->merge_filtered( $routes, $filtered ) );
	}

	/**
	 * Validates the raw value the `stocker_admin_routes` filter returned and merges valid, non-duplicate
	 * entries onto the core routes.
	 *
	 * The `mixed` parameter type is deliberate: a filter can return anything, and this method is where that
	 * gets checked at runtime, regardless of what the filter's own documented `@param` type promises callbacks.
	 *
	 * @param array<string, AdminRoute> $routes   Core routes keyed by module.
	 * @param mixed                     $filtered Raw value returned by the filter.
	 * @return array<string, AdminRoute>
	 */
	private function merge_filtered( array $routes, mixed $filtered ): array {
		if ( ! is_array( $filtered ) ) {
			$this->doing_it_wrong( __( 'The stocker_admin_routes filter must return an array of AdminRoute objects.', 'kishkin-stocker' ) );

			return $routes;
		}

		$result = $routes;

		foreach ( $filtered as $key => $candidate ) {
			if ( $candidate instanceof AdminRoute && ( $routes[ $candidate->module ] ?? null ) === $candidate ) {
				continue;
			}

			if ( ! $candidate instanceof AdminRoute ) {
				/* translators: %s: array key of the skipped route. */
				$this->doing_it_wrong( sprintf( __( 'Admin route "%s" is not an AdminRoute object and was skipped.', 'kishkin-stocker' ), (string) $key ) );
				continue;
			}

			if ( ! $candidate->is_valid() ) {
				/* translators: 1: module key, 2: comma-separated error codes. */
				$this->doing_it_wrong( sprintf( __( 'Admin route "%1$s" is invalid (%2$s) and was skipped.', 'kishkin-stocker' ), $candidate->module, implode( ', ', $candidate->errors() ) ) );
				continue;
			}

			if ( is_string( $key ) && $key !== $candidate->module ) {
				/* translators: 1: array key, 2: module key. */
				$this->doing_it_wrong( sprintf( __( 'Admin route key "%1$s" does not match its module "%2$s"; the route was skipped.', 'kishkin-stocker' ), $key, $candidate->module ) );
				continue;
			}

			if ( isset( $result[ $candidate->module ] ) ) {
				/* translators: %s: module key. */
				$this->doing_it_wrong( sprintf( __( 'Admin module "%s" is already registered; the later registration was skipped.', 'kishkin-stocker' ), $candidate->module ) );
				continue;
			}

			$result[ $candidate->module ] = $candidate;
		}//end foreach

		return $result;
	}

	/**
	 * Home first, stock second, then add-on modules by position (stable), then the Add-ons screen, settings last.
	 *
	 * `stock` is pulled out before the position sort (not merely sorted alongside add-ons by its own position 10):
	 * an add-on with a lower position would otherwise land ahead of it, contradicting the fixed core order
	 * (Overview, Components, Movements, add-on entries, Settings).
	 *
	 * @param array<string, AdminRoute> $routes Routes.
	 * @return array<string, AdminRoute>
	 */
	private function ordered( array $routes ): array {
		$home     = $routes['home'] ?? null;
		$stock    = $routes['stock'] ?? null;
		$addons   = $routes['addons'] ?? null;
		$settings = $routes['settings'] ?? null;
		unset( $routes['home'], $routes['stock'], $routes['addons'], $routes['settings'] );

		uasort( $routes, static fn ( AdminRoute $a, AdminRoute $b ): int => $a->position <=> $b->position );

		$ordered = array();

		if ( null !== $home ) {
			$ordered['home'] = $home;
		}

		if ( null !== $stock ) {
			$ordered['stock'] = $stock;
		}

		$ordered = array_merge( $ordered, $routes );

		if ( null !== $addons ) {
			$ordered['addons'] = $addons;
		}

		if ( null !== $settings ) {
			$ordered['settings'] = $settings;
		}

		return $ordered;
	}

	/**
	 * Built-in routes.
	 *
	 * @return list<AdminRoute>
	 */
	private function core_routes(): array {
		return array(
			new AdminRoute(
				'home',
				__( 'Overview', 'kishkin-stocker' ),
				'manage_woocommerce',
				array(
					'overview' => array(
						'label' => __( 'Overview', 'kishkin-stocker' ),
						'menu'  => true,
					),
				),
				'overview',
				0
			),
			new AdminRoute(
				'stock',
				__( 'Materials and recipes', 'kishkin-stocker' ),
				'manage_woocommerce',
				array(
					'items'   => array(
						'label' => __( 'Materials', 'kishkin-stocker' ),
						'menu'  => true,
					),
					'item'    => array(
						'label'      => __( 'Material', 'kishkin-stocker' ),
						'nav_anchor' => 'items',
					),
					'history' => array(
						'label' => __( 'Stock history', 'kishkin-stocker' ),
						'menu'  => true,
					),
				),
				'items',
				10
			),
			new AdminRoute(
				'addons',
				__( 'Add-ons', 'kishkin-stocker' ),
				'manage_woocommerce',
				array(
					'list' => array(
						'label' => __( 'Add-ons', 'kishkin-stocker' ),
						'menu'  => true,
					),
				),
				'list',
				900
			),
			new AdminRoute(
				'settings',
				__( 'Settings', 'kishkin-stocker' ),
				'manage_woocommerce',
				array(
					'general' => array(
						'label' => __( 'Settings', 'kishkin-stocker' ),
						'menu'  => true,
					),
				),
				'general',
				1000
			),
		);
	}

	/**
	 * Reports a registration mistake without breaking the admin.
	 *
	 * @param string $message Translated message.
	 */
	private function doing_it_wrong( string $message ): void {
		_doing_it_wrong( esc_html( self::FILTER ), esc_html( $message ), '1.0.0' );
	}
}
