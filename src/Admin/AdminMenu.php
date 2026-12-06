<?php
/**
 * Stocker - Admin menu and page shell.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Stocker menu, keeps the right entry highlighted and prints the app shell.
 *
 * @since 1.0.0
 */
final class AdminMenu implements Registrable {

	public const SLUG = 'stocker';

	public const SCREEN_ID = 'toplevel_page_stocker';

	public const POSITION = 55.6;

	public const BODY_CLASS = 'stocker-admin';

	/**
	 * Menu icon: the beaver head (docs/brand/stocker-admin-icon.svg, written by tools/brand/sync.sh), repainted by core `svg-painter` for each admin colour scheme.
	 */
	public const ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA1MTIgNTEyIj48cGF0aCBmaWxsPSJibGFjayIgZmlsbC1ydWxlPSJldmVub2RkIiBkPSJNMjk3LjAgNDkxLjVDMzU2LjkgNDgzLjUgNDAxLjggNDYzLjIgNDM3LjEgNDI4LjBDNDQ3LjMgNDE3LjggNDU2LjAgNDA2LjcgNDYwLjIgMzk4LjVDNDYxLjQgMzk2LjMgNDY0LjIgMzkyLjggNDY2LjYgMzkwLjdDNDY5LjAgMzg4LjYgNDcyLjkgMzgzLjcgNDc1LjQgMzc5LjdDNDg5LjMgMzU3LjAgNDkwLjMgMzI5LjYgNDc4LjAgMzA0LjZDNDc1LjggMzAwLjIgNDc0LjMgMjk2LjMgNDc0LjYgMjk1LjhDNDc1LjMgMjk0LjcgNDg0LjIgMjk5LjMgNDkzLjIgMzA1LjZMNTAxLjAgMzExLjBMNTAxLjAgMzA3LjJDNTAxLjAgMjg5LjEgNDgzLjIgMjU2LjcgNDY2LjAgMjQzLjdDNDYyLjQgMjQxLjAgNDU5LjIgMjM3LjggNDU4LjkgMjM2LjZDNDU4LjUgMjM1LjUgNDU3LjUgMjMxLjQgNDU2LjYgMjI3LjZDNDU1LjcgMjIzLjggNDUzLjYgMjE3LjYgNDUxLjggMjEzLjhMNDQ4LjcgMjA3LjBMNDU1LjcgMTk5LjdDNDcyLjUgMTgyLjIgNDc5LjUgMTY1LjggNDc5LjUgMTQzLjVDNDc5LjUgMTE5LjggNDcwLjkgMTAwLjEgNDUzLjYgODQuNEM0MjEuMiA1NC44IDM3NS40IDU4LjEgMzQ2LjcgOTIuMEMzNDMuOSA5NS40IDM0MS4xIDk3LjkgMzQwLjYgOTcuNkMzMjguMiA5Mi4yIDMyMy44IDkwLjEgMzIzLjMgODkuNkMzMjEuNyA4OC4wIDMzOC4wIDcwLjkgMzQ0LjggNjcuMUMzNTEuOCA2My4yIDMyMy4wIDU4LjkgMzA5LjggNjEuOUMzMDIuOCA2My41IDI5NS4wIDY2LjYgMjg5LjcgNzAuMEMyNzQuOSA3OS40IDI5NS4xIDU0LjMgMzEzLjIgNDAuOUMzMTcuNiAzNy43IDMyMS45IDM0LjYgMzIyLjggMzQuMEMzMjUuMyAzMi42IDMyMy4wIDMxLjQgMzE1LjEgMzAuMEMyNzQuOSAyMy4wIDIyMC40IDQ2LjYgMTk3LjUgODEuMEMxOTQuMSA4Ni4xIDE5Mi4zIDg3LjkgMTg5LjMgODguOUMxODcuMiA4OS42IDE4Mi4xIDkxLjggMTc3LjggOTMuN0wxNzAuMiA5Ny4yTDE2MC4zIDg3LjNDMTQ2LjIgNzMuMiAxMzUuMCA2Ny40IDExNy4wIDY0LjhDODEuMSA1OS43IDQ0LjAgODYuNSAzMy40IDEyNS4wQzMwLjMgMTM2LjIgMzAuOSAxNTMuMiAzNC44IDE2NS4wQzM5LjAgMTc3LjcgNDUuNiAxODguNiA1NS4wIDE5OC40TDYyLjggMjA2LjVMNjAuOCAyMTAuNEM1Ny43IDIxNi40IDU0LjkgMjI0LjggNTMuNyAyMzIuMUw1Mi41IDIzOC43TDQ0LjggMjQ0LjlDMjYuMSAyNTkuOSAxMS4wIDI4Ny4zIDExLjAgMzA2LjJMMTEuMCAzMTEuMUwxNi4yIDMwNy4xQzIzLjYgMzAxLjYgMzQuNyAyOTUuNyAzNi41IDI5Ni40QzM3LjcgMjk2LjggMzcuMyAyOTguMiAzNC42IDMwMy43QzE5LjUgMzM0LjQgMjIuNiAzNjcuNyA0Mi42IDM4Ny42QzQ2LjEgMzkxLjEgNDkuOCAzOTUuNyA1MC45IDM5Ny43QzU3LjAgNDA5LjYgNzMuNiA0MjguNiA4OS4xIDQ0MS42QzEzMS45IDQ3Ny4zIDE4OS45IDQ5NC43IDI2Mi41IDQ5My41QzI3NS4xIDQ5My4zIDI4OS44IDQ5Mi40IDI5Ny4wIDQ5MS41Wk0yNDIuMSAzODcuNEMyMjEuMCAzODEuOCAyMDQuOSAzNjQuMiAxOTMuOSAzMzUuMkMxOTEuOSAzMjkuOCAxOTAuNiAzMjguMSAxODUuNCAzMjMuOUMxNzQuOCAzMTUuNSAxNjguNiAzMDIuNCAxNzIuNCAyOTYuNkMxNzQuMyAyOTMuNSAxNzguNyAyOTMuMSAxNzkuNyAyOTUuOEMxODYuMCAzMTQuMyAxOTUuOSAzMjEuNSAyMTUuMCAzMjEuNUMyMjMuNSAzMjEuNSAyMjUuMiAzMjEuMiAyMzEuMCAzMTguNEMyMzkuMCAzMTQuNiAyNDMuNSAzMTAuOSAyNDcuMiAzMDUuMUMyNTEuNyAyOTcuOSAyNTEuMiAyOTUuNiAyNDMuOCAyOTEuOUMyMTAuMiAyNzUuMCAyMDEuMSAyNDkuMyAyMjUuMCAyMzguNkMyNDIuNCAyMzAuOCAyNzMuNSAyMzEuMiAyOTAuOCAyMzkuNkMzMDUuNCAyNDYuNyAzMDUuNyAyNjIuMCAyOTEuNiAyNzYuNUMyODYuMCAyODIuMSAyNzQuOSAyODkuOCAyNjcuNCAyOTMuMUMyNjMuMSAyOTUuMCAyNjIuOSAyOTUuMyAyNjMuNSAyOTguM0MyNjUuMyAzMDYuOSAyNzMuMiAzMTUuMCAyODMuOCAzMTkuMkMyOTIuOCAzMjIuNyAzMDYuNCAzMjIuNCAzMTQuOCAzMTguNkMzMjIuMyAzMTUuMSAzMjguOCAzMDguNCAzMzEuNSAzMDEuM0MzMzQuNCAyOTMuNSAzMzYuOSAyOTIuMCAzNDAuMyAyOTUuOEMzNDUuNiAzMDEuNyAzMzcuOSAzMTcuNSAzMjUuNiAzMjUuOUMzMjIuNCAzMjguMSAzMjEuMCAzMzAuMCAzMTkuNiAzMzQuMUMzMTQuMSAzNDkuOCAzMDEuNiAzNjkuMyAyOTEuOSAzNzcuM0MyNzkuMiAzODcuNiAyNTguNiAzOTEuOCAyNDIuMSAzODcuNFpNMjUyLjIgMzczLjhDMjU0LjIgMzcxLjggMjU0LjMgMzcxLjIgMjUzLjcgMzU0LjZDMjUzLjMgMzQ1LjIgMjUzLjAgMzMyLjkgMjUzLjAgMzI3LjNMMjUzLjAgMzE3LjFMMjQ1LjcgMzIyLjRDMjQwLjcgMzI1LjkgMjM1LjkgMzI4LjQgMjMwLjkgMzI5LjlDMjI2LjggMzMxLjEgMjIyLjkgMzMyLjMgMjIyLjIgMzMyLjZDMjIxLjMgMzMyLjggMjIxLjAgMzM0LjAgMjIxLjQgMzM1LjdDMjIxLjcgMzM3LjMgMjIzLjEgMzQ0LjkgMjI0LjUgMzUyLjZDMjI2LjcgMzY0LjIgMjI3LjcgMzY3LjQgMjI5LjggMzY5LjlDMjM0LjggMzc1LjggMjQ3LjkgMzc4LjEgMjUyLjIgMzczLjhaTTI3Ni4yIDM3NS4wQzI4MS4zIDM3My41IDI4NS42IDM2OS4yIDI4Ny4wIDM2NC4wQzI4OC43IDM1Ny43IDI5Mi45IDMzMy42IDI5Mi40IDMzMi45QzI5Mi4yIDMzMi42IDI5MC42IDMzMi4wIDI4OC44IDMzMS43QzI4Mi40IDMzMC43IDI3My43IDMyNi43IDI2Ny42IDMyMi4xTDI2MS4zIDMxNy4zTDI2MC43IDMzNS4zQzI1OS41IDM2Ni41IDI1OS43IDM3MS43IDI2Mi4wIDM3NC4wQzI2NC4zIDM3Ni4zIDI3MC4xIDM3Ni43IDI3Ni4yIDM3NS4wWk0zNDAuNSAyNjEuN0MzMzMuNyAyNTguNSAzMjYuOSAyNTAuNyAzMjMuOSAyNDIuOEMzMjAuNiAyMzQuMCAzMjAuNSAyMTcuMyAzMjMuOCAyMDguOUMzMzQuNiAxODEuNiAzNjEuMSAxODguNyAzNjguNyAyMjEuMEMzNzIuMiAyMzYuMSAzNjYuNiAyNTMuNiAzNTYuMSAyNjAuNkMzNTAuNSAyNjQuMiAzNDYuNCAyNjQuNSAzNDAuNSAyNjEuN1pNMTU3LjUgMjYxLjJDMTUzLjMgMjU4LjYgMTQ4LjEgMjUyLjQgMTQ1LjggMjQ3LjNDMTM0LjAgMjIwLjYgMTU1LjkgMTgzLjIgMTc3LjEgMTk0LjBDMTkzLjQgMjAyLjQgMTk2LjAgMjM3LjcgMTgxLjQgMjUzLjlDMTczLjggMjYyLjMgMTY0LjIgMjY1LjMgMTU3LjUgMjYxLjJaTTEzNS4yIDE3Mi44QzEzMS45IDE2OS41IDEzNi4xIDE2MS4xIDE0NS42IDE1Mi4wQzE1Ny44IDE0MC41IDE3Mi45IDEzNS4xIDE4NS41IDEzNy45QzE5MS45IDEzOS4zIDE5Ny4wIDE0My4xIDE5Ny4wIDE0Ni41QzE5Ny4wIDE1MC43IDE5NC43IDE1MS40IDE4MS42IDE1MS41QzE2OS43IDE1MS41IDE2OS40IDE1MS42IDE2MS42IDE1NS4zQzE1NS41IDE1OC4yIDE1Mi4wIDE2MC44IDE0Ni4zIDE2Ni41QzEzOC45IDE3NC4xIDEzNy40IDE3NS4wIDEzNS4yIDE3Mi44Wk0zNjUuNSAxNjYuNUMzNTkuOSAxNjAuNyAzNTYuNyAxNTguMyAzNTAuNSAxNTUuM0MzNDIuNiAxNTEuNSAzNDIuMyAxNTEuNSAzMzAuNCAxNTEuNUMzMTcuNCAxNTEuNSAzMTUuMCAxNTAuNyAzMTUuMCAxNDYuNUMzMTUuMCAxNDMuMiAzMjAuMCAxMzkuNCAzMjYuMCAxMzguMUMzMzkuOCAxMzUuMSAzNTMuMSAxMzkuNiAzNjUuOCAxNTEuNUMzNzUuMyAxNjAuMyAzODAuMSAxNjkuNSAzNzYuOCAxNzIuOEMzNzQuNiAxNzUuMCAzNzIuNSAxNzMuOSAzNjUuNSAxNjYuNVoiLz48L3N2Zz4=';

