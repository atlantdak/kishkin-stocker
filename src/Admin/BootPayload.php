<?php
/**
 * Stocker - Admin app boot payload.
 *
 * @package Stocker
 */

declare( strict_types=1 );

namespace Stocker\Admin;

use Stocker\Domain\Unit;
use Stocker\Export\ExportController;

defined( 'ABSPATH' ) || exit;

/**
 * Data the admin app needs before its first render.
 *
 * @since 1.0.0
 */
final class BootPayload {

	/**
	 * Constructor.
	 *
	 * @param AdminRouteRegistry $registry Routes.
	 * @param Addons             $addons   Add-ons card data.
	 */
	public function __construct( private readonly AdminRouteRegistry $registry, private readonly Addons $addons ) {
	}

	/**
	 * Builds the payload for a resolved (not denied) request.
	 *
	 * @since 1.0.0
	 *
	 * @param RouteResolution $resolution Current route.
	 * @return array<string, mixed>
	 */
	public function build( RouteResolution $resolution ): array {
		$routes = array();

		foreach ( $this->registry->accessible() as $route ) {
			$routes[] = $route->to_payload();
		}

		return array(
			'version'       => STOCKER_VERSION,
			'brand'         => Brand::payload(),
			'adminUrl'      => admin_url( 'admin.php' ),
			'page'          => AdminMenu::SLUG,
			'restNamespace' => 'stocker/v1',
			'locale'        => self::to_bcp47( get_user_locale() ),
			'routes'        => $routes,
			'current'       => $resolution->to_payload(),
			'units'         => Unit::payload(),
			// Lets the client log why an add-on slot entry was dropped (`client/admin/slots/debug.js`).
			'scriptDebug'   => self::script_debug(),
			// Same capability the REST /settings endpoint requires for delete_data_on_uninstall (RestController::can_manage());
			// the client hides the "Data & uninstall" tab and its toggle entirely without it (M5 plan 1.4).
			'canDeleteData' => current_user_can( 'manage_woocommerce' ),
			'setupUrl'      => admin_url( 'admin.php?page=' . SetupPage::SLUG ),
			'export'        => array(
				'url'   => admin_url( 'admin-post.php' ),
				'nonce' => wp_create_nonce( ExportController::NONCE ),
			),
			// Legacy add-ons summary (the Add-ons screen reads REST `/addons`): `visible` is false when there is neither a link nor an announced add-on
			// (`Addons`); `url` is empty when no usable link is set; each row is `{ slug, name, description, active }`.
			'addons'        => $this->addons->payload( 'modules' ),
			// Sent with Add-ons screen activate/deactivate requests (`AddonsController::NONCE`).
			'addonsNonce'   => wp_create_nonce( AddonsController::NONCE ),
			// One-per-screen add-on hints for add-ons that are not installed (`AddonHints`); dismissed per user.
			'addonHints'    => AddonHints::for_current_user( $this->addons ),
			'wc'            => array(
				'holdStockMinutes'     => absint( get_option( 'woocommerce_hold_stock_minutes', 60 ) ),
				'inventorySettingsUrl' => admin_url( 'admin.php?page=wc-settings&tab=products&section=inventory' ),
				'productsUrl'          => admin_url( 'edit.php?post_type=product' ),
			),
		);
	}

	/**
	 * Whether WordPress runs with `SCRIPT_DEBUG` on.
	 *
	 * Public only so a unit test can call it; not part of the extension contract.
	 *
	 * @internal
	 * @since 1.0.0
	 */
	public static function script_debug(): bool {
		return defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG;
	}

	/**
	 * Converts a WordPress locale (`pt_PT`, `de_DE_formal`, `pt_PT_ao90`, `zh_Hant_TW`, …) to a BCP 47 language tag
	 * `Intl` can accept. WordPress locales carry extra underscore-separated segments BCP 47 has no room for
	 * (informal/formal variants, orthography reforms); naively swapping `_` for `-` (`pt_PT_ao90` → `pt-PT-ao90`)
	 * produces an invalid tag that throws in `Intl`. Keeps the language, and any subtag that looks like a script
	 * (4 letters) or a region (2 letters or 3 digits) by shape, dropping everything else; falls back to `en` when
	 * even the language subtag is invalid.
	 *
	 * @since 1.0.0
	 *
	 * @param string $locale WordPress locale, underscore-separated.
	 *
	 * @phpstan-return non-empty-string
	 */
	public static function to_bcp47( string $locale ): string {
		$parts    = explode( '_', $locale );
		$language = strtolower( $parts[0] );

		if ( 1 !== preg_match( '/^[a-z]{2,3}$/', $language ) ) {
			return 'en';
		}

		$tag = $language;

		foreach ( array_slice( $parts, 1 ) as $subtag ) {
			if ( 1 === preg_match( '/^[A-Za-z]{4}$/', $subtag ) ) {
				$tag .= '-' . ucfirst( strtolower( $subtag ) );
			} elseif ( 1 === preg_match( '/^(?:[A-Za-z]{2}|[0-9]{3})$/', $subtag ) ) {
				$tag .= '-' . strtoupper( $subtag );
			}
			// Anything else (an informal/formal variant, an orthography reform such as "ao90", …) is dropped.
		}

		return $tag;
	}
}
