<?php
/**
 * Stocker - Admin app assets.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Contracts\Registrable;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the admin app in a fixed order: shared UI kit (registered, pulled in by the renderer), API bundle, add-on
 * bundles for the resolved route, renderer last.
 *
 * @since 1.0.0
 */
final class AdminAssets implements Registrable {

	public const UI_HANDLE = 'stocker-ui';

	public const API_HANDLE = 'stocker-admin-api';

	public const APP_HANDLE = 'stocker-admin';

	public const ACTION = 'stocker_admin_enqueue_scripts';

	/**
	 * Constructor.
	 *
	 * @param AdminRouter  $router  Request resolution.
	 * @param BootPayload  $payload Boot payload.
	 * @param BuildAssets  $build   Build asset metadata and URLs.
	 * @param AddonScripts $addons Add-on script dependency safety check.
	 */
	public function __construct(
		private readonly AdminRouter $router,
		private readonly BootPayload $payload,
		private readonly BuildAssets $build,
		private readonly AddonScripts $addons
	) {
	}

	/**
	 * Hooks enqueueing.
	 *
	 * @since 1.0.0
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues assets on the Stocker screen.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue( mixed $hook_suffix ): void {
		if ( AdminMenu::SCREEN_ID !== $hook_suffix ) {
			return;
		}

		$resolution = $this->router->current();

		if ( $resolution->is_denied() ) {
			return;
		}

		// Registered, not enqueued: add-ons may depend on it, and the renderer pulls it in. Registering before the
		// action means the handles exist when add-ons enqueue their bundles.
		$ui = $this->build->asset( 'ui' );
		wp_register_script( self::UI_HANDLE, $this->build->url( 'ui.js' ), $ui['dependencies'], $ui['version'], true );
		wp_add_inline_script( self::UI_HANDLE, 'window.stockerApiVersion = ' . wp_json_encode( STOCKER_API_VERSION ) . ';', 'before' );
		wp_register_style( self::UI_HANDLE, $this->build->url( 'ui.css' ), array( 'wp-components' ), $ui['version'] );
		wp_style_add_data( self::UI_HANDLE, 'rtl', 'replace' );

		$api = $this->build->asset( 'admin-api' );
		wp_register_script( self::API_HANDLE, $this->build->url( 'admin-api.js' ), $api['dependencies'], $api['version'], true );
		wp_add_inline_script( self::API_HANDLE, 'window.stockerBoot = ' . $this->build->inline_json( $this->payload->build( $resolution ) ) . ';', 'before' );
		wp_enqueue_script( self::API_HANDLE );

		$app = $this->build->asset( 'app' );
		wp_enqueue_style( self::APP_HANDLE, $this->build->url( 'app.css' ), array( 'wp-components', self::UI_HANDLE ), $app['version'] );
		wp_style_add_data( self::APP_HANDLE, 'rtl', 'replace' );
		wp_add_inline_style( self::APP_HANDLE, self::font_faces( plugins_url( 'assets/fonts/', STOCKER_FILE ) ) );

		$queued = wp_scripts()->queue;

		if ( $resolution->is_ok() && null !== $resolution->route ) {
			/**
			 * Fires on the Stocker screen after route resolution and the capability check, before the renderer is
			 * enqueued. Enqueue only the bundle of your own module here and make it depend on `stocker-admin-api`;
			 * enqueued handles become dependencies of the renderer so their filters exist before the first render.
			 *
			 * Not fired for unknown modules or routes the user cannot access.
			 *
			 * @since 1.0.0
			 *
			 * @param AdminRoute $route Resolved route.
			 * @param string     $view  Resolved view key.
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::ACTION is the literal, correctly prefixed 'stocker_admin_enqueue_scripts'.
			do_action( self::ACTION, $resolution->route, $resolution->view );
		}

		$added = $this->addons->safe_handles( array_values( array_diff( wp_scripts()->queue, $queued ) ), self::APP_HANDLE, self::ACTION );

		wp_register_script(
			self::APP_HANDLE,
			$this->build->url( 'app.js' ),
			array_values( array_unique( array_merge( $app['dependencies'], array( self::UI_HANDLE, self::API_HANDLE ), $added ) ) ),
			$app['version'],
			true
		);
		wp_enqueue_script( self::APP_HANDLE );

		wp_set_script_translations( self::UI_HANDLE, 'kishkin-stocker' );
		wp_set_script_translations( self::API_HANDLE, 'kishkin-stocker' );
		wp_set_script_translations( self::APP_HANDLE, 'kishkin-stocker' );
	}

	/**
	 * The brand display face, shipped with the plugin (SIL Open Font License): Lilita One for Latin, Rubik ExtraBold
	 * for Cyrillic, which Lilita One lacks. Browsers fetch a face only when a page uses it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $base URL of `assets/fonts/` with a trailing slash.
	 */
	public static function font_faces( string $base ): string {
		$base = esc_url_raw( $base );

		return '@font-face{font-family:"Stocker Display";src:url("' . $base . 'lilita-one-latin-400-normal.woff2") format("woff2");font-weight:400;font-display:swap;}'
			. '@font-face{font-family:"Stocker Display";src:url("' . $base . 'rubik-cyrillic-800-normal.woff2") format("woff2");font-weight:400;font-display:swap;unicode-range:U+0301,U+0400-045F,U+0490-0491,U+04B0-04B1,U+2116;}';
	}
}