	/**
	 * Constructor.
	 *
	 * @param AdminRouteRegistry $registry Routes.
	 * @param AdminRouter        $router   Request resolution.
	 */
	public function __construct(
		private readonly AdminRouteRegistry $registry,
		private readonly AdminRouter $router
	) {
	}

	/**
	 * Hooks the menu, highlight filters, title and body class.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'parent_file', array( $this, 'filter_parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'filter_submenu_file' ), 10, 2 );
		add_filter( 'admin_title', array( $this, 'filter_admin_title' ), 10, 2 );
		add_filter( 'admin_body_class', array( $this, 'filter_body_class' ) );
	}

	/**
	 * Adds the top-level menu and one submenu entry per navigable view.
	 *
	 * Every entry uses the same render callback: its hook must exist so core builds `admin.php?page=…` hrefs, while the
	 * request itself (`page=stocker`) always dispatches to the top-level page.
	 *
	 * @since 1.0.0
	 */
	public function register_menu(): void {
		add_menu_page(
			__( 'Stocker', 'kishkin-stocker' ),
			__( 'Stocker', 'kishkin-stocker' ),
			'manage_woocommerce',
			self::SLUG,
			array( $this, 'render' ),
			self::ICON,
			self::POSITION
		);

		foreach ( $this->registry->all() as $route ) {
			foreach ( $this->menu_views( $route ) as $view ) {
				$title = $this->menu_title( $route, $view );

				add_submenu_page( self::SLUG, $title, $title, $route->capability, $this->submenu_slug( $route, $view ), array( $this, 'render' ) );
			}
		}
	}

	/**
	 * Views that get a submenu entry.
	 *
	 * @since 1.0.0
	 *
	 * @param AdminRoute $route Route.
	 * @return list<string>
	 */
	public function menu_views( AdminRoute $route ): array {
		if ( ! in_array( $route->module, AdminRouteRegistry::CORE_MODULES, true ) ) {
			return array( $route->default_view );
		}

		$views = $route->menu_views();

		return array() === $views ? array( $route->default_view ) : $views;
	}

	/**
	 * Submenu slug (the part after `admin.php?page=`).
	 *
	 * @since 1.0.0
	 *
	 * @param AdminRoute $route Route.
	 * @param string     $view  View with a submenu entry.
	 */
	public function submenu_slug( AdminRoute $route, string $view ): string {
		if ( 'home' === $route->module ) {
			return self::SLUG;
		}

		$slug = self::SLUG . '&module=' . $route->module;

		return count( $route->views ) > 1 ? $slug . '&view=' . $view : $slug;
	}

	/**
	 * View whose submenu entry is highlighted for a view.
	 *
	 * @since 1.0.0
	 *
	 * @param AdminRoute $route Route.
	 * @param string     $view  Current view.
	 */
	public function entry_view( AdminRoute $route, string $view ): string {
		$menu   = $this->menu_views( $route );
		$anchor = $route->nav_anchor( $view );

		return in_array( $anchor, $menu, true ) ? $anchor : $menu[0];
	}

	/**
	 * Keeps the Stocker menu open on every Stocker route.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $parent_file Parent file.
	 * @return mixed
	 */
	public function filter_parent_file( mixed $parent_file ): mixed {
		return $this->is_stocker_page() ? self::SLUG : $parent_file;
	}

	/**
	 * Highlights the entry of the current route's nav anchor (without it core always highlights Overview).
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $submenu_file Submenu file.
	 * @param mixed $parent_file  Parent file.
	 * @return mixed
	 */
	public function filter_submenu_file( mixed $submenu_file, mixed $parent_file = null ): mixed {
		if ( ! $this->is_stocker_page() || self::SLUG !== $parent_file ) {
			return $submenu_file;
		}

		$resolution = $this->router->current();

		if ( null === $resolution->route ) {
			return self::SLUG;
		}

		return $this->submenu_slug( $resolution->route, $this->entry_view( $resolution->route, $resolution->view ) );
	}

	/**
	 * Uses the resolved screen title in the document title.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $admin_title Full title.
	 * @param mixed $title       Page title part.
	 * @return mixed
	 */
	public function filter_admin_title( mixed $admin_title, mixed $title = '' ): mixed {
		if ( ! $this->is_stocker_page() || ! is_string( $admin_title ) || ! is_string( $title ) || '' === $title ) {
			return $admin_title;
		}

		// wp-admin/admin-header.php composes $admin_title from a translatable, numbered-placeholder string
		// (`'%1$s ‹ %2$s — WordPress'`), so a core translation can reorder $title and the site name, and
		// Recovery Mode prepends its own prefix — $title is not guaranteed to lead $admin_title. Find its
		// first occurrence instead of assuming position, and replace only that span, so a site name that
		// happens to contain the same text as $title is left alone.
		$position = strpos( $admin_title, $title );

		if ( false === $position ) {
			return $admin_title;
		}

		return substr_replace( $admin_title, $this->router->current()->title(), $position, strlen( $title ) );
	}

	/**
	 * Adds the body class used for CSS targeting.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $classes Space-separated classes.
	 * @return mixed
	 */
	public function filter_body_class( mixed $classes ): mixed {
		return $this->is_stocker_page() && is_string( $classes ) ? $classes . ' ' . self::BODY_CLASS : $classes;
	}

	/**
	 * Prints the app shell, or the no-access message for a denied route.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		if ( $this->router->current()->is_denied() ) {
			printf(
				'<div class="wrap stocker-wrap"><h1>%1$s</h1><hr class="wp-header-end"><p>%2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
				esc_html__( 'You don’t have access to this screen', 'kishkin-stocker' ),
				esc_html__( 'Your account can’t open this Stocker screen. Ask a shop manager or administrator to change your role.', 'kishkin-stocker' ),
				esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html__( 'Go to Overview', 'kishkin-stocker' )
			);

			return;
		}

		printf(
			'<div class="wrap stocker-wrap"><div id="stocker-root" class="stocker-app"><div class="stocker-boot-fallback"><p><strong>%1$s</strong></p><p>%2$s</p></div></div></div>',
			esc_html__( 'Stocker couldn’t load.', 'kishkin-stocker' ),
			esc_html__( 'Reload the page or check the browser console. If it keeps happening, another plugin may be blocking Stocker’s script.', 'kishkin-stocker' )
		);
	}

	/**
	 * Whether the current admin request is `admin.php?page=stocker`.
	 */
	private function is_stocker_page(): bool {
		global $plugin_page;

		return self::SLUG === $plugin_page;
	}

	/**
	 * Submenu label: view label for core modules, module label for add-ons. Escaped because core prints menu
	 * titles (`_wp_menu_output()`) as HTML, trusting the caller — add-on labels come from a filter and are not
	 * necessarily safe as-is.
	 *
	 * @param AdminRoute $route Route.
	 * @param string     $view  View.
	 */
	private function menu_title( AdminRoute $route, string $view ): string {
		if ( ! in_array( $route->module, AdminRouteRegistry::CORE_MODULES, true ) ) {
			return esc_html( $route->label );
		}

		return esc_html( $route->views[ $view ]['label'] ?? $route->label );
	}
}
